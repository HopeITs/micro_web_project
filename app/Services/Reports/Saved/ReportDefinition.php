<?php

namespace App\Services\Reports\Saved;

use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Validation\ValidationException;

/**
 * The ONE shape of a report's `pages` (docs/planning/x6-simple-ui/reports-plan.md §2), shared by the saved reports (ReportStore), the
 * computer (App\Services\Reports\Builder\ReportComputer) and the templates. It is a strict whitelist: author text and data definitions
 * only, so computed values and records have nowhere to go. An optional key may be left out or null; any other key is refused.
 *
 *   pages    [cover | contents | page]
 *   cover    {type, title, subtitle?}                          the computer adds the cities and years actually used
 *   contents {type, title?}                                   drawn from the section items
 *   page     {type, title, items: [item]}
 *   item     {type: section, title}
 *            {type: note, text, numbers?: [number]}
 *            {type: text, paragraphs?: [text], bullets?: [text] | blocks?: [{kind: p|h|li, text}], numbers?: [number]}   "{{n:key}}" in the text
 *            {type: cards, cards: [{label, ...ref}]}           one card per definition
 *            {type: cards, data, measure?}                     one card per row of the data
 *            {type: table, data, title?, total?: bool, sort?}
 *            {type: chart, chart: bar|hbar|pie, data, title?, percent?: bool, sort?}
 *   sort     {by: "#label" | measure key, dir: asc|desc}   X6.3: the order of the rows (one row field only); "not set" stays last
 *   number   {key, ...ref}
 *   ref      {data, measure?: key, row?: group key | "#top", column?: group key, show?: value|percent|label}
 *   data     {source, rows?, subrows?, columns?, measures, filters?, where?}   = a ReportSpec (App\Support\Datasets\ReportSpec) plus its source:
 *            rows / columns {field, grain?, groups?: [{label, values: [option]}], bands?: [{from?, to?, label?}], empty?: show|exclude}
 *            subrows  [dimension]  X5.7: more row fields under rows (nested rows with subtotals), in a table only
 *            measures [{key?, type, field?, filters?, where?, percent?: row|column|total, label?}]
 *            filters  [{field, op, values?}]   all must hold
 *            where    {join: and|or, groups: [{join: and|or, items: [{field, op, values?} | {relation, op: has|has_not, values?, who?}]}]}   X5.7
 *            A table, a chart or a "cards per row" needs rows; a single value may leave them out (its grand total is used).
 *
 * The data is checked by ReportSpec itself (fields, groups, bands, measures and filters of the source), plus the report rules: no field
 * may be sensitive or a national / mobile number (so a report can never group, filter or count by them), no filter on free text or on
 * the city (the cities are the report's parameter). Every text the author types is refused when it holds a national or mobile number.
 */
final class ReportDefinition
{
    public const CHARTS = ['bar', 'hbar', 'pie'];

    public const SHOW = ['value', 'percent', 'label'];

    /** X6.3: a table or chart sorted by its row labels (else by a measure key). */
    public const SORT_LABEL = '#label';

    public const SORT_DIRS = ['asc', 'desc'];

    /** The row of a reference that holds the largest value of its measure. */
    public const TOP = '#top';

    public const MAX_BYTES = 262144;

    public const MAX_PAGES = 60;

    public const MAX_ITEMS = 20;

    public const MAX_TITLE = 200;

    public const MAX_LABEL = 120;

    public const MAX_TEXT = 2000;

    public const MAX_LINES = 40;

    public const BLOCK_KINDS = ['p', 'h', 'li'];

    public const MAX_NUMBERS = 30;

    public const MAX_CARDS = 12;

    public const MAX_FILTERS = 20;

    private const KEY = '/\A[a-z][a-z0-9_]{0,31}\z/';

    private const DATA_KEYS = ['source', 'rows', 'subrows', 'columns', 'measures', 'filters', 'where'];

    private int $page = 0;

    /** @var array<string, Dataset> */
    private array $datasets = [];

