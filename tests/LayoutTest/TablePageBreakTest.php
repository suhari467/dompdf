<?php
namespace Dompdf\Tests\LayoutTest;

use Dompdf\Dompdf;
use Dompdf\Frame;
use Dompdf\FrameDecorator\Text;
use Dompdf\Tests\TestCase;

class TablePageBreakTest extends TestCase
{
    private const PAGE_HEIGHT = 300.0;
    private const PAGE_MARGIN = 20.0;

    private static function words(int $count, string $prefix = "w"): string
    {
        return implode(" ", array_map(function (int $i) use ($prefix) {
            return $prefix . $i;
        }, range(1, $count)));
    }

    /**
     * Render the document and collect the words on each page.
     *
     * Also asserts that no text exceeds the page area.
     *
     * @return string[][]
     */
    private function renderPages(string $body): array
    {
        $height = self::PAGE_HEIGHT;
        $margin = self::PAGE_MARGIN;
        $pages = [];

        $dompdf = new Dompdf();
        $dompdf->setCallbacks([[
            "event" => "end_page_render",
            "f" => function (Frame $frame) use (&$pages, $height, $margin) {
                $words = [];

                foreach ($frame->get_subtree() as $f) {
                    if (!$f instanceof Text || trim($f->get_text()) === "") {
                        continue;
                    }

                    $text = trim($f->get_text());
                    $bottom = $f->get_position("y") + $f->get_margin_height();
                    $this->assertLessThanOrEqual($height - $margin + 0.01, $bottom, "`$text` exceeds the page");
                    $words = array_merge($words, preg_split('/\s+/', $text));
                }

                $pages[] = $words;
            }
        ]]);
        $dompdf->loadHtml("
            <style>
                @page { size: 300pt {$height}pt; margin: {$margin}pt; }
                body { margin: 0; font-size: 10pt; }
                table { width: 100%; border-collapse: collapse; }
                td, th { border: 1pt solid black; padding: 4pt; vertical-align: top; }
            </style>
            $body
        ");
        $dompdf->render();

        return $pages;
    }

    /**
     * Assert that all words exist exactly once, and in order.
     */
    private function assertContainsWords(int $count, string $prefix, array $pages): void
    {
        $words = array_values(array_filter(array_merge(...$pages), function (string $word) use ($prefix) {
            return preg_match("/^$prefix\d+$/", $word) === 1;
        }));

        $this->assertSame(explode(" ", self::words($count, $prefix)), $words);
    }

    public static function splitRowProvider(): array
    {
        $w = self::words(400);
        $a = self::words(150, "a");

        return [
            "text" => ["<table><tr><td>1</td><td>$w</td></tr></table>"],
            "separate borders" => ["<table style='border-collapse: separate'><tr><td>1</td><td>$w</td></tr></table>"],
            "multiple cells" => ["<table><tr><td>$a</td><td>$w</td></tr></table>"],
            "nested blocks" => ["<table><tr><td>1</td><td><div><p>x</p><p>$w</p></div></td></tr></table>"],
            "inline elements" => ["<table><tr><td>1</td><td><b>x <i>$w</i></b></td></tr></table>"],
            "nested table" => ["<table><tr><td>1</td><td><table><tr><td>$w</td></tr></table></td></tr></table>"],
            "rowspan" => ["<table><tr><td rowspan='3'>$w</td><td>1</td></tr><tr><td>2</td></tr><tr><td>3</td></tr></table>"],
            "specified height" => ["<table><tr><td>1</td><td style='height: 400pt; vertical-align: bottom'>$w</td></tr></table>"],
            "avoid, but too large" => ["<table style='page-break-inside: avoid'><tr><td>1</td><td>$w</td></tr></table>"]
        ];
    }

    /**
     * @dataProvider splitRowProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('splitRowProvider')]
    public function testLargeRowContinuesOnNextPage(string $table): void
    {
        $pages = $this->renderPages("<p>before</p>$table<p>after</p>");

        $this->assertGreaterThan(1, count($pages));
        $this->assertContainsWords(400, "w", $pages);
        $this->assertContains("after", end($pages));
    }

    public function testRowStartsOnCurrentPage(): void
    {
        $w = self::words(200);
        $pages = $this->renderPages("<p>before</p><table><tr><td>No</td><td>$w</td></tr></table>");

        $this->assertCount(2, $pages);
        $this->assertContains("before", $pages[0]);
        $this->assertContains("No", $pages[0]);
        $this->assertContains("w1", $pages[0]);
        $this->assertContains("w200", $pages[1]);
        $this->assertNotContains("No", $pages[1]);
    }

    public function testHeaderIsRepeated(): void
    {
        $w = self::words(400);
        $pages = $this->renderPages("<table><thead><tr><th>Head</th></tr></thead><tbody><tr><td>$w</td></tr></tbody></table>");

        $this->assertGreaterThan(1, count($pages));
        $this->assertContainsWords(400, "w", $pages);
        foreach ($pages as $words) {
            $this->assertSame("Head", $words[0]);
        }
    }

    public function testBreakInsideAvoidMovesRow(): void
    {
        $a = self::words(220, "a");
        $b = self::words(150, "b");
        $pages = $this->renderPages("
            <table>
                <tr><td>$a</td></tr>
                <tr style='page-break-inside: avoid'><td>$b</td></tr>
            </table>
        ");

        $this->assertCount(2, $pages);
        $this->assertSame(explode(" ", $a), $pages[0]);
        $this->assertSame(explode(" ", $b), $pages[1]);
    }

    public function testOrphansMoveRow(): void
    {
        $rows = str_repeat("<tr><td>a<br>b</td></tr>", 12);
        $pages = $this->renderPages("<table>$rows</table>");

        // Rows of two lines can't be split
        foreach ($pages as $words) {
            $this->assertSame("a", $words[0]);
            $this->assertSame("b", end($words));
        }
    }

    public function testRowspanKeepsColumnsOnNextPage(): void
    {
        $x = [];
        $rows = "";
        for ($i = 2; $i <= 30; $i++) {
            $rows .= "<tr><td>r$i</td></tr>";
        }

        $dompdf = new Dompdf();
        $dompdf->setCallbacks([[
            "event" => "end_page_render",
            "f" => function (Frame $frame) use (&$x) {
                foreach ($frame->get_subtree() as $f) {
                    if ($f instanceof Text && preg_match('/^r\d+$/', $f->get_text())) {
                        $x[] = round($f->get_position("x"), 2);
                    }
                }
            }
        ]]);
        $dompdf->loadHtml("
            <style>@page { size: 300pt 300pt; margin: 20pt; }</style>
            <table><tr><td rowspan='30'>category</td><td>r1</td></tr>$rows</table>
        ");
        $dompdf->render();

        $this->assertGreaterThan(1, $dompdf->getCanvas()->get_page_count());
        $this->assertCount(30, $x);
        $this->assertCount(1, array_unique($x));
    }
}
