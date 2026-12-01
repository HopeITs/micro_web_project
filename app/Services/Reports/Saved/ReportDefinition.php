<?php

namespace App\Services\Reports\Saved;

use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\Field;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Validation\ValidationException;

/**
 * The shape a saved report's `pages` may have (docs/planning/x6-simple-ui/reports-plan.md §2). It is a strict whitelist: author
 * text and data definitions only, so computed values and records have nowhere to go. An optional key may be left out or null.
 *
 *   pages   [cover | contents | page]
 *   cover   {type, title, subtitle?}
 *   contents{type}                                          drawn from the section items
 *   page    {type, title, items: [item]}
 *   item    {type: section, title}
 *           {type: note, text}
 *           {type: text, paragraphs?: [text], bullets?: [text], numbers?: [{key, data: value}]}   "{{n:key}}" in the text
 *           {type: cards, cards: [{label, data: value}]}
 *           {type: table, data: series, title?, total?: bool}
 *           {type: chart, chart: bar|hbar|pie, data: series, title?}
 *   series  {source, rows: dimension, columns?: dimension, measures: [measure], filters?: [filter]}
 *   value   {source, measures: [one measure], filters?: [filter]}
 *   dimension {field, grain?: year|month, groups?: [{label, values: [id]}], bands?: [{label, from?: int, to?: int}]}
 *   measure {type, field?, label?, of?: total|row|column (share only), filters?: [filter]}
 *   filter  {field, op, values?}                            never the city (a report parameter), a text or a sensitive field
 *
 * Sources and field keys are checked against the dataset registry, filter values as QuerySpec checks them. Every text the author
 * types is refused when it holds a national or mobile number.
 */
final class ReportDefinition
{
    public const CHARTS = ['bar', 'hbar', 'pie'];

    public const SHARE_OF = ['total', 'row', 'column'];

    public const MAX_BYTES = 262144;

    public const MAX_PAGES = 60;

    public const MAX_ITEMS = 20;

    public const MAX_TITLE = 200;

    public const MAX_LABEL = 120;

    public const MAX_TEXT = 2000;

    public const MAX_LINES = 40;

    public const MAX_NUMBERS = 30;

    public const MAX_CARDS = 12;

    public const MAX_MEASURES = 8;

    public const MAX_FILTERS = 20;

    public const MAX_GROUPS = 30;

    private const KEY = '/\A[a-z][a-z0-9_]{0,31}\z/';

    private int $page = 0;

    /** @var array<string, Dataset> */
    private array $datasets = [];

