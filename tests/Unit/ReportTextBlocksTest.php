<?php

namespace Tests\Unit;

use App\Services\Reports\Builder\HtmlReport;
use App\Services\Reports\Document\Elements\Text;
use App\Services\Reports\Document\Input;
use App\Services\Reports\Document\InvalidReportDocument;
use App\Services\Reports\Document\Limits;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\Document\Writers\ExcelWriter;
use App\Services\Reports\Document\Writers\PowerPointWriter;
use App\Services\Reports\Document\Writers\WordWriter;
use App\Services\Reports\Saved\ReportDefinition;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

/** X8.5a: ordered, lightly formatted text (paragraph, sub-heading, bullet, **bold**) in a report document. */
class ReportTextBlocksTest extends TestCase
{
    private function document(array $text, string $locale = 'en'): ReportDocument
    {
        return ReportDocument::fromArray([
            'title' => 'T', 'locale' => $locale, 'numbers' => ['total' => '12,500'],
            'pages' => [['type' => 'page', 'title' => 'P', 'elements' => [$text]]],
        ]);
    }

    private function blocks(): array
    {
        return ['type' => 'text', 'blocks' => [
            ['kind' => 'h', 'text' => 'Heading **one**'],
            ['kind' => 'p', 'text' => 'Total {{n:total}} is **bold <b>** and ** stray'],
            ['kind' => 'li', 'text' => 'First <script>'],
            ['kind' => 'li', 'text' => 'Second **x**'],
            ['kind' => 'p', 'text' => 'After list'],
        ]];
    }

    private function part(string $bytes, string $name): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rt');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName($name);
        $zip->close();
        unlink($path);

