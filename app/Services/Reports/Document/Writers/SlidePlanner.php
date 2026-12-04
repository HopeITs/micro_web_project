<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\ContentsPage;
use App\Services\Reports\Document\CoverPage;
use App\Services\Reports\Document\Elements\Cards;
use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Element;
use App\Services\Reports\Document\Elements\Note;
use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\Elements\Table;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\ReportDocument;

/**
 * Lays a document out on 16:9 slides: one slide per page, continued on further slides when a table, a text or the page's
 * elements do not fit. Heights are estimates from the length of the text (PowerPoint does not reflow shapes itself).
 * All measures are EMU.
 *
 * A slide is ['kind' => 'cover'|'contents'|'content', 'title' => string, 'subtitle' => ?string, 'blocks' => [..], 'entries' => [..]];
 * a block is ['element' => Element, 'y' => int, 'h' => int] plus "from"/"count"/"total" (table rows) or "items" (text).
 */
final class SlidePlanner
{
    public const WIDTH = 12192000;

    public const HEIGHT = 6858000;

    public const LEFT = 457200;

    public const CONTENT_WIDTH = self::WIDTH - 2 * self::LEFT;

    public const TOP = 1080000;

    public const BOTTOM = 6270000;

    public const GAP = 114300;

    public const TABLE_TITLE = 360000;

    public const CARD_HEIGHT = 1250000;

    public const CARDS_PER_ROW = 4;

    private const CHART_MINIMUM = 2700000;

    private const SECTION_HEIGHT = 760000;

    /** A text piece longer than this is cut at a space so it can continue on the next slide. */
    private const TEXT_PIECE = 700;

    /** @var list<array<string, mixed>> */
    private array $slides = [];

    private int $cursor = self::TOP;

    /** @var array<string, int> "page:element" or "page:" => slide number */
    private array $positions = [];

    /** @return list<array<string, mixed>> */
    public static function plan(ReportDocument $document): array
    {
        return (new self)->run($document);
    }

    /** Point size of a table's text: wide tables use smaller type. */
    public static function tableFont(Table $table): int
    {
        return match (true) {
            count($table->headers) <= 6 => 13,
            count($table->headers) <= 10 => 11,
            default => 9,
        };
    }

    /** @return list<int> column widths in EMU, adding up to $width */
    public static function columnWidths(Table $table, int $width): array
    {
        $widths = array_map(fn (float $share) => (int) floor($share * $width), $table->columnShares());
        $widths[array_key_last($widths)] += $width - array_sum($widths);

        return $widths;
    }

    /**
     * @param  list<string|int|float|null>  $cells
     * @param  list<int>  $widths  the table's column widths on a slide, worked out once per table
     */
    public static function rowHeight(Table $table, array $cells, array $widths): int
    {
        $font = self::tableFont($table);
        $lines = 1;
        foreach (array_values($cells) as $column => $cell) {
            $lines = max($lines, self::lines($table->display($cell, $column), $widths[$column] - 182880, $font));
        }

        return max(320000, (int) ($lines * $font * 12700 * 1.3) + 91440);
    }

    private static function lines(string $text, int $width, int $font): int
    {
        // An average character is taken as 0.55 of the point size wide.
        $perLine = max(1, (int) floor($width / ($font * 12700 * 0.55)));
        $lines = 0;
        foreach (explode("\n", $text) as $line) {
            $lines += max(1, (int) ceil(mb_strlen($line) / $perLine));
        }

        return $lines;
    }

    /** @return list<array<string, mixed>> */
    private function run(ReportDocument $document): array
    {
        $contents = $document->contentsEntries();
        // The contents slides come first in the count, as their number does not depend on the page numbers they print.
        $contentsChunks = $this->contentsChunks($contents);

        foreach ($document->pages as $p => $page) {
            if ($page instanceof CoverPage) {
                $this->add('cover', $page->title, ['subtitle' => $page->subtitle]);
            } elseif ($page instanceof ContentsPage) {
                $title = $page->title ?? $document->label('contents');
                foreach ($contentsChunks as $i => $chunk) {
                    $this->add('contents', $i === 0 ? $title : $document->label('continued', ['title' => $title]), ['entries' => $chunk]);
                }
            } elseif ($page instanceof ContentPage) {
                $this->add('content', $page->title);
                $this->positions[$p.':'] = count($this->slides);
                foreach ($page->elements as $e => $element) {
                    $continued = $document->label('continued', ['title' => $page->title]);
                    $this->place($element, $continued, $p.':'.$e);
                }
                $this->stretch();
            }
        }

        foreach ($this->slides as &$slide) {
            foreach ($slide['entries'] as &$entry) {
                $entry['number'] = $this->positions[$entry['page'].':'.$entry['element']];
            }
        }
        unset($slide, $entry);

        return $this->slides;
    }