    /** @throws ValidationException on `pages`, naming the page and the part */
    public function validate(mixed $pages): void
    {
        $this->page = 0;
        $this->datasets = [];
        $json = json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $this->refuse('pages');
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['pages' => __('report_saved.errors.too_large')]);
        }
        foreach ($this->items($pages, 'pages', self::MAX_PAGES, 1) as $i => $page) {
            $this->page = $i + 1;
            $this->page($page);
        }
    }

    private function page(mixed $page): void
    {
        match (is_array($page) ? ($page['type'] ?? null) : null) {
            'cover' => $this->cover($page),
            'contents' => $this->keys($page, 'page', ['type']),
            'page' => $this->contentPage($page),
            default => $this->refuse('type'),
        };
    }

    private function cover(array $page): void
    {
        $this->keys($page, 'cover', ['type', 'title'], ['subtitle']);
        $this->text($page['title'], 'title', self::MAX_TITLE);
        if (isset($page['subtitle'])) {
            $this->text($page['subtitle'], 'subtitle', self::MAX_TITLE);
        }
    }

    private function contentPage(array $page): void
    {
        $this->keys($page, 'page', ['type', 'title', 'items']);
        $this->text($page['title'], 'title', self::MAX_TITLE);
        foreach ($this->items($page['items'], 'items', self::MAX_ITEMS) as $i => $item) {
            $this->item($item, "items.{$i}");
        }
    }

    private function item(mixed $item, string $at): void
    {
        switch (is_array($item) ? ($item['type'] ?? null) : null) {
            case 'section':
                $this->keys($item, $at, ['type', 'title']);
                $this->text($item['title'], "{$at}.title", self::MAX_TITLE);
                break;
            case 'note':
                $this->keys($item, $at, ['type', 'text']);
                $this->text($item['text'], "{$at}.text", self::MAX_TEXT);
                break;
            case 'text':
                $this->textItem($item, $at);
                break;
            case 'cards':
                $this->keys($item, $at, ['type', 'cards']);
                foreach ($this->items($item['cards'], "{$at}.cards", self::MAX_CARDS, 1) as $i => $card) {
                    $this->keys($card, "{$at}.cards.{$i}", ['label', 'data']);
                    $this->text($card['label'], "{$at}.cards.{$i}.label", self::MAX_LABEL);
                    $this->data($card['data'], "{$at}.cards.{$i}.data", false);
                }
                break;
            case 'table':
                $this->keys($item, $at, ['type', 'data'], ['title', 'total']);
                if (isset($item['total']) && ! is_bool($item['total'])) {
                    $this->refuse("{$at}.total");
                }
                $this->titled($item, $at);
                break;
            case 'chart':
                $this->keys($item, $at, ['type', 'chart', 'data'], ['title']);
                if (! in_array($item['chart'], self::CHARTS, true)) {
                    $this->refuse("{$at}.chart");
                }
                $this->titled($item, $at);
                break;
            default:
                $this->refuse("{$at}.type");
        }
    }

    private function titled(array $item, string $at): void
    {
        if (isset($item['title'])) {
            $this->text($item['title'], "{$at}.title", self::MAX_TITLE);
        }
        $this->data($item['data'], "{$at}.data", true);
    }

    private function textItem(array $item, string $at): void
    {
        $this->keys($item, $at, ['type'], ['paragraphs', 'bullets', 'numbers']);
        $numbers = [];
        foreach ($this->items($item['numbers'] ?? [], "{$at}.numbers", self::MAX_NUMBERS) as $i => $number) {
            $this->keys($number, "{$at}.numbers.{$i}", ['key', 'data']);
            $key = $number['key'];
            if (! is_string($key) || preg_match(self::KEY, $key) !== 1 || isset($numbers[$key])) {
                $this->refuse("{$at}.numbers.{$i}.key");
            }
            $this->contactFree($key);
            $numbers[$key] = true;
            $this->data($number['data'], "{$at}.numbers.{$i}.data", false);
        }
        $lines = 0;
        foreach (['paragraphs', 'bullets'] as $part) {
            foreach ($this->items($item[$part] ?? [], "{$at}.{$part}", self::MAX_LINES) as $i => $line) {
                $this->text($line, "{$at}.{$part}.{$i}", self::MAX_TEXT);
                preg_match_all('/\{\{(.*?)\}\}/su', $line, $found);
                foreach ($found[1] as $placeholder) {
                    if (! str_starts_with($placeholder, 'n:') || ! isset($numbers[substr($placeholder, 2)])) {
                        $this->refuse("{$at}.{$part}.{$i}");
                    }
                }
                $lines++;
            }
        }
        if ($lines === 0) {
            $this->refuse("{$at}.paragraphs");
        }
    }

    /** @param  bool  $series  rows (and optionally columns) are grouped; otherwise the data is one value */
    private function data(mixed $data, string $at, bool $series): void
    {
        $this->keys($data, $at, $series ? ['source', 'rows', 'measures'] : ['source', 'measures'], $series ? ['columns', 'filters'] : ['filters']);
        $dataset = is_string($data['source']) ? ($this->datasets[$data['source']] ??= DatasetRegistry::find($data['source'])) : null;
        if ($dataset === null) {
            $this->refuse("{$at}.source");
        }
        if ($series) {
            $rows = $this->dimension($dataset, $data['rows'], "{$at}.rows");
            if (isset($data['columns']) && $this->dimension($dataset, $data['columns'], "{$at}.columns") === $rows) {
                $this->refuse("{$at}.columns");
            }
        }
        foreach ($this->items($data['measures'], "{$at}.measures", $series ? self::MAX_MEASURES : 1, 1) as $i => $measure) {
            $this->measure($dataset, $measure, "{$at}.measures.{$i}");
        }
        $this->filters($dataset, $data['filters'] ?? [], "{$at}.filters");
    }

    /** @return string the field key */
    private function dimension(Dataset $dataset, mixed $dimension, string $at): string
    {
        $this->keys($dimension, $at, ['field'], ['grain', 'groups', 'bands']);
        $field = $this->field($dataset, $dimension['field'], "{$at}.field");
        [$grain, $groups, $bands] = [$dimension['grain'] ?? null, $dimension['groups'] ?? null, $dimension['bands'] ?? null];
        if ($bands !== null) {
            // User-defined ranges over a number, such as ages.
            if ($field->type !== 'number' || $grain !== null || $groups !== null) {
                $this->refuse("{$at}.bands");
            }
            foreach ($this->items($bands, "{$at}.bands", self::MAX_GROUPS, 1) as $i => $band) {
                $this->band($band, "{$at}.bands.{$i}");
            }

            return $field->key;
        }
        if (! isset($dataset->groupable()[$field->key])) {
            $this->refuse("{$at}.field");
        }
        if ($grain !== null && ($field->type !== 'date' || ! in_array($grain, Dataset::GRAINS, true))) {
            $this->refuse("{$at}.grain");
        }
        if ($groups !== null) {
            // Listed values merged under one name.
            if (! $field->hasOptions()) {
                $this->refuse("{$at}.groups");
            }
            foreach ($this->items($groups, "{$at}.groups", self::MAX_GROUPS, 1) as $i => $group) {
                $this->keys($group, "{$at}.groups.{$i}", ['label', 'values']);
                $this->text($group['label'], "{$at}.groups.{$i}.label", self::MAX_LABEL);
                if (QuerySpec::filterErrors($dataset, ['field' => $field->key, 'op' => 'in', 'values' => $group['values']]) !== []) {
                    $this->refuse("{$at}.groups.{$i}.values");
                }
            }
        }

        return $field->key;
    }

    private function band(mixed $band, string $at): void
    {
        $this->keys($band, $at, ['label'], ['from', 'to']);
        $this->text($band['label'], "{$at}.label", self::MAX_LABEL);
        [$from, $to] = [$band['from'] ?? null, $band['to'] ?? null];
        foreach ([$from, $to] as $bound) {
            if ($bound !== null && (! is_int($bound) || abs($bound) > 1_000_000_000)) {
                $this->refuse($at);
            }
        }
        if (($from === null && $to === null) || ($from !== null && $to !== null && $from > $to)) {
            $this->refuse($at);
        }
    }

    private function measure(Dataset $dataset, mixed $measure, string $at): void
    {
        $this->keys($measure, $at, ['type'], ['field', 'label', 'of', 'filters']);
        $type = $measure['type'];
        if (! in_array($type, ReportSpec::MEASURES, true)) {
            $this->refuse("{$at}.type");
        }
        $field = $measure['field'] ?? null;
        if (in_array($type, ReportSpec::FIELD_MEASURES, true)
            ? ! is_string($field) || ! isset($dataset->measurable()[$field])
            : $field !== null) {
            $this->refuse("{$at}.field");
        }
        if (isset($measure['of']) && ($type !== 'share' || ! in_array($measure['of'], self::SHARE_OF, true))) {
            $this->refuse("{$at}.of");
        }
        if (isset($measure['label'])) {
            $this->text($measure['label'], "{$at}.label", self::MAX_LABEL);
        }
        $this->filters($dataset, $measure['filters'] ?? [], "{$at}.filters");
    }

    private function filters(Dataset $dataset, mixed $filters, string $at): void
    {
        foreach ($this->items($filters, $at, self::MAX_FILTERS) as $i => $filter) {
            $this->keys($filter, "{$at}.{$i}", ['field', 'op'], ['values']);
            $field = $this->field($dataset, $filter['field'], "{$at}.{$i}.field");
            // Free text could hold a name; cities are chosen in the report's parameters.
            if ($field->type === 'text' || $field->key === 'city') {
                $this->refuse("{$at}.{$i}.field");
            }
            if (! is_string($filter['op']) || QuerySpec::filterErrors($dataset, ['field' => $field->key, 'op' => $filter['op'], 'values' => $filter['values'] ?? []]) !== []) {
                $this->refuse("{$at}.{$i}");
            }
        }
    }

    private function field(Dataset $dataset, mixed $key, string $at): Field
    {
        $field = is_string($key) ? $dataset->field($key) : null;
        if ($field === null || $field->sensitive || $field->contact) {
            $this->refuse($at);
        }

        return $field;
    }

    /** An object holding every required key and nothing outside the two lists. */
    private function keys(mixed $value, string $at, array $required, array $optional = []): void
    {
        if (! is_array($value)
            || array_diff($required, array_keys($value)) !== []
            || array_diff(array_keys($value), $required, $optional) !== []) {
            $this->refuse($at);
        }
    }

    private function items(mixed $value, string $at, int $max, int $min = 0): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $min || count($value) > $max) {
            $this->refuse($at);
        }

        return $value;
    }

    /** Text the author typed: kept as written. */
    private function text(mixed $value, string $at, int $max): void
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            $this->refuse($at);
        }
        $this->contactFree($value);
    }

    private function contactFree(string $text): void
    {
        if (ContactNumberCheck::found($text)) {
            throw ValidationException::withMessages(['pages' => __('report_saved.errors.contact_in_page', ['page' => $this->page])]);
        }
    }

    private function refuse(string $part): never
    {
        throw ValidationException::withMessages(['pages' => $this->page === 0
            ? __('report_saved.errors.pages', ['max' => self::MAX_PAGES])
            : __('report_saved.errors.page', ['page' => $this->page, 'part' => $part])]);
    }
}