        return $xml;
    }

    public function test_spans_mark_only_matched_pairs(): void
    {
        $this->assertSame([['a ', false], ['b', true], [' c', false]], Input::spans('a **b** c'));
        $this->assertSame([['a ** b', false]], Input::spans('a ** b'));
        $this->assertSame([['****', false]], Input::spans('****'));
        $this->assertSame('a b c', Input::plain('a **b** c'));
    }

    public function test_blocks_are_read_in_order_with_numbers_resolved(): void
    {
        $element = $this->document($this->blocks())->pages[0]->elements[0];
        $this->assertInstanceOf(Text::class, $element);
        $this->assertSame(['h', 'p', 'li', 'li', 'p'], array_column($element->ordered(), 'kind'));
        $this->assertStringStartsWith('Total 12,500 is', $element->ordered()[1]['text']);
        $this->assertSame([], $element->paragraphs);
    }

    public function test_the_old_form_orders_paragraphs_then_bullets(): void
    {
        $element = $this->document(['type' => 'text', 'paragraphs' => ['A', 'B'], 'bullets' => ['C']])->pages[0]->elements[0];
        $this->assertSame([['kind' => 'p', 'text' => 'A'], ['kind' => 'p', 'text' => 'B'], ['kind' => 'li', 'text' => 'C']], $element->ordered());
        $html = app(HtmlReport::class)->page($this->document(['type' => 'text', 'paragraphs' => ['A', 'B'], 'bullets' => ['C', 'D']]));
        $this->assertStringContainsString('<p class="rd-text">A</p><p class="rd-text">B</p><ul class="rd-bullets"><li>C</li><li>D</li></ul>', $html);
    }

    public function test_bad_blocks_are_refused(): void
    {
        $refused = function (array $text, string $part) {
            try {
                $this->document($text);
                $this->fail('Accepted: '.$part);
            } catch (InvalidReportDocument $e) {
                $this->assertStringContainsString($part, $e->getMessage());
            }
        };
        $refused(['type' => 'text', 'blocks' => [['kind' => 'x', 'text' => 'a']]], 'blocks.0.kind');
        $refused(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 5]]], 'blocks.0.text');
        $refused(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 'a', 'html' => '<b>']]], 'unknown key "html"');
        $refused(['type' => 'text', 'blocks' => [['kind' => 'p']]], 'missing key "text"');
        $refused(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 'a']], 'bullets' => ['b']], 'cannot be combined');
        $refused(['type' => 'text', 'blocks' => []], 'at least 1');
        $refused(['type' => 'text', 'blocks' => array_fill(0, Limits::TEXT_BLOCKS + 1, ['kind' => 'p', 'text' => 'a'])], 'at most');
        $refused(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => str_repeat('a', Limits::PARAGRAPH + 1)]]], 'longer than');
        $refused(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => '{{n:nope}}']]], 'no number was given');
    }

    public function test_html_is_escaped_and_ordered(): void
    {
        $html = app(HtmlReport::class)->page($this->document($this->blocks()));
        $this->assertStringContainsString('<h4 class="rd-subhead">Heading one</h4>', $html);
        $this->assertStringContainsString('Total 12,500 is <strong>bold &lt;b&gt;</strong> and ** stray', $html);
        $this->assertStringContainsString('<ul class="rd-bullets"><li>First &lt;script&gt;</li><li>Second <strong>x</strong></li></ul>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertLessThan(strpos($html, 'After list'), strpos($html, '</ul>'));
    }

    public function test_word_has_real_paragraphs_headings_lists_and_bold_in_order(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $xml = $this->part((new WordWriter)->toString($this->document($this->blocks(), $locale)), 'word/document.xml');
            $this->assertStringContainsString('<w:pStyle w:val="SubHeading"/>', $xml);
            $this->assertStringContainsString('<w:t xml:space="preserve">Heading one</w:t>', $xml);
            $this->assertSame(2, substr_count($xml, '<w:numId w:val="1"/>'));
            $this->assertStringContainsString('<w:b/><w:bCs/>'.($locale === 'ar' ? '<w:rtl/>' : '').'</w:rPr><w:t xml:space="preserve">x</w:t>', $xml);
            $this->assertStringContainsString('First &lt;script&gt;', $xml);
            $this->assertStringNotContainsString('**x**', $xml);
            $this->assertLessThan(strpos($xml, 'After list'), strpos($xml, 'Second '));
            $this->assertLessThan(strpos($xml, 'Total 12,500'), strpos($xml, 'Heading one'));
            $this->assertStringContainsString('w:styleId="SubHeading"', $this->part((new WordWriter)->toString($this->document($this->blocks(), $locale)), 'word/styles.xml'));
        }
    }

    public function test_powerpoint_keeps_order_bold_and_heading(): void
    {
        $xml = '';
        $bytes = (new PowerPointWriter)->toString($this->document($this->blocks()));
        for ($i = 1; $i <= 4; $i++) {
            $xml .= $this->part($bytes, 'ppt/slides/slide'.$i.'.xml');
        }
        $this->assertStringContainsString('<a:t>Heading one</a:t>', $xml);
        $this->assertSame(2, substr_count($xml, '<a:buChar'));
        $this->assertMatchesRegularExpression('/<a:rPr[^>]*\bb="1"[^>]*>.*?<a:t>x<\/a:t>/s', $xml);
        $this->assertStringNotContainsString('**', str_replace('** stray', '', $xml));
        $this->assertLessThan(strpos($xml, 'After list'), strpos($xml, 'Second '));
        $this->assertLessThan(strpos($xml, 'Total'), strpos($xml, 'Heading one'));
    }

    public function test_excel_still_builds_with_blocks(): void
    {
        $this->assertNotSame('', (new ExcelWriter)->toString($this->document($this->blocks())));
    }

    public function test_a_saved_definition_may_hold_blocks(): void
    {
        $definition = app(ReportDefinition::class);
        $count = ['source' => 'projects', 'measures' => [['type' => 'count']]];
        $page = fn (array $text) => [['type' => 'page', 'title' => 'x', 'items' => [$text]]];
        $definition->validate($page(['type' => 'text', 'blocks' => [['kind' => 'h', 'text' => 'H'], ['kind' => 'p', 'text' => 'N {{n:all}} **b**']],
            'numbers' => [['key' => 'all', 'data' => $count]]]));

        $refuse = function (array $text) use ($definition, $page) {
            try {
                $definition->validate($page($text));
                $this->fail('Accepted');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        };
        $refuse(['type' => 'text', 'blocks' => [['kind' => 'x', 'text' => 'a']]]);
        $refuse(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 5]]]);
        $refuse(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 'a', 'extra' => 1]]]);
        $refuse(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => 'a']], 'paragraphs' => ['b']]);
        $refuse(['type' => 'text', 'blocks' => []]);
        $refuse(['type' => 'text', 'blocks' => array_fill(0, ReportDefinition::MAX_LINES + 1, ['kind' => 'p', 'text' => 'a'])]);
        $refuse(['type' => 'text', 'blocks' => [['kind' => 'p', 'text' => '{{n:missing}}']]]);
    }
}
