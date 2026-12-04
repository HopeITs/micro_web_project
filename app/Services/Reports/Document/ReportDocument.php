<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

use App\Services\Reports\Document\Elements\Chart;
use App\Services\Reports\Document\Elements\Section;
use App\Services\Reports\Document\Elements\Table;

/**
 * The computed report (reports plan §2): the values are already worked out within the viewer's cities and permissions,
 * and this object is all a writer sees. Immutable; built only through fromArray(), which refuses anything outside the contract.
 *
 *   ['title', 'subtitle'?, 'locale' => 'ar'|'en', 'direction'?, 'numbers'? => [key => number|string], 'pages' => [
 *       ['type' => 'cover', 'title', 'subtitle'?],
 *       ['type' => 'contents', 'title'?],
 *       ['type' => 'page', 'title', 'elements' => [
 *           ['type' => 'section', 'title'],
 *           ['type' => 'text', 'paragraphs'? => [..], 'bullets'? => [..]]   or   ['type' => 'text', 'blocks' => [['kind' => 'p'|'h'|'li', 'text'], ..]] ("**bold**"),
 *           ['type' => 'cards', 'cards' => [['value', 'label', 'format'?]]],
 *           ['type' => 'table', 'title'?, 'headers' => [..], 'rows' => [[..]], 'total'? => [..], 'formats'? => [..]],
 *           ['type' => 'chart', 'kind' => 'bar'|'hbar'|'pie', 'title'?, 'category_label'?, 'categories' => [..],
 *               'series' => [['name', 'values' => [..]]], 'format'?],
 *           ['type' => 'note', 'text'],
 *       ]],
 *   ]]
 *
 * A format is auto (default), integer, decimal or percent. {{n:key}} in text and notes is filled from "numbers".
 */
final readonly class ReportDocument
{
    public const LOCALES = ['ar', 'en'];

    /** @param  list<Page>  $pages */
    private function __construct(
        public string $title,
        public ?string $subtitle,
        public string $locale,
        public array $pages,
    ) {}

    /** @throws InvalidReportDocument */
    public static function fromArray(array $data): self
    {
        $data = Input::object($data, 'document', ['title', 'locale', 'pages'], ['subtitle', 'direction', 'numbers']);
        $locale = Input::choice($data['locale'], 'document.locale', self::LOCALES);
        if (isset($data['direction'])) {
            Input::choice($data['direction'], 'document.direction', [$locale === 'ar' ? 'rtl' : 'ltr']);
        }
        $numbers = self::numbers($data['numbers'] ?? []);
        $pages = [];
        foreach (Input::list($data['pages'], 'document.pages', Limits::PAGES, 1) as $i => $page) {
            $pages[] = Page::fromInput($page, 'pages.'.$i, $numbers);
        }
        $document = new self(
            Input::line($data['title'], 'document.title', Limits::TITLE),
            Input::optionalLine($data['subtitle'] ?? null, 'document.subtitle', Limits::TITLE),
            $locale,
            $pages,
        );
        $document->checkTotals();

        return $document;
    }

    public function isRtl(): bool
    {
        return $this->locale === 'ar';
    }

    public function direction(): string
    {
        return $this->isRtl() ? 'rtl' : 'ltr';
    }

    /** A fixed word of the report in the document's own language, whatever the viewer's is. */
    public function label(string $key, array $replace = []): string
    {
        return (string) trans('report_doc.'.$key, $replace, $this->locale);
    }

    /**
     * The lines of the contents page: every section element, or, in a report without sections, every page title.
     * "element" is null when the line points at a whole page.
     *
     * @return list<array{page: int, element: int|null, title: string}>
     */
    public function contentsEntries(): array
    {
        $sections = $pages = [];
        foreach ($this->pages as $p => $page) {
            if (! $page instanceof ContentPage) {
                continue;
            }
            $pages[] = ['page' => $p, 'element' => null, 'title' => $page->title];
            foreach ($page->elements as $e => $element) {
                if ($element instanceof Section) {
                    $sections[] = ['page' => $p, 'element' => $e, 'title' => $element->title];
                }
            }
        }

        return $sections !== [] ? $sections : $pages;
    }

    /** @return array<string, string> */
    private static function numbers(mixed $given): array
    {
        if (! is_array($given) || count($given) > Limits::NUMBERS) {
            Input::fail('document.numbers', 'an object of at most '.Limits::NUMBERS.' numbers is needed');
        }
        $numbers = [];
        foreach ($given as $key => $value) {
            $value = Input::value($value, 'document.numbers.'.$key);
            $numbers[(string) $key] = NumberFormat::Auto->text($value);
        }

        return $numbers;
    }

    private function checkTotals(): void
    {
        $charts = $data = $cells = 0;
        $characters = mb_strlen($this->title.$this->subtitle);
        foreach ($this->pages as $page) {
            if (! $page instanceof ContentPage) {
                continue;
            }
            $characters += mb_strlen($page->title);
            foreach ($page->elements as $element) {
                $characters += $element->characters();
                if ($element instanceof Table || $element instanceof Chart) {
                    $data++;
                    $cells += $element->cellCount();
                    $charts += $element instanceof Chart ? 1 : 0;
                }
            }
        }
        if ($charts > Limits::CHARTS) {
            Input::fail('document', 'at most '.Limits::CHARTS.' charts allowed');
        }
        if ($data > Limits::DATA_ELEMENTS) {
            Input::fail('document', 'at most '.Limits::DATA_ELEMENTS.' tables and charts allowed');
        }
        if ($cells > Limits::CELLS) {
            Input::fail('document', 'at most '.Limits::CELLS.' table cells and chart points allowed');
        }
        if ($characters > Limits::CHARACTERS) {
            Input::fail('document', 'at most '.Limits::CHARACTERS.' characters of text allowed');
        }
    }
}