    /**
     * The spec of a data definition (already validated by validate()): a value without rows reads its grand total, so any groupable
     * field of the source serves as rows (the city when there is one).
     *
     * @throws InvalidQuerySpec
     */
    public static function spec(Dataset $dataset, array $data): ReportSpec
    {
        unset($data['source']);
        if (($data['rows'] ?? null) === null) {
            $groupable = $dataset->groupable();
            $data['rows'] = isset($groupable['city']) ? 'city' : (string) array_key_first($groupable);
        }

        return ReportSpec::fromArray($data);
    }

    /**
     * A paid, left or overdue field stays part of the shape for an account that may not see it (Dataset::keepingHidden()), so a saved
     * report still opens and saves; ReportComputer leaves its figures out.
     *
     * @throws ValidationException on `pages`, naming the page and the part
     */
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
            'contents' => $this->contents($page),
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

    private function contents(array $page): void
    {
        $this->keys($page, 'contents', ['type'], ['title']);
        if (isset($page['title'])) {
            $this->text($page['title'], 'title', self::MAX_TITLE);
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
                $this->keys($item, $at, ['type', 'text'], ['numbers']);
                $numbers = $this->numbers($item['numbers'] ?? [], "{$at}.numbers");
                $this->line($item['text'], "{$at}.text", $numbers);
                break;
            case 'text':
                $this->textItem($item, $at);
                break;
            case 'cards':
                if (array_key_exists('data', $item)) {
                    $this->keys($item, $at, ['type', 'data'], ['measure']);
                    $spec = $this->data($item['data'], "{$at}.data", true, false);
                    $this->measureKey($spec, $item['measure'] ?? null, "{$at}.measure");
                    break;
                }
                $this->keys($item, $at, ['type', 'cards']);
                foreach ($this->items($item['cards'], "{$at}.cards", self::MAX_CARDS, 1) as $i => $card) {
                    $this->keys($card, "{$at}.cards.{$i}", ['label', 'data'], ['measure', 'row', 'column', 'show']);
                    $this->text($card['label'], "{$at}.cards.{$i}.label", self::MAX_LABEL);
                    $this->reference($card, "{$at}.cards.{$i}");
                }
                break;
            case 'table':
                $this->keys($item, $at, ['type', 'data'], ['title', 'total', 'sort']);
                if (isset($item['total']) && ! is_bool($item['total'])) {
                    $this->refuse("{$at}.total");
                }
                $this->titled($item, $at, true);
                break;
            case 'chart':
                $this->keys($item, $at, ['type', 'chart', 'data'], ['title', 'percent', 'sort']);
                if (! in_array($item['chart'], self::CHARTS, true)) {
                    $this->refuse("{$at}.chart");
                }
                if (isset($item['percent']) && ! is_bool($item['percent'])) {
                    $this->refuse("{$at}.percent");
                }
                $this->titled($item, $at, false);
                break;
            default:
                $this->refuse("{$at}.type");
        }
    }

    private function titled(array $item, string $at, bool $nested): void
    {
        if (isset($item['title'])) {
            $this->text($item['title'], "{$at}.title", self::MAX_TITLE);
        }
        $spec = $this->data($item['data'], "{$at}.data", true, $nested);
        if (array_key_exists('sort', $item)) {
            $sort = $item['sort'];
            $this->keys($sort, "{$at}.sort", ['by', 'dir']);
            if (! in_array($sort['dir'], self::SORT_DIRS, true) || ! is_string($sort['by']) || $spec->subrows !== []
                || ($sort['by'] !== self::SORT_LABEL && ! in_array($sort['by'], array_column($spec->measureList(), 'key'), true))) {
                $this->refuse("{$at}.sort");
            }
        }
    }

