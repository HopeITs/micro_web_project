<?php

namespace Tests\Unit;

use App\Services\Reports\Document\ContentPage;
use App\Services\Reports\Document\InvalidReportDocument;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\NumberFormat;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\Document\Writers\SpreadsheetText;
use Error;
use Tests\TestCase;

/** The report document of the reports plan §2: strict, bounded construction from arrays. */
class ReportDocumentTest extends TestCase
{
    private function document(array $elements, array $more = []): array
    {
        return $more + ['title' => 'Report', 'locale' => 'en', 'pages' => [['type' => 'page', 'title' => 'Page', 'elements' => $elements]]];
    }

    private function chart(array $more = []): array
    {
        return $more + ['type' => 'chart', 'kind' => 'bar', 'categories' => ['A', 'B'], 'series' => [['name' => 'S', 'values' => [1, null]]]];
    }

    private function assertRefused(array $data, string $part): void
    {
        try {
            ReportDocument::fromArray($data);
            $this->fail('Accepted: '.$part);
        } catch (InvalidReportDocument $e) {
            $this->assertStringContainsString($part, $e->getMessage());
        }
    }

    public function test_a_document_is_built_and_cannot_be_changed(): void
    {
        $document = ReportDocument::fromArray($this->document([
            ['type' => 'section', 'title' => 'First'],
            ['type' => 'text', 'paragraphs' => ['Total {{n:total}}, share {{ n:share }}'], 'bullets' => ['One']],
            ['type' => 'cards', 'cards' => [['value' => 12500, 'label' => 'People'], ['value' => 45.25, 'label' => 'Share', 'format' => 'percent']]],
            ['type' => 'table', 'headers' => ['Type', 2026], 'rows' => [['A', 1]], 'total' => ['Total', 1]],
            $this->chart(),
            ['type' => 'note', 'text' => 'Note'],
        ], ['locale' => 'ar', 'direction' => 'rtl', 'numbers' => ['total' => 12500, 'share' => '45%']]));

        $this->assertTrue($document->isRtl());
        $this->assertSame('rtl', $document->direction());
        /** @var ContentPage $page */
        $page = $document->pages[0];
        $this->assertSame('Total 12,500, share 45%', $page->elements[1]->paragraphs[0]);
        $this->assertSame('45.3%', $page->elements[2]->cards[1]->display());
        $this->assertSame(['Type', '2026'], $page->elements[3]->headers);
        $this->assertSame('المحتويات', $document->label('contents'));
        $this->expectException(Error::class);
        $page->elements[0]->title = 'Changed';
    }

    public function test_contents_come_from_sections_or_else_from_page_titles(): void
    {
        $data = $this->document([['type' => 'section', 'title' => 'Alpha']]);
        array_unshift($data['pages'], ['type' => 'cover', 'title' => 'Cover'], ['type' => 'contents']);
        $this->assertSame([['page' => 2, 'element' => 0, 'title' => 'Alpha']], ReportDocument::fromArray($data)->contentsEntries());
        $this->assertSame([['page' => 0, 'element' => null, 'title' => 'Page']], ReportDocument::fromArray($this->document([]))->contentsEntries());
    }

    public function test_anything_outside_the_contract_is_refused(): void
    {
        $this->assertRefused($this->document([], ['locale' => 'fr']), 'document.locale');
        $this->assertRefused($this->document([], ['direction' => 'rtl']), 'document.direction');
        $this->assertRefused($this->document([], ['colour' => 'red']), 'unknown key "colour"');
        $this->assertRefused(['title' => 'x', 'locale' => 'en', 'pages' => []], 'document.pages');
        $this->assertRefused(['title' => '  ', 'locale' => 'en', 'pages' => [['type' => 'contents']]], 'document.title');
        $this->assertRefused(['title' => 'x', 'locale' => 'en', 'pages' => [['type' => 'poster']]], 'pages.0.type');
        $this->assertRefused($this->document([['type' => 'image']]), 'pages.0.elements.0.type');
        $this->assertRefused($this->document([['type' => 'section']]), 'missing key "title"');
        $this->assertRefused($this->document([['type' => 'section', 'title' => ['x']]]), 'a string is needed');
        $this->assertRefused($this->document([['type' => 'text']]), 'a paragraph or a bullet');
        $this->assertRefused($this->document([['type' => 'text', 'paragraphs' => ['{{n:missing}}']]]), '"missing"');
        $this->assertRefused($this->document([['type' => 'table', 'headers' => ['A', 'B'], 'rows' => [['x']]]]), 'rows.0');
        $this->assertRefused($this->document([['type' => 'table', 'headers' => ['A'], 'rows' => [], 'total' => ['x', 'y']]]), 'total');
        $this->assertRefused($this->document([['type' => 'table', 'headers' => ['A'], 'rows' => [], 'formats' => ['money']]]), 'formats.0');
        $this->assertRefused($this->document([['type' => 'table', 'headers' => ['A'], 'rows' => [[true]]]]), 'rows.0.0');
        $this->assertRefused($this->document([$this->chart(['kind' => 'line'])]), 'kind');
        $this->assertRefused($this->document([$this->chart(['series' => [['name' => 'S', 'values' => [1]]]])]), '2 values are needed');
        $this->assertRefused($this->document([$this->chart(['series' => [['name' => 'S', 'values' => [1, '2']]]])]), 'finite number');
        $this->assertRefused($this->document([$this->chart(['series' => [['name' => 'S', 'values' => [1, INF]]]])]), 'finite number');
        $this->assertRefused($this->document([$this->chart(['kind' => 'pie', 'series' => [['name' => 'S', 'values' => [1, -1]]]])]), 'negative');
        $two = [['name' => 'S', 'values' => [1, 1]], ['name' => 'T', 'values' => [1, 1]]];
        $this->assertRefused($this->document([$this->chart(['kind' => 'pie', 'series' => $two])]), 'at most 1');
    }