    private function contentsChunks(array $entries): array
    {
        $chunks = [[]];
        $used = 0;
        foreach ($entries as $entry) {
            $height = self::lines($entry['title'], (int) (self::CONTENT_WIDTH * 0.8), 15) * 260000 + 130000;
            if ($used + $height > self::BOTTOM - self::TOP - 400000 && $used > 0) {
                $chunks[] = [];
                $used = 0;
            }
            $chunks[array_key_last($chunks)][] = $entry + ['height' => $height];
            $used += $height;
        }

        return $chunks;
    }

    private function add(string $kind, string $title, array $more = []): void
    {
        if (count($this->slides) >= Limits::SLIDES) {
            Input::fail('document', 'the presentation would need more than '.Limits::SLIDES.' slides');
        }
        $this->slides[] = $more + ['kind' => $kind, 'title' => $title, 'subtitle' => null, 'blocks' => [], 'entries' => []];
        $this->cursor = self::TOP;
    }

    private function remaining(): int
    {
        return self::BOTTOM - $this->cursor;
    }

    private function isEmpty(): bool
    {
        return $this->slides[array_key_last($this->slides)]['blocks'] === [];
    }

    private function turn(string $continued): void
    {
        $this->stretch();
        $this->add('content', $continued);
    }

    private function put(array $block, int $height): void
    {
        $this->slides[array_key_last($this->slides)]['blocks'][] = $block + ['y' => $this->cursor, 'h' => $height];
        $this->cursor += $height + self::GAP;
    }

    private function place(Element $element, string $continued, string $key): void
    {
        if ($element instanceof Table) {
            $this->placeTable($element, $continued, $key);

            return;
        }
        if ($element instanceof Text) {
            $this->placeText($element, $continued, $key);

            return;
        }
        $height = match (true) {
            $element instanceof Section => self::SECTION_HEIGHT,
            $element instanceof Chart => self::CHART_MINIMUM,
            $element instanceof Cards => (int) ceil(count($element->cards) / self::CARDS_PER_ROW) * (self::CARD_HEIGHT + self::GAP) - self::GAP,
            $element instanceof Note => min(self::BOTTOM - self::TOP, self::lines($element->text, self::CONTENT_WIDTH, 12) * 215000 + 120000),
        };
        if ($height > $this->remaining() && ! $this->isEmpty()) {
            $this->turn($continued);
        }
        $this->positions[$key] = count($this->slides);
        $this->put(['element' => $element], $height);
    }

    private function placeTable(Table $table, string $continued, string $key): void
    {
        $title = $table->title === null ? 0 : self::TABLE_TITLE;
        $widths = self::columnWidths($table, self::CONTENT_WIDTH);
        $header = self::rowHeight($table, $table->headers, $widths);
        $rows = $table->total === null ? $table->rows : [...$table->rows, $table->total];
        $heights = array_map(fn (array $row) => self::rowHeight($table, $row, $widths), $rows);
        // A table without rows still shows its header and a "no data" line.
        $empty = $rows === [] ? 320000 : 0;
        $from = 0;
        do {
            $height = $title + $header + $empty;
            $count = 0;
            while ($from + $count < count($rows) && $height + $heights[$from + $count] <= $this->remaining()) {
                $height += $heights[$from + $count];
                $count++;
            }
            $left = count($rows) - $from;
            // Do not start a table with a stub of one or two rows at the foot of a slide.
            if (! $this->isEmpty() && ($height > $this->remaining() || $count < min(3, $left))) {
                $this->turn($continued);

                continue;
            }
            if ($count === 0 && $left > 0) {
                $height += $heights[$from];
                $count = 1;
            }
            // The total row never travels alone.
            if ($table->total !== null && $count > 1 && $left - $count === 1) {
                $count--;
                $height -= $heights[$from + $count];
            }
            $this->positions[$key] ??= count($this->slides);
            $this->put([
                'element' => $table,
                'from' => $from,
                'count' => min($count, max(0, count($table->rows) - $from)),
                'total' => $table->total !== null && $from + $count === count($rows),
            ], $height);
            $from += $count;
            if ($from < count($rows)) {
                $this->turn($continued);
            }
        } while ($from < count($rows));
    }