    private function textItem(array $item, string $at): void
    {
        $this->keys($item, $at, ['type'], ['paragraphs', 'bullets', 'blocks', 'numbers']);
        $numbers = $this->numbers($item['numbers'] ?? [], "{$at}.numbers");
        if (array_key_exists('blocks', $item)) {
            if (($item['paragraphs'] ?? []) !== [] || ($item['bullets'] ?? []) !== []) {
                $this->refuse("{$at}.blocks");
            }
            foreach ($this->items($item['blocks'], "{$at}.blocks", self::MAX_LINES, 1) as $i => $block) {
                $this->keys($block, "{$at}.blocks.{$i}", ['kind', 'text']);
                if (! in_array($block['kind'], self::BLOCK_KINDS, true)) {
                    $this->refuse("{$at}.blocks.{$i}.kind");
                }
                $this->line($block['text'], "{$at}.blocks.{$i}.text", $numbers);
            }

            return;
        }
        $lines = 0;
        foreach (['paragraphs', 'bullets'] as $part) {
            foreach ($this->items($item[$part] ?? [], "{$at}.{$part}", self::MAX_LINES) as $i => $line) {
                $this->line($line, "{$at}.{$part}.{$i}", $numbers);
                $lines++;
            }
        }
        if ($lines === 0) {
            $this->refuse("{$at}.paragraphs");
        }
    }

    /** @return array<string, true> the keys of the numbers */
    private function numbers(mixed $numbers, string $at): array
    {
        $keys = [];
        foreach ($this->items($numbers, $at, self::MAX_NUMBERS) as $i => $number) {
            $this->keys($number, "{$at}.{$i}", ['key', 'data'], ['measure', 'row', 'column', 'show']);
            $key = $number['key'];
            if (! is_string($key) || preg_match(self::KEY, $key) !== 1 || isset($keys[$key])) {
                $this->refuse("{$at}.{$i}.key");
            }
            $keys[$key] = true;
            $this->reference($number, "{$at}.{$i}");
        }

        return $keys;
    }

    /** A line of text whose every "{{...}}" is a "{{n:key}}" of a defined number. */
    private function line(mixed $line, string $at, array $numbers): void
    {
        $this->text($line, $at, self::MAX_TEXT);
        preg_match_all('/\{\{(.*?)\}\}/su', $line, $found);
        foreach ($found[1] as $placeholder) {
            if (! str_starts_with($placeholder, 'n:') || ! isset($numbers[substr($placeholder, 2)])) {
                $this->refuse($at);
            }
        }
    }

    /** One value of a data definition: a measure (default the first), a row and a column (default their totals), shown as a value, a percent or the row's label. */
    private function reference(array $ref, string $at): void
    {
        $spec = $this->data($ref['data'], "{$at}.data", false, false);
        $this->measureKey($spec, $ref['measure'] ?? null, "{$at}.measure");
        foreach (['row', 'column'] as $part) {
            $key = $ref[$part] ?? null;
            if ($key !== null && (! is_string($key) || mb_strlen($key) > 64)) {
                $this->refuse("{$at}.{$part}");
            }
        }
        $hasRows = ($ref['data']['rows'] ?? null) !== null;
        if (isset($ref['row']) && ! $hasRows) {
            $this->refuse("{$at}.row");
        }
        if (isset($ref['column']) && ($ref['data']['columns'] ?? null) === null) {
            $this->refuse("{$at}.column");
        }
        $show = $ref['show'] ?? 'value';
        if (! in_array($show, self::SHOW, true) || ($show === 'label' && ($ref['row'] ?? null) === null)) {
            $this->refuse("{$at}.show");
        }
    }

    private function measureKey(ReportSpec $spec, mixed $key, string $at): void
    {
        if ($key !== null && (! is_string($key) || ! in_array($key, array_column($spec->measureList(), 'key'), true))) {
            $this->refuse($at);
        }
    }

