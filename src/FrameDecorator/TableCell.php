<?php
/**
 * @package dompdf
 * @link    https://github.com/dompdf/dompdf
 * @license http://www.gnu.org/copyleft/lesser.html GNU Lesser General Public License
 */
namespace Dompdf\FrameDecorator;

use Dompdf\Dompdf;
use Dompdf\Frame;
use Dompdf\FrameDecorator\Block as BlockFrameDecorator;

/**
 * Decorates table cells for layout
 *
 * @package dompdf
 */
class TableCell extends BlockFrameDecorator
{
    /**
     * @var float
     */
    protected $content_height;

    /**
     * The continuation of this cell on the next page, containing the content
     * that did not fit.
     *
     * @var TableCell|null
     */
    protected $continuation = null;

    /**
     * TableCell constructor.
     * @param Frame $frame
     * @param Dompdf $dompdf
     */
    function __construct(Frame $frame, Dompdf $dompdf)
    {
        parent::__construct($frame, $dompdf);
        $this->content_height = 0.0;
    }

    function reset()
    {
        parent::reset();
        $this->content_height = 0.0;
    }

    /**
     * Prepare the cell for another layout pass within the same table.
     */
    public function reset_layout(): void
    {
        // Destructure, as the array entries are references which are cleared on
        // reset
        ["x" => $x, "y" => $y, "w" => $w, "h" => $h] = $this->get_containing_block();
        $this->reset();

        // Reverting counter increments during reset might leave counters
        // scoped to the cell content behind
        foreach ($this->get_subtree() as $frame) {
            $frame->_counters = [];
        }

        $this->set_containing_block($x, $y, $w, $h);
        Table::find_parent_table($this)->get_cellmap()->apply_cell_spacing($this);
    }

    /**
     * When the content of the cell is being fragmented, move `$child` and all
     * following children to a continuation of this cell. The split is not
     * propagated any further, as it affects the other cells of the row, too.
     * See `TableRow::fragment`.
     */
    public function split(?Frame $child = null, bool $page_break = false, bool $forced = false): void
    {
        if ($child === null || !$this->get_root()->is_fragmenting($this)) {
            parent::split($child, $page_break, $forced);
            return;
        }

        $split = $this->create_continuation();

        $this->remove_frames_from_line($child);
        foreach ($this->get_line_boxes() as $line_box) {
            $line_box->get_float_offsets();
        }

        $child->get_style()->margin_top = 0.0;

        $iter = $child;
        while ($iter) {
            $frame = $iter;
            $iter = $iter->get_next_sibling();
            $frame->reset();
            $split->append_child($frame);
        }

        // The specified height applies to the cell as a whole
        $this->get_style()->height = "auto";
        $this->is_split = true;
        $this->continuation = $split;
    }

    /**
     * Create an empty copy of the cell for continuation on the next page.
     *
     * In contrast to blocks, borders and padding are kept on both sides of the
     * break, so that all cells of a row stay aligned and enclosed.
     */
    protected function create_continuation(): self
    {
        /** @var self */
        $split = $this->copy($this->get_node()->cloneNode());
        $style = $split->get_style();
        $style->height = "auto";
        $style->text_indent = 0.0;
        $style->counter_reset = "none";
        $style->counter_increment = "none";
        $split->is_split_off = true;

        return $split;
    }

    /**
     * Get the continuation of the cell, which is empty if all content fits on
     * the current page.
     *
     * @param int $rowspan The number of rows spanned by the continuation.
     *
     * @return TableCell
     */
    public function take_continuation(int $rowspan): self
    {
        $split = $this->continuation ?? $this->create_continuation();
        $this->continuation = null;

        if ($rowspan > 1) {
            $split->get_node()->setAttribute("rowspan", (string) $rowspan);
        } else {
            $split->get_node()->removeAttribute("rowspan");
        }

        return $split;
    }

    /**
     * Whether part of the content has been moved to a continuation.
     *
     * @return bool
     */
    public function has_continuation(): bool
    {
        return $this->continuation !== null;
    }

    /**
     * Get the bottom margin edge of the cell based on its content only, i.e.
     * disregarding any specified height or the height of the row.
     *
     * @return float
     */
    public function get_content_bottom(): float
    {
        $style = $this->get_style();
        $cb = $this->get_containing_block();

        return $this->get_position("y") + $this->content_height + (float) $style->length_in_pt([
            $style->margin_top,
            $style->border_top_width,
            $style->padding_top,
            $style->padding_bottom,
            $style->border_bottom_width,
            $style->margin_bottom
        ], $cb["h"]);
    }

    /**
     * @return float
     */
    public function get_content_height(): float
    {
        return $this->content_height;
    }

    /**
     * @param float $height
     */
    public function set_content_height(float $height): void
    {
        $this->content_height = $height;
    }

    /**
     * @param float $height
     */
    public function set_cell_height(float $height): void
    {
        $style = $this->get_style();
        $v_space = (float)$style->length_in_pt(
            [
                $style->margin_top,
                $style->padding_top,
                $style->border_top_width,
                $style->border_bottom_width,
                $style->padding_bottom,
                $style->margin_bottom
            ],
            (float)$style->length_in_pt($style->height)
        );

        $new_height = $height - $v_space;
        $style->set_used("height", $new_height);

        if ($new_height > $this->content_height) {
            $y_offset = 0;

            // Adjust our vertical alignment
            switch ($style->vertical_align) {
                default:
                case "baseline":
                    // FIXME: this isn't right

                case "top":
                    // Don't need to do anything
                    return;

                case "middle":
                    $y_offset = ($new_height - $this->content_height) / 2;
                    break;

                case "bottom":
                    $y_offset = $new_height - $this->content_height;
                    break;
            }

            if ($y_offset) {
                // Move our children
                foreach ($this->get_line_boxes() as $line) {
                    foreach ($line->get_frames() as $frame) {
                        $frame->move(0, $y_offset);
                    }
                }
            }
        }
    }
}