    private function placeText(Text $text, string $continued, string $key): void
    {
        $pieces = [];
        foreach ($text->ordered() as $block) {
            $bullet = $block['kind'] === 'li';
            $heading = $block['kind'] === 'h';
            $content = $heading ? Input::plain($block['text']) : $block['text'];
            foreach (self::cut($content) as $i => $piece) {
                $pieces[] = [
                    'text' => $piece,
                    'bullet' => $bullet && $i === 0,
                    'indent' => $bullet,
                    'heading' => $heading,
                    'height' => $heading
                        ? self::lines($piece, self::CONTENT_WIDTH - 182880, 18) * 300000 + 160000
                        : self::lines(Input::plain($piece), self::CONTENT_WIDTH - ($bullet ? 400000 : 182880), 16) * 270000 + 80000,
                ];
            }
        }
        $items = [];
        $height = 91440;
        foreach ($pieces as $piece) {
            if ($height + $piece['height'] > $this->remaining() && ($items !== [] || ! $this->isEmpty())) {
                if ($items !== []) {
                    $this->positions[$key] ??= count($this->slides);
                    $this->put(['element' => $text, 'items' => $items], $height);
                    $items = [];
                    $height = 91440;
                }
                $this->turn($continued);
            }
            $items[] = $piece;
            $height += $piece['height'];
        }
        $this->positions[$key] ??= count($this->slides);
        $this->put(['element' => $text, 'items' => $items], $height);
    }

    /** @return list<string> */
    private static function cut(string $text): array
    {
        $pieces = [];
        while (mb_strlen($text) > self::TEXT_PIECE) {
            $head = mb_substr($text, 0, self::TEXT_PIECE);
            $space = max((int) mb_strrpos($head, ' '), (int) mb_strrpos($head, "\n"));
            $at = $space > self::TEXT_PIECE / 2 ? $space : self::TEXT_PIECE;
            $pieces[] = rtrim(mb_substr($text, 0, $at));
            $text = ltrim(mb_substr($text, $at));
        }
        // Many short lines are cut by line count as well.
        $pieces[] = $text;

        $result = [];
        foreach ($pieces as $piece) {
            foreach (array_chunk(explode("\n", $piece), 10) as $lines) {
                $result[] = implode("\n", $lines);
            }
        }

        return $result;
    }

    /** Gives the free height of the current slide to its charts, and centres a section title that stands alone. */
    private function stretch(): void
    {
        $index = array_key_last($this->slides);
        $blocks = $this->slides[$index]['blocks'];
        if (count($blocks) === 1 && $blocks[0]['element'] instanceof Section) {
            $this->slides[$index]['blocks'][0]['y'] = (int) ((self::TOP + self::BOTTOM - $blocks[0]['h']) / 2);

            return;
        }
        $charts = count(array_filter($blocks, fn (array $block) => $block['element'] instanceof Chart));
        $free = self::BOTTOM - ($this->cursor - self::GAP);
        if ($charts === 0 || $free <= 0) {
            return;
        }
        $shift = 0;
        foreach ($blocks as $i => $block) {
            $this->slides[$index]['blocks'][$i]['y'] += $shift;
            if ($block['element'] instanceof Chart) {
                $extra = intdiv($free, $charts);
                $this->slides[$index]['blocks'][$i]['h'] += $extra;
                $shift += $extra;
            }
        }
        $this->cursor = self::BOTTOM + self::GAP;
    }
}
