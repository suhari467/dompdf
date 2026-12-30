<?php
/**
 * @package dompdf
 * @link    https://github.com/dompdf/dompdf
 * @license http://www.gnu.org/copyleft/lesser.html GNU Lesser General Public License
 */
namespace Dompdf\FrameDecorator;

use Dompdf\Exception;

/**
 * Thrown to abort the trial layout of a table cell as soon as it is known
 * whether its content can be split across pages.
 *
 * @internal
 * @package dompdf
 */
class FragmentProbeResult extends Exception
{
    /**
     * Whether a valid page break has been found.
     *
     * @var bool
     */
    public $breakable;

    public function __construct(bool $breakable)
    {
        parent::__construct("Table-cell layout aborted");
        $this->breakable = $breakable;
    }
}
