<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\ContentsPage;
use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Element;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\ReportDocument;

/**
 * The page numbers first shown on the Word contents page. Only Word knows the real layout, so these are estimates held in
 * PAGEREF fields: updating the fields (F9, or before printing) replaces them with the real numbers.
 */
final class WordPageEstimate
{
    /** Usable height of an A4 landscape page, in twips. */
    private const PAGE = 9300;

    /** @return array<string, int> "page:element" ("page:" for the page itself) => page number */
    public static function of(ReportDocument $document): array
    {
        $numbers = [];
        $current = 0;
        $contents = count($document->contentsEntries());
        foreach ($document->pages as $p => $page) {
            $current++;
            if ($page instanceof ContentsPage) {
                $current += intdiv(max(0, $contents - 1), 18);
            }
            if (! $page instanceof ContentPage) {
                continue;
            }
            $numbers[$p.':'] = $current;
            $used = 700;
            foreach ($page->elements as $e => $element) {
                $height = self::height($element);
                if ($used + $height > self::PAGE) {
                    if ($element instanceof Table || $element instanceof Text) {
                        // These flow over the page end.
                        $numbers[$p.':'.$e] = $current;
                        $used += $height;
                        $current += intdiv($used, self::PAGE);
                        $used %= self::PAGE;

                        continue;
                    }
                    $current++;
                    $used = 0;
                }
                $numbers[$p.':'.$e] = $current;
                $used += $height;
            }
        }

        return $numbers;
    }

    /** The height of a chart in the Word page, in EMU; horizontal bars grow with their number of bars. */
    public static function chartHeight(Chart $chart): int
    {
        $bars = $chart->kind === 'hbar' ? count($chart->categories) * count($chart->series) : 0;

        return min(5000000, max(3600000, $bars * 160000 + 1200000));
    }

    private static function height(Element $element): int
    {
        $lines = fn (string $text, int $perLine) => array_sum(array_map(
            fn (string $line) => max(1, (int) ceil(mb_strlen($line) / max(1, $perLine))),
            explode("\n", $text),
        ));

        return match (true) {
            $element instanceof Section => 900,
            $element instanceof Text => array_sum(array_map(fn (string $text) => $lines($text, 130) * 290 + 120, [...$element->paragraphs, ...$element->bullets])),
            $element instanceof Cards => (int) ceil(count($element->cards) / 4) * 1300 + 200,
            $element instanceof Chart => intdiv(self::chartHeight($element), 635) + 200,
            $element instanceof Note => $lines($element->text, 165) * 240 + 120,
            $element instanceof Table => (static function () use ($element, $lines) {
                $widths = SlidePlanner::columnWidths($element, 14838);
                $height = ($element->title === null ? 0 : 450) + 250;
                foreach ([$element->headers, ...$element->rows, ...($element->total === null ? [] : [$element->total])] as $row) {
                    $most = 1;
                    foreach ($row as $column => $cell) {
                        $most = max($most, $lines($element->display($cell, $column), intdiv($widths[$column] - 216, 105)));
                    }
                    $height += $most * 260 + 110;
                }

                return $height;
            })(),
        };
    }
}
