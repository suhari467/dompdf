<?php
/**
 * @package dompdf
 * @link    https://github.com/dompdf/dompdf
 * @license http://www.gnu.org/copyleft/lesser.html GNU Lesser General Public License
 */
namespace Dompdf\FrameDecorator;

use Dompdf\Dompdf;
use Dompdf\Frame;

/**
 * Decorates Frames for table row layout
 *
 * @package dompdf
 */
class TableRow extends AbstractFrameDecorator
{
    /**
     * TableRow constructor.
     * @param Frame $frame
     * @param Dompdf $dompdf
     */
    function __construct(Frame $frame, Dompdf $dompdf)
    {
        parent::__construct($frame, $dompdf);
    }

    /**
     * If the row does not fit on the page, split the content of its cells, and
     * continue it in a new row on the next page.
     *
     * The row is left as is if the split would violate any page-break rules
     * (e.g. `page-break-inside: avoid` or `orphans`), so that it can be moved
     * to the next page as a whole. These rules are dropped if the row is
     * already at the top of the page.
     *
     * @return bool Whether the row has been split.
     */
    public function fragment(): bool
    {
        $page = $this->get_root();
        $group = $this->get_parent();

        // Table headers are repeated on each page, so they can't be split
        if ($page->is_full()
            || $group->get_style()->display === "table-header-group"
            || !$page->exceeds_page($this, $this->get_position("y") + $this->get_margin_height())
        ) {
            return false;
        }

        $p = $this;
        do {
            if ($p->is_absolute()) {
                return false;
            }
        } while ($p = $p->get_parent());

        $cellmap = Table::find_parent_table($this)->get_cellmap();
        $cells = $cellmap->get_cells_in_row($this);
        $overflowing = array_filter($cells, function (TableCell $cell) use ($page) {
            return $page->exceeds_page($this, $cell->get_content_bottom());
        });

        // When probing the content of an outer table cell, that cell can still
        // be moved to the next page
        $at_page_top = $this->_already_pushed
            || (!$page->is_probing() && !$page->has_content_before($this));

        if (!$at_page_top) {
            // Move the row as a whole if only its specified height does not fit
            if ($overflowing === [] || $page->is_break_inside_avoided($this)) {
                return false;
            }

            foreach ($overflowing as $cell) {
                // Cells spanning from a preceding row have to be split anyway
                if ($cell->get_parent() === $this
                    && ($cell->get_style()->page_break_inside === "avoid"
                        || !$page->fragment_cell($cell, true))
                ) {
                    return false;
                }
            }
        }

        if ($overflowing !== [] && $page->is_probing()) {
            throw new FragmentProbeResult(true);
        }

        $is_split = false;
        foreach ($overflowing as $cell) {
            $page->fragment_cell($cell);
            $is_split = $is_split || $cell->has_continuation();
        }

        // Respect specified heights only as far as they fit on the page, so that
        // vertical alignment does not move any content off the page
        $row_index = $cellmap->get_spanned_cells($this)["rows"][0];
        $row_y = $this->get_position("y");
        $limit = $page->get_bottom_limit($this);
        $height = 0.0;

        foreach ($cells as $cell) {
            $content_bottom = $cell->get_content_bottom();
            $bottom = $cell->get_position("y") + $cell->get_margin_height();
            $height = max($height, $content_bottom - $row_y, min($bottom, $limit) - $row_y);
        }

        $cellmap->reset_row_height($row_index, $height);
        $this->get_style()->set_used("height", $height);

        if (!$is_split) {
            return false;
        }

        /** @var self */
        $split = $this->copy($this->get_node()->cloneNode());

        foreach ($cells as $cell) {
            $cellmap->close_spanning_cell($cell, $row_index);
            $split->append_child($cell->take_continuation($this->count_spanned_rows($cell, $row_index)));
        }

        $split_style = $split->get_style();
        $split_style->page_break_before = "auto";
        $split_style->counter_reset = "none";
        $split_style->counter_increment = "none";
        $this->get_style()->page_break_after = "auto";

        $this->is_split = true;
        $split->is_split_off = true;

        $group->insert_child_after($split, $this);
        $split->split(null, true);
        $split->_already_pushed = true;
        $split->_counters = $this->_counters;
        $page->set_full();

        return true;
    }

    /**
     * Continue all cells which span from a preceding row into this one.
     *
     * To be called before the row is moved to the next page.
     */
    public function continue_spanning_cells(): void
    {
        $prev = $this->get_prev_sibling();
        $table = Table::find_parent_table($this);

        if (!$prev || !$table) {
            return;
        }

        $page = $this->get_root();
        $cellmap = $table->get_cellmap();
        $next = $this->get_first_child();

        foreach ($cellmap->get_cells_in_row($this) as $cell) {
            if ($cell->get_parent() === $this) {
                $next = $cell->get_next_sibling();
                continue;
            }

            if ($page->exceeds_page($this, $cell->get_content_bottom())) {
                $page->fragment_cell($cell);
            }

            // Make sure that the rows left on the page enclose the content
            $prev_index = $cellmap->get_spanned_cells($prev)["rows"][0];
            $prev_y = $table->get_position("y") + $cellmap->get_row($prev_index)["y"];
            $cellmap->set_row_height($prev_index, $cell->get_content_bottom() - $prev_y);

            $cellmap->close_spanning_cell($cell, $prev_index);

            $row_index = $cellmap->get_spanned_cells($this)["rows"][0];
            $split = $cell->take_continuation($this->count_spanned_rows($cell, $row_index));

            if ($next) {
                $this->insert_child_before($split, $next);
            } else {
                $this->append_child($split);
            }
        }
    }

    /**
     * Get the number of rows spanned by the cell, starting with the given row.
     */
    private function count_spanned_rows(TableCell $cell, int $row_index): int
    {
        $cellmap = Table::find_parent_table($this)->get_cellmap();
        $rows = $cellmap->get_spanned_cells($cell)["rows"];

        return count(array_filter($rows, function (int $i) use ($row_index) {
            return $i >= $row_index;
        }));
    }
}