    /**
     * @param  bool  $grouped  rows are required (a table, a chart, cards per row)
     * @param  bool  $nested  several row fields are allowed (a table only: a chart, a card and a number read one row field)
     */
    private function data(mixed $data, string $at, bool $grouped, bool $nested): ReportSpec
    {
        $this->keys($data, $at, $grouped ? ['source', 'rows', 'measures'] : ['source', 'measures'], self::DATA_KEYS);
        $dataset = is_string($data['source']) ? ($this->datasets[$data['source']] ??= DatasetRegistry::find($data['source'])?->keepingHidden()) : null;
        if ($dataset === null) {
            $this->refuse("{$at}.source");
        }
        if ($grouped && $data['rows'] === null) {
            $this->refuse("{$at}.rows");
        }
        foreach (['rows', 'columns'] as $dimension) {
            if (($data[$dimension] ?? null) !== null && ! is_array($data[$dimension])) {
                $this->refuse("{$at}.{$dimension}");
            }
        }
        if (! is_array($data['measures']) || ! array_is_list($data['measures']) || $data['measures'] === []) {
            $this->refuse("{$at}.measures");
        }
        if (isset($data['filters']) && (! is_array($data['filters']) || count($data['filters']) > self::MAX_FILTERS)) {
            $this->refuse("{$at}.filters");
        }
        if (isset($data['subrows']) && (! $nested || ! isset($data['rows']))) {
            $this->refuse("{$at}.subrows");
        }
        // The labels the author typed: a contact number is named as such before any other check.
        $dimensions = ['rows' => $data['rows'] ?? null, 'columns' => $data['columns'] ?? null];
        foreach (is_array($data['subrows'] ?? null) ? array_values($data['subrows']) : [] as $i => $sub) {
            $dimensions["subrows.{$i}"] = $sub;
        }
        foreach ($dimensions as $dimension => $value) {
            foreach (['groups', 'bands'] as $list) {
                foreach (is_array($value) ? (array) ($value[$list] ?? []) : [] as $item) {
                    if (is_array($item) && is_string($item['label'] ?? null)) {
                        $this->text($item['label'], "{$at}.{$dimension}.{$list}", self::MAX_LABEL);
                    }
                }
            }
        }
        foreach ($data['measures'] as $m) {
            if (is_array($m) && is_string($m['label'] ?? null)) {
                $this->text($m['label'], "{$at}.measures", self::MAX_LABEL);
            }
        }
        try {
            $spec = self::spec($dataset, $data);
            $errors = $spec->errors($dataset);
        } catch (InvalidQuerySpec) {
            $this->refuse($at);
        }
        if ($errors !== []) {
            $this->refuse($at);
        }

        // Sensitive and contact fields never, anywhere: a report cannot group, filter or count by them.
        // (X17.2: the rows picked in a list are ids only, and only a filter: ReportSpec refuses them anywhere else.)
        foreach (array_diff($spec->fieldKeys(), [Dataset::ROW]) as $key) {
            $field = $dataset->field($key);
            if ($field === null || $field->sensitive || $field->contact) {
                $this->refuse($at);
            }
        }
        // Free text could hold a name; cities are chosen in the report's parameters.
        $conditions = Conditions::filters($spec->where);
        $values = Conditions::values($spec->where);
        foreach ($spec->measureList() as $m) {
            array_push($conditions, ...Conditions::filters($m['where'] ?? null));
            array_push($values, ...Conditions::values($m['where'] ?? null));
        }
        // A number the author typed in a condition is author text too: never a national or mobile number.
        foreach ($values as $value) {
            if (is_scalar($value)) {
                $this->contactFree((string) $value);
            }
        }
        $filters = [...$spec->filters->filters, ...$conditions];
        foreach ($spec->measureList() as $m) {
            array_push($filters, ...$m['filters']);
        }
        foreach ($filters as $filter) {
            $field = $dataset->field($filter['field']);
            if ($field->key === Dataset::ROW ? preg_grep('/\A[0-9][0-9-]{0,60}\z/', array_map('strval', $filter['values']), PREG_GREP_INVERT) !== [] : $field->type === 'text' || $field->key === 'city') {
                $this->refuse("{$at}.filters");
            }
        }

        return $spec;
    }

    /** An object holding every required key and nothing outside the two lists. */
    private function keys(mixed $value, string $at, array $required, array $optional = []): void
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))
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