    public function test_sizes_are_capped(): void
    {
        $this->assertRefused($this->document([], ['title' => str_repeat('a', Limits::TITLE + 1)]), 'longer than');
        $this->assertRefused($this->document([['type' => 'note', 'text' => str_repeat('a', 100000)]]), 'longer than');
        $page = ['type' => 'contents'];
        $this->assertRefused(['title' => 'x', 'locale' => 'en', 'pages' => array_fill(0, Limits::PAGES + 1, $page)], 'at most '.Limits::PAGES);
        $this->assertRefused($this->document(array_fill(0, Limits::ELEMENTS_PER_PAGE + 1, ['type' => 'note', 'text' => 'x'])), 'at most');
        $this->assertRefused($this->document([['type' => 'table', 'headers' => array_fill(0, Limits::TABLE_COLUMNS + 1, 'h'), 'rows' => []]]), 'at most');
        $this->assertRefused($this->document([['type' => 'table', 'headers' => ['h'], 'rows' => array_fill(0, Limits::TABLE_ROWS + 1, [1])]]), 'at most');
        $big = ['type' => 'table', 'headers' => array_fill(0, 11, 'h'), 'rows' => array_fill(0, Limits::TABLE_ROWS, array_fill(0, 11, 1))];
        $this->assertRefused($this->document(array_fill(0, 3, $big)), 'table cells');
        $categories = array_fill(0, Limits::CATEGORIES + 1, 'c');
        $this->assertRefused($this->document([$this->chart(['categories' => $categories])]), 'at most '.Limits::CATEGORIES);
        // A placeholder cannot be used to grow a paragraph past its limit.
        $this->assertRefused($this->document(
            [['type' => 'note', 'text' => str_repeat('{{n:a}}', 100)]],
            ['numbers' => ['a' => str_repeat('9', 100)]],
        ), 'longer than');
    }

    public function test_text_is_made_safe_for_xml(): void
    {
        $document = ReportDocument::fromArray($this->document(
            [['type' => 'note', 'text' => "a\x00b\x08c\x1Fd\u{FFFE}e\xC3\x28f\r\ng\th"]],
            ['title' => "Ti\x07tle\nnext"],
        ));
        $this->assertSame('Title next', $document->title);
        $this->assertSame("abcde?(f\ng h", $document->pages[0]->elements[0]->text);
    }

    public function test_number_formats(): void
    {
        $this->assertSame('2026', NumberFormat::Auto->text(2026));
        $this->assertSame('12,500', NumberFormat::Auto->text(12500));
        $this->assertSame('-3.5', NumberFormat::Auto->text(-3.5));
        $this->assertSame('1,125', NumberFormat::Integer->text(1125));
        $this->assertSame('7.00', NumberFormat::Decimal->text(7));
        $this->assertSame('45.2%', NumberFormat::Percent->text(45.2));
        $this->assertSame('', NumberFormat::Percent->text(null));
        $this->assertSame('n/a', NumberFormat::Integer->text('n/a'));
    }

    public function test_formula_injection_is_defused(): void
    {
        foreach (['=1+2', '+SUM(A1)', '-2+3', '@cmd', ' =1', '＝1', "\t=1", "\n=1"] as $text) {
            $this->assertSame("'".$text, SpreadsheetText::guard($text), $text);
        }
        foreach (['', '-', '+', '-5', '+12.5', '-3%', 'a=b', 'عدد', '65+'] as $text) {
            $this->assertSame($text, SpreadsheetText::guard($text), $text);
        }
    }
}
