<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Reports\Saved\ReportDefinition;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\Field;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * X6.3 R3c + X5.7 / X5.8: the editors of a report's items (ReportsPage). Each turns an item into a flat "draft" the page binds to, offers
 * only the sources the account may read and, of each, only the fields a report may use (never a sensitive or contact field, never free
 * text or the city as a condition) and the relations ("has / has not") whose records it may read in some city, and turns the draft back
 * into an item checked against those choices and then by ReportDefinition. Nothing here computes values.
 *
 *   $draft = $editor->draft($item);                 // a table or chart: source, row fields, columns, measures, conditions
 *   $item  = $editor->item($account, $draft);       // ValidationException on anything not allowed
 *   $draft = $editor->numbersDraft($item);          // the cards of a cards item, or the live numbers of a text or note
 *   $item  = $editor->numbersItem($account, $draft, $item);
 *
 * Kept as they are unless the user changes what they belong to: the value groups and bands of a dimension (dropped only when its field
 * changes), the conditions of the data and of each measure (an untouched condition list is written back exactly as it was, so an old
 * definition keeps its shape; a changed one is written as a condition tree "where"), and the keys of measures and of live numbers.
 */
final class ReportItemEditor
{
    public const KINDS = ['table', 'bar', 'hbar', 'pie'];

    /** The dimensions of a draft: the rows, the row fields under them and the columns. */
    public const DIMENSION = '/\A(rows|columns|subrows\.[01])\z/';

    /** Where a condition tree sits in a draft: the data, a measure, a card or live number. */
    public const TREE = '/\A(where|measures\.\d{1,2}\.where|entries\.\d{1,2}\.where)\z/';

    /** The operators the builder offers per field type (QuerySpec operators). */
    private const TYPE_OPS = [
        'enum' => ['in', 'not_in', 'empty', 'not_empty'],
        'lookup' => ['in', 'not_in', 'empty', 'not_empty'],
        'bool' => ['in', 'not_in', 'empty', 'not_empty'],
        'number' => ['between', 'gt', 'lt', 'empty', 'not_empty'],
        'money' => ['between', 'gt', 'lt', 'empty', 'not_empty'],
        'date' => ['between', 'gt', 'lt', 'empty', 'not_empty'],
    ];

    public function __construct(private ReportDefinition $definition, private AccountAccess $access) {}

    /** @return array<string, Dataset> the sources the account may read in some city */
    public function sources(WebAccount $account): array
    {
        return DatasetRegistry::readableBy($account);
    }

    private static function usable(Field $f): bool
    {
        return ! $f->sensitive && ! $f->contact;
    }

    /** @return array<string, array{label: string, date: bool, bands: bool, options: bool}> the fields a row or a column may use */
    public function dimensionFields(Dataset $dataset): array
    {
        $out = [];
        foreach ($dataset->groupable() as $key => $f) {
            if (self::usable($f)) {
                $out[$key] = ['label' => $f->label(), 'date' => $f->type === 'date', 'bands' => false, 'options' => $f->hasOptions(), 'basis' => false];
            }
        }
        foreach ($dataset->bandable() as $key => $f) {
            if (self::usable($f) && ! isset($out[$key])) {
                $out[$key] = ['label' => $f->label(), 'date' => false, 'bands' => true, 'options' => false, 'basis' => $dataset->reportDateSql($key) !== null];
            }
        }

        return $out;
    }

    /** @return array<string, string> the values of an option field (for value groups), value => label */
    public function fieldOptions(Dataset $dataset, string $key): array
    {
        $field = $dataset->field($key);

        return $field !== null && self::usable($field) && $field->hasOptions() ? $field->options() : [];
    }

    /** @return array<string, int> each value of a dimension's groups => the (first) group holding it */
    public static function groupOf(array $groups): array
    {
        $out = [];
        foreach (array_values($groups) as $g => $group) {
            foreach ((array) ($group['values'] ?? []) as $value) {
                $out[(string) $value] ??= $g;
            }
        }

        return $out;
    }

    /** @return array<string, string> number and money fields a measure may read */
    public function measureFields(Dataset $dataset): array
    {
        return array_map(fn (Field $f) => $f->label(), array_filter($dataset->measurable(), self::usable(...)));
    }

    /** @return list<string> the measures this source offers */
    public function measureTypes(Dataset $dataset): array
    {
        return array_values(array_filter([
            'count', 'distinct', 'share',
            ...($this->measureFields($dataset) === [] ? [] : ReportSpec::FIELD_MEASURES),
            $dataset->personKey() !== null ? 'persons' : null,
            $dataset->familyKey() !== null ? 'families' : null,
        ]));
    }

    /**
     * W4: every value a table may show, as the analysis workbench offers them: the measures above, the median of a number or money
     * field and the counts of rows where a field is recorded / not recorded.
     *
     * @return list<string>
     */
    public function tableTypes(Dataset $dataset): array
    {
        return [...$this->measureTypes($dataset), ...($this->measureFields($dataset) === [] ? [] : ReportSpec::STAT_MEASURES), ...ReportSpec::VALUE_COUNTS];
    }

    /** @return array<string, string>|null the fields a value type reads (null: a count of rows, no field) */
    public function fieldsFor(Dataset $dataset, string $type): ?array
    {
        return match (true) {
            in_array($type, [...ReportSpec::FIELD_MEASURES, ...ReportSpec::STAT_MEASURES], true) => $this->measureFields($dataset),
            in_array($type, ReportSpec::VALUE_COUNTS, true) => $this->countableFields($dataset),
            default => null,
        };
    }

    /** @return array<string, string> W4: every field whose recorded / not recorded rows a value may count (never sensitive or a contact number) */
    public function countableFields(Dataset $dataset): array
    {
        $out = [];
        foreach ($dataset->fields() as $key => $f) {
            if (! $f->sensitive && ! $f->contact) {
                $out[$key] = $f->label();
            }
        }

        return $out;
    }

    /** Types that may carry a share of the row, the column or the total. */
    public static function percentable(string $type): bool
    {
        return in_array($type, ['count', 'distinct', 'sum', ...ReportSpec::KEY_MEASURES, ...ReportSpec::VALUE_COUNTS], true);
    }

    /**
     * The fields a condition may test: filterable, never sensitive or a contact number, never free text (it could hold a name) or the
     * city (the report's parameter).
     *
     * @return array<string, array{label: string, type: string, ops: list<string>, options: array<string, string>, group: string}>
     */
    public function conditionFields(Dataset $dataset, bool $withOptions = true): array
    {
        $out = [];
        foreach ($dataset->filterable() as $key => $f) {
            if (! self::usable($f) || $key === 'city' || ! isset(self::TYPE_OPS[$f->type])) {
                continue;
            }
            $out[$key] = ['label' => $f->label(), 'type' => $f->type, 'ops' => self::TYPE_OPS[$f->type], 'options' => $withOptions && $f->hasOptions() ? $f->options() : [],
                'group' => $dataset->conditionGroup($key)];
        }

        return $out;
    }

    /** @return array<string, string> the relations "has / has not" may test for this account: those whose records it may read in some city */
    public function relations(WebAccount $account, Dataset $dataset): array
    {
        $out = [];
        foreach ($dataset->relations() as $key => $relation) {
            if ($this->access->citiesWithAll($account, [...$dataset->viewCapabilities(), ...$relation['capabilities']])->isNotEmpty()) {
                $out[$key] = __($relation['label']);
            }
        }

        return $out;
    }

    /**
     * What a relation may be asked besides "has / has not": its record's value (type "options" or "number"; null: none) and whose it is.
     *
     * @return array{type: ?string, options: array<string, string>, required: bool, who: bool}
     */
    public function relationChoices(Dataset $dataset, string $key): array
    {
        $relation = $dataset->relations()[$key];
        $value = $relation['value'];

        return ['type' => $value === null ? null : ($value->hasOptions() ? 'options' : 'number'), 'options' => $value?->options() ?? [],
            'required' => $relation['required'], 'who' => $relation['who']];
    }

    // ---------------------------------------------------------------- conditions <-> draft

    /** A condition tree as the form edits it; an empty tree (no groups) when there is none. */
    public static function treeDraft(?array $tree): array
    {
        $groups = [];
        foreach ((array) ($tree['groups'] ?? []) as $group) {
            $items = [];
            foreach ((array) ($group['items'] ?? []) as $item) {
                if (isset($item['relation'])) {
                    // Two values may be two options or a range: both are kept, relationItem() reads the one the relation takes.
                    $values = array_map(fn ($v) => (string) $v, array_values((array) ($item['values'] ?? [])));
                    $items[] = ['subject' => '@'.$item['relation'], 'op' => (string) $item['op'], 'values' => $values, 'from' => $values[0] ?? '', 'to' => $values[1] ?? '',
                        ...(($item['who'] ?? null) === 'family' ? ['who' => 'family'] : [])];

                    continue;
                }
                $values = array_values((array) ($item['values'] ?? []));
                $op = (string) ($item['op'] ?? '');
                $text = fn ($v) => $v === null ? '' : (string) $v;
                $items[] = ['subject' => (string) ($item['field'] ?? ''), 'op' => $op,
                    'values' => in_array($op, ['in', 'not_in'], true) ? array_map('strval', $values) : [],
                    'from' => in_array($op, ['between', 'gt', 'lt'], true) ? $text($values[0] ?? null) : '',
                    'to' => $op === 'between' ? $text($values[1] ?? null) : ''];
            }
            $groups[] = ['join' => (string) ($group['join'] ?? 'and'), 'items' => $items];
        }

        return ['join' => (string) ($tree['join'] ?? 'and'), 'groups' => $groups];
    }

    public static function emptyCondition(): array
    {
        return ['subject' => '', 'op' => '', 'values' => [], 'from' => '', 'to' => ''];
    }

    /** The first operator a new subject (a field or "@relation") takes. */
    public function firstOp(Dataset $dataset, string $subject): string
    {
        if (str_starts_with($subject, '@')) {
            return 'has';
        }

        return $this->conditionFields($dataset)[$subject]['ops'][0] ?? '';
    }

    /**
     * The tree a form describes (null: no condition), refused when it tests a field or relation the account may not use or is incomplete.
     * Conditions not chosen yet (no field) are left out, and so are groups left empty.
     */
    private function tree(WebAccount $account, Dataset $dataset, array $draft): ?array
    {
        $fields = $this->conditionFields($dataset);
        $relations = $this->relations($account, $dataset);
        $groups = [];
        foreach (array_values((array) ($draft['groups'] ?? [])) as $g => $group) {
            $items = [];
            foreach (array_values((array) ($group['items'] ?? [])) as $i => $item) {
                $subject = (string) ($item['subject'] ?? '');
                $op = (string) ($item['op'] ?? '');
                if ($subject === '') {
                    continue;
                }
                $where = ['group' => $g + 1, 'n' => $i + 1];
                if (str_starts_with($subject, '@')) {
                    $relation = substr($subject, 1);
                    if (! isset($relations[$relation]) || ! in_array($op, Conditions::RELATION_OPS, true)) {
                        $this->refuse(__('reports_page.edit_not_allowed'));
                    }
                    $one = Conditions::relationItem($dataset, $item);
                    if (Conditions::errors($dataset, ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$one]]]]) !== []) {
                        $this->refuse(__('reports_page.edit_condition_incomplete', $where));
                    }
                    $items[] = $one;

                    continue;
                }
                $field = $fields[$subject] ?? null;
                if ($field === null || ! in_array($op, Conditions::OPS, true) || ! in_array($op, $dataset->field($subject)->ops(), true)) {
                    $this->refuse(__('reports_page.edit_not_allowed'));
                }
                $items[] = ['field' => $subject, 'op' => $op, 'values' => $this->conditionValues($field, $op, $item, $where)];
            }
            if ($items !== []) {
                $groups[] = ['join' => in_array($group['join'] ?? null, Conditions::JOINS, true) ? $group['join'] : 'and', 'items' => $items];
            }
        }
        if ($groups === []) {
            return null;
        }

        return ['join' => in_array($draft['join'] ?? null, Conditions::JOINS, true) ? $draft['join'] : 'and', 'groups' => $groups];
    }

    /** @return list<mixed> */
    private function conditionValues(array $field, string $op, array $item, array $where): array
    {
        $incomplete = fn () => $this->refuse(__('reports_page.edit_condition_incomplete', $where));
        if (in_array($op, ['empty', 'not_empty'], true)) {
            return [];
        }
        if (in_array($op, ['in', 'not_in'], true)) {
            $values = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($item['values'] ?? [])), fn ($v) => $v !== ''));
            if ($values === []) {
                $incomplete();
            }

            // Ids and codes as numbers where they are numbers (an expression compares a text value as text on SQLite).
            return in_array($field['type'], ['lookup', 'bool'], true) ? array_map(fn ($v) => ctype_digit($v) ? (int) $v : $v, $values) : $values;
        }
        $bound = function (string $value, bool $end) use ($field, $where) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
            if ($field['type'] === 'date') {
                // A year stands for its first or last day.
                return preg_match('/\A\d{4}\z/', $value) === 1 ? $value.($end ? '-12-31' : '-01-01') : $value;
            }
            if (! is_numeric($value)) {
                $this->refuse(__('reports_page.edit_condition_number', $where));
            }

            return str_contains($value, '.') ? (float) $value : (int) $value;
        };
        // One value for "more than" / "less than" (in "from"); a year means after its last day / before its first day.
        $values = match ($op) {
            'between' => [$bound((string) ($item['from'] ?? ''), false), $bound((string) ($item['to'] ?? ''), true)],
            'gt' => [$bound((string) ($item['from'] ?? ''), true)],
            'lt' => [$bound((string) ($item['from'] ?? ''), false)],
        };
        if (array_filter($values, fn ($v) => $v !== null) === []) {
            $incomplete();
        }

        return $values;
    }

    /**
     * The filters and tree to store: as they were when the form left them untouched (an old definition keeps its shape), else the
     * filters that stood beside a tree and the new tree.
     *
     * @return array{0: list<array>, 1: ?array}
     */
    private function conditions(WebAccount $account, Dataset $dataset, array $holder): array
    {
        $filters = array_values((array) ($holder['filters'] ?? []));
        $original = $holder['whereOriginal'] ?? null;
        if (($holder['where'] ?? null) == ($holder['whereStart'] ?? null) && ! ($holder['reset'] ?? false)) {
            $tree = $original;
            $this->tree($account, $dataset, self::treeDraft($tree)); // still only what the account may use

            return [$filters, $tree];
        }
        // The flat filters were moved into the form when there was no tree; with a tree they stay beside it.
        $kept = $original !== null ? $filters : array_values(array_filter($filters, self::pickedRows(...)));

        return [$kept, $this->tree($account, $dataset, (array) ($holder['where'] ?? []))];
    }

    // ---------------------------------------------------------------- item <-> draft

    private static function dimensionDraft(mixed $d): array
    {
        $d = is_array($d) ? $d : ['field' => (string) ($d ?? '')];

        return [
            'field' => (string) ($d['field'] ?? ''),
            'grain' => (string) ($d['grain'] ?? ''),
            'groups' => array_values(array_map(fn ($g) => ['label' => (string) $g['label'], 'values' => array_map('strval', (array) $g['values'])], (array) ($d['groups'] ?? []))),
            'bands' => array_map(fn ($b) => ['from' => isset($b['from']) ? (string) $b['from'] : '', 'to' => isset($b['to']) ? (string) $b['to'] : '',
                'label' => (string) ($b['label'] ?? '')], (array) ($d['bands'] ?? [])),
            'empty' => (string) ($d['empty'] ?? ''),
            'basis' => (string) ($d['basis'] ?? ''),
            'emptyLabel' => (string) ($d['empty_label'] ?? ''),
            'lost' => '',
        ];
    }

    /** X17.2: rows picked in a list stay a filter of their own beside the form, which has no way to show them. */
    private static function pickedRows(array $filter): bool
    {
        return ($filter['field'] ?? null) === Dataset::ROW;
    }

    /** The conditions part of a draft (data or measure): the form, its starting point and what the item held. */
    private static function conditionsDraft(array $filters, ?array $where): array
    {
        $tree = self::treeDraft($where ?? Conditions::fromFilters(array_values(array_filter($filters, fn ($f) => ! self::pickedRows($f)))));

        return ['filters' => $filters, 'whereOriginal' => $where, 'where' => $tree, 'whereStart' => $tree, 'reset' => false];
    }

    /** @return array<string, mixed> */
    public function draft(array $item): array
    {
        $data = $item['data'];
        $rows = self::dimensionDraft($data['rows'] ?? null);
        $columns = self::dimensionDraft($data['columns'] ?? null);
        $subrows = array_map(self::dimensionDraft(...), array_values((array) ($data['subrows'] ?? [])));

        return [
            'mode' => 'data',
            'kind' => $item['type'] === 'chart' ? (string) $item['chart'] : 'table',
            'title' => (string) ($item['title'] ?? ''),
            'total' => (bool) ($item['total'] ?? true),
            'percent' => (bool) ($item['percent'] ?? false),
            'sort' => (string) ($item['sort']['by'] ?? ''),
            'sortDir' => (string) ($item['sort']['dir'] ?? 'desc'),
            'source' => (string) $data['source'],
            'rows' => $rows,
            'subrows' => $subrows,
            'columns' => $columns,
            'measures' => array_map(fn ($m) => [
                'key' => (string) ($m['key'] ?? ''), 'type' => (string) $m['type'], 'field' => (string) ($m['field'] ?? ''),
                'percent' => (string) ($m['percent'] ?? ''), 'label' => (string) ($m['label'] ?? ''), 'base' => (string) ($m['base'] ?? ''),
                ...self::conditionsDraft(array_values((array) ($m['filters'] ?? [])), $m['where'] ?? null),
            ], (array) $data['measures']),
            ...self::conditionsDraft(array_values((array) ($data['filters'] ?? [])), $data['where'] ?? null),
            'dropped' => false,
            // The dimensions as the item had them: choosing their field again brings back their groups and bands.
            'original' => ['source' => (string) $data['source'], 'rows' => $rows, 'columns' => $columns, 'subrows' => $subrows],
        ];
    }

    /** A new source: its first row field, no columns or row fields under it, a count, and none of the old conditions. */
    public function withSource(array $draft, Dataset $dataset): array
    {
        $fields = $this->dimensionFields($dataset);
        $first = isset($fields['state']) && ! $fields['state']['bands'] ? 'state'
            : (string) (array_key_first(array_filter($fields, fn ($f) => ! $f['bands'])) ?? array_key_first($fields));
        $had = ($draft['filters'] ?? []) !== [] || ($draft['whereOriginal'] ?? null) !== null || ($draft['where']['groups'] ?? []) !== [];
        foreach ($draft['measures'] ?? [] as $m) {
            $had = $had || ($m['filters'] ?? []) !== [] || ($m['whereOriginal'] ?? null) !== null || ($m['where']['groups'] ?? []) !== [];
        }
        $draft['dropped'] = ($draft['dropped'] ?? false) || $had;
        $draft['rows'] = $this->freshDimension($first, $fields[$first] ?? null);
        $draft['columns'] = $this->freshDimension('', null);
        $draft['subrows'] = [];
        $draft['sort'] = '';
        foreach (['rows', 'columns'] as $dimension) {
            $draft[$dimension]['lost'] = self::carried($draft['original'][$dimension] ?? null);
        }
        $draft['measures'] = [['key' => '', 'type' => 'count', 'field' => '', 'percent' => '', 'label' => '', 'base' => '', ...self::conditionsDraft([], null), 'reset' => true]];
        $draft = [...$draft, ...self::conditionsDraft([], null), 'reset' => true];

        return $draft;
    }

    /** A new field for a dimension (rows, a row field under them, columns): its own grain or starting bands; the old groups and bands go. */
    public function withField(array $draft, string $dimension, Dataset $dataset): array
    {
        if (preg_match(self::DIMENSION, $dimension) !== 1 || ! is_array(Arr::get($draft, $dimension))) {
            return $draft;
        }
        $key = (string) Arr::get($draft, $dimension.'.field');
        $original = Arr::get($draft['original'] ?? [], $dimension);
        if (is_array($original) && ($draft['original']['source'] ?? null) === $dataset->key() && $original['field'] === $key) {
            Arr::set($draft, $dimension, $original); // the item's own field again: its groups or bands come back

            return $draft;
        }
        $fresh = $this->freshDimension($key, $this->dimensionFields($dataset)[$key] ?? null);
        $fresh['lost'] = self::carried(is_array($original) ? $original : null);
        Arr::set($draft, $dimension, $fresh);

        return $draft;
    }

    /** A row field under the rows: the first field the rows, the columns and the other levels do not use. */
    public function newSubrow(array $draft, Dataset $dataset): array
    {
        $used = array_filter([$draft['rows']['field'] ?? '', $draft['columns']['field'] ?? '', ...array_column($draft['subrows'] ?? [], 'field')]);
        foreach ($this->dimensionFields($dataset) as $key => $field) {
            if (! in_array($key, $used, true) && ! $field['bands']) {
                return $this->freshDimension($key, $field);
            }
        }

        return $this->freshDimension('', null);
    }

    /** "groups" or "bands" when the item's own dimension carries them (they go when its field changes), else "". */
    private static function carried(?array $dimension): string
    {
        return match (true) {
            ($dimension['groups'] ?? []) !== [] => 'groups',
            ($dimension['bands'] ?? []) !== [] => 'bands',
            default => '',
        };
    }

    /**
     * A measure to add: a key no measure of the item uses, its own or the one a keyless measure gets by its place (m1, m2, ...), so the
     * existing keys (and any {{n:key}} that names them) stay as they are.
     */
    public static function newMeasure(array $measures): array
    {
        $used = [];
        foreach (array_values($measures) as $i => $m) {
            $used[($m['key'] ?? '') === '' ? 'm'.($i + 1) : $m['key']] = true;
        }
        $n = count($measures) + 1;
        while (isset($used['m'.$n])) {
            $n++;
        }

        return ['key' => 'm'.$n, 'type' => 'count', 'field' => '', 'percent' => '', 'label' => '', 'base' => '', ...self::conditionsDraft([], null)];
    }

    private function freshDimension(string $key, ?array $field): array
    {
        return [
            'field' => $key,
            'grain' => ($field['date'] ?? false) ? 'year' : '',
            'groups' => [],
            'bands' => ($field['bands'] ?? false) ? [['from' => '', 'to' => '18', 'label' => ''], ['from' => '18', 'to' => '', 'label' => '']] : [],
            'empty' => '',
            'basis' => '',
            'lost' => '',
        ];
    }

    /**
     * The item the draft describes, refused (ValidationException on `draft`) when it uses a source, field or relation the account may not
     * use or is not a valid definition.
     */
    public function item(WebAccount $account, array $draft): array
    {
        $source = (string) ($draft['source'] ?? '');
        $dataset = $this->sources($account)[$source] ?? null;
        if ($dataset === null || ! in_array($draft['kind'] ?? null, self::KINDS, true)) {
            $this->refuse(__('reports_page.edit_not_allowed'));
        }
        if ($this->readsHidden($dataset, $draft)) {
            $this->refuse(__('reports_page.edit_money'));
        }
        $fields = $this->dimensionFields($dataset);
        $rows = $this->dimension($draft['rows'] ?? [], $fields, true, $dataset);
        $columns = $this->dimension($draft['columns'] ?? [], $fields, false, $dataset);
        if ($columns !== null && $columns['field'] === $rows['field']) {
            $this->refuse(__('reports_page.edit_same_field'));
        }
        $subrows = [];
        foreach (array_values((array) ($draft['subrows'] ?? [])) as $sub) {
            $level = $this->dimension($sub, $fields, false, $dataset);
            if ($level !== null) {
                $subrows[] = $level;
            }
        }
        if ($subrows !== [] && $draft['kind'] !== 'table') {
            $this->refuse(__('reports_page.edit_chart_one_row'));
        }
        if (count($subrows) > ReportSpec::MAX_SUBROWS) {
            $this->refuse(__('reports_page.edit_levels', ['max' => ReportSpec::MAX_SUBROWS + 1]));
        }
        $levelFields = [$rows['field'], ...array_column($subrows, 'field'), ...($columns === null ? [] : [$columns['field']])];
        if (count(array_unique($levelFields)) !== count($levelFields)) {
            $this->refuse(__('reports_page.edit_same_field_levels'));
        }
        $types = $this->tableTypes($dataset);
        $measures = [];
        foreach (array_values((array) ($draft['measures'] ?? [])) as $m) {
            $type = (string) ($m['type'] ?? '');
            $field = (string) ($m['field'] ?? '');
            $fields = $this->fieldsFor($dataset, $type);
            if (! in_array($type, $types, true) || ($fields !== null ? ! isset($fields[$field]) : $field !== '')) {
                $this->refuse(__('reports_page.edit_not_allowed'));
            }
            $percent = (string) ($m['percent'] ?? '');
            [$filters, $where] = $this->conditions($account, $dataset, (array) $m);
            $measures[] = array_filter([
                'key' => trim((string) ($m['key'] ?? '')),
                'type' => $type,
                'field' => $field,
                'percent' => self::percentable($type) && in_array($percent, ReportSpec::PERCENTS, true) ? $percent : '',
                'label' => trim((string) ($m['label'] ?? '')),
                'filters' => $filters,
                'where' => $where,
                // X6.3: the share of the documented rows only (the "not set" row left out of the base).
                'base' => ($m['base'] ?? '') === 'set' && self::percentable($type) && in_array($percent, ['total', 'column'], true) ? 'set' : '',
            ], fn ($v) => $v !== '' && $v !== [] && $v !== null);
        }
        if ($measures === [] || count($measures) > ReportSpec::MAX_MEASURES) {
            $this->refuse(__('reports_page.edit_measures', ['max' => ReportSpec::MAX_MEASURES]));
        }
        [$filters, $where] = $this->conditions($account, $dataset, $draft);
        $data = array_filter([
            'source' => $source,
            'rows' => $rows,
            'subrows' => $subrows,
            'columns' => $columns,
            'measures' => $measures,
            'filters' => $filters,
            'where' => $where,
        ], fn ($v) => $v !== null && $v !== []);
        $title = trim((string) ($draft['title'] ?? ''));
        // X6.3: the order of the rows: by their labels or a measure of the item, one row field only.
        $sort = null;
        $by = (string) ($draft['sort'] ?? '');
        if ($by !== '') {
            if ($subrows !== [] || ($by !== ReportDefinition::SORT_LABEL && ! in_array($by, $this->measureKeys($measures), true))) {
                $this->refuse(__('reports_page.edit_sort_invalid'));
            }
            $sort = ['by' => $by, 'dir' => in_array($draft['sortDir'] ?? '', ReportDefinition::SORT_DIRS, true) ? $draft['sortDir'] : 'desc'];
        }
        $item = $draft['kind'] === 'table'
            ? array_filter(['type' => 'table', 'title' => $title, 'data' => $data, 'total' => ($draft['total'] ?? true) ? null : false, 'sort' => $sort], fn ($v) => $v !== null && $v !== '')
            : array_filter(['type' => 'chart', 'chart' => $draft['kind'], 'title' => $title, 'data' => $data, 'percent' => ($draft['percent'] ?? false) ? true : null, 'sort' => $sort],
                fn ($v) => $v !== null && $v !== '');

        $this->check($dataset, $data, $item);

        return $item;
    }

    /** Whether a draft names a paid, left or overdue field this account may not see (MoneyAccess): the item stays as its author made it. */
    private function readsHidden(Dataset $dataset, array $draft): bool
    {
        $measures = array_values((array) ($draft['measures'] ?? []));
        $reads = [$draft['rows']['field'] ?? '', $draft['columns']['field'] ?? '', ...array_column((array) ($draft['subrows'] ?? []), 'field'), ...array_column($measures, 'field')];
        foreach ([$draft, ...$measures] as $holder) {
            array_push($reads, ...array_column((array) ($holder['filters'] ?? []), 'field'));
            foreach ((array) ($holder['where']['groups'] ?? []) as $group) {
                array_push($reads, ...array_column((array) ($group['items'] ?? []), 'subject'));
            }
        }

        return array_intersect($reads, $dataset->hiddenKeys()) !== [];
    }

    /** @return list<string> the keys the measures of a data definition read as (a keyless measure is "m<place>") */
    public function measureKeys(array $measures): array
    {
        return array_map(fn ($m, $i) => ($m['key'] ?? '') === '' ? 'm'.($i + 1) : (string) $m['key'], array_values($measures), array_keys(array_values($measures)));
    }

    /** The engine's own check first, so a refusal names its reason (ReportDefinition only says which part); then the definition's. */
    private function check(Dataset $dataset, array $data, array $item): void
    {
        try {
            $errors = ReportDefinition::spec($dataset, $data)->errors($dataset);
        } catch (InvalidQuerySpec $e) {
            $errors = $e->errors();
        }
        if ($errors !== []) {
            $this->refuse(__('reports_page.edit_invalid').' '.$this->reason((string) $errors[0], $data['measures'], $data));
        }
        try {
            $this->definition->validate([['type' => 'page', 'title' => 'x', 'items' => [$item]]]);
        } catch (ValidationException $e) {
            $this->refuse(__('reports_page.edit_invalid').' '.collect($e->errors())->flatten()->first());
        }
    }

    /** @param  array<string, array{label: string, date: bool, bands: bool, options: bool}>  $fields */
    private function dimension(mixed $d, array $fields, bool $required, Dataset $dataset): ?array
    {
        $key = is_array($d) ? (string) ($d['field'] ?? '') : '';
        if ($key === '') {
            $required && $this->refuse(__('reports_page.edit_rows_needed'));

            return null;
        }
        $field = $fields[$key] ?? null;
        if ($field === null) {
            $this->refuse(__('reports_page.edit_not_allowed'));
        }
        $out = ['field' => $key];
        if ($field['date']) {
            $out['grain'] = in_array($d['grain'] ?? '', Dataset::GRAINS, true) ? $d['grain'] : 'year';
        }
        if ($field['options'] && ! empty($d['groups'])) {
            // X5.8: the values of each group as the form chose them (ids as numbers); a group without values is named in the refusal.
            $options = $this->fieldOptions($dataset, $key);
            $ids = in_array($dataset->field($key)?->type, ['lookup', 'bool'], true);
            $groups = [];
            foreach (array_values((array) $d['groups']) as $g => $group) {
                $values = [];
                foreach ((array) ($group['values'] ?? []) as $value) {
                    $value = trim((string) $value);
                    if (! array_key_exists($value, $options)) {
                        $this->refuse(__('reports_page.edit_not_allowed'));
                    }
                    $values[] = $ids && ctype_digit($value) ? (int) $value : $value;
                }
                if ($values === []) {
                    $this->refuse(__('reports_page.edit_invalid').' '.__('reports_page.reason_group_empty', ['n' => $g + 1]));
                }
                $groups[] = ['label' => trim((string) ($group['label'] ?? '')), 'values' => array_values(array_unique($values, SORT_REGULAR))];
            }
            $out['groups'] = $groups;
        }
        $bands = [];
        foreach ((array) ($d['bands'] ?? []) as $b) {
            [$from, $to] = [$this->number($b['from'] ?? ''), $this->number($b['to'] ?? '')];
            if ($from === null && $to === null) {
                continue;
            }
            $bands[] = array_filter(['from' => $from, 'to' => $to, 'label' => trim((string) ($b['label'] ?? ''))], fn ($v) => $v !== null && $v !== '');
        }
        if ($field['bands'] && $bands === []) {
            $this->refuse(__('reports_page.edit_bands_needed'));
        }
        if ($bands !== [] && $field['bands']) {
            $out['bands'] = $bands;
        }
        if (trim((string) ($d['emptyLabel'] ?? '')) !== '') {
            $out['empty_label'] = trim((string) $d['emptyLabel']);
        }
        if (($d['basis'] ?? '') === 'report' && $field['basis']) {
            $out['basis'] = 'report';
        }
        if (in_array($d['empty'] ?? '', ReportSpec::EMPTY, true)) {
            $out['empty'] = $d['empty'];
        }

        return $out;
    }

    /** An engine error in words the person can act on; an unknown one is shown as it is. */
    private function reason(string $error, array $measures, array $data = []): string
    {
        $measure = fn (string $i) => (string) ($measures[(int) $i]['label'] ?? __('reports_page.edit_measure_n', ['n' => (int) $i + 1]));
        $groupValue = function (string $dimension, string $value) use ($data): string {
            $field = DatasetRegistry::find((string) ($data['source'] ?? ''))?->field((string) (Arr::get($data, $dimension.'.field') ?? ''));

            return $field?->options()[$value] ?? $value;
        };

        return match (true) {
            preg_match('/^measures\.(\d+): key \[(.+)\] is used twice/', $error, $m) === 1 => __('reports_page.reason_key_twice', ['measure' => $measure($m[1]), 'key' => $m[2]]),
            preg_match('/^measures\.(\d+): key:/', $error, $m) === 1 => __('reports_page.reason_key', ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): a percent does not apply/', $error, $m) === 1 => __('reports_page.reason_percent', ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): this data has no (beneficiary|family)/', $error, $m) === 1 => __('reports_page.reason_no_'.($m[2] === 'family' ? 'family' : 'person'), ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): .*needs a number or money field/', $error, $m) === 1 => __('reports_page.reason_field', ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): label:/', $error, $m) === 1 => __('reports_page.reason_label', ['measure' => $measure($m[1])]),
            preg_match('/^(rows|columns|subrows\.\d)\.bands\.(\d+): from must be below to/', $error, $m) === 1 => __('reports_page.reason_band_order', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns|subrows\.\d)\.bands\.(\d+)\.label:/', $error, $m) === 1 => __('reports_page.reason_band_label', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns|subrows\.\d)\.groups\.(\d+)\.label: used twice/', $error, $m) === 1 => __('reports_page.reason_group_twice', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns|subrows\.\d)\.groups\.(\d+)\.label:/', $error, $m) === 1 => __('reports_page.reason_group_label', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns|subrows\.\d)\.groups\.(\d+): value \[(.*)\] is already in another group/', $error, $m) === 1 => __('reports_page.reason_group_value_twice', ['n' => (int) $m[2] + 1, 'value' => $groupValue($m[1], $m[3])]),
            preg_match('/^(rows|columns|subrows\.\d)\.groups: too many values/', $error) === 1 => __('reports_page.reason_group_values'),
            preg_match('/(^|: )where\.groups\.(\d+)\.items\.(\d+): /', $error, $m) === 1 => __('reports_page.reason_condition', ['group' => (int) $m[2] + 1, 'n' => (int) $m[3] + 1]),
            default => $error,
        };
    }

    private function number(mixed $value): int|float|null
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            $this->refuse(__('reports_page.edit_band_number'));
        }

        return str_contains($value, '.') ? (float) $value : (int) $value;
    }

    // ---------------------------------------------------------------- number cards and live numbers (X5.8)

    /** The measure a reference reads: its own key, else the first measure's (a keyless measure is "m<place>"). */
    private static function refMeasure(array $ref): array
    {
        $measures = array_values((array) ($ref['data']['measures'] ?? []));
        $wanted = $ref['measure'] ?? null;
        foreach ($measures as $i => $m) {
            $key = ($m['key'] ?? '') === '' ? 'm'.($i + 1) : $m['key'];
            if ($wanted === null || $wanted === $key) {
                return [...$m, 'key' => $key];
            }
        }

        return ['key' => 'm1', 'type' => 'count'];
    }

    /** One card or live number as the form edits it. */
    private static function entryDraft(array $ref, string $key = '', string $label = ''): array
    {
        $m = self::refMeasure($ref);

        return [
            'key' => $key, 'label' => $label, 'source' => (string) ($ref['data']['source'] ?? ''),
            'type' => (string) ($m['type'] ?? 'count'), 'field' => (string) ($m['field'] ?? ''),
            ...self::conditionsDraft(array_values((array) ($ref['data']['filters'] ?? [])), $ref['data']['where'] ?? null),
            'kept' => count((array) ($m['filters'] ?? [])) + count(Conditions::filters($m['where'] ?? null)) + count(Conditions::relations($m['where'] ?? null)),
            'ref' => $ref,
        ];
    }

    /** The cards of a cards item (one per definition) or the live numbers of a text or note, as a form. */
    public function numbersDraft(array $item): array
    {
        $entries = $item['type'] === 'cards'
            ? array_map(fn ($card) => self::entryDraft($card, '', (string) $card['label']), (array) $item['cards'])
            : array_map(fn ($number) => self::entryDraft($number, (string) $number['key']), (array) ($item['numbers'] ?? []));

        return ['mode' => 'numbers', 'item' => (string) $item['type'], 'entries' => array_values($entries)];
    }

    /** A new card or live number: a count of the first source; a live number gets a key no other number of the item uses. */
    public function newEntry(WebAccount $account, array $draft): array
    {
        $sources = $this->sources($account);
        $source = isset($sources['projects']) ? 'projects' : (string) array_key_first($sources);
        $key = '';
        if (($draft['item'] ?? '') !== 'cards') {
            $used = array_flip(array_column((array) ($draft['entries'] ?? []), 'key'));
            $n = count($draft['entries'] ?? []) + 1;
            while (isset($used['n'.$n])) {
                $n++;
            }
            $key = 'n'.$n;
        }
        $ref = ['data' => ['source' => $source, 'measures' => [['key' => 'n', 'type' => 'count']]]];

        return [...self::entryDraft($ref, $key, ($draft['item'] ?? '') === 'cards' ? __('reports_page.new_card') : ''), 'reset' => true];
    }

    /** A new source for a card or live number: a count of it, without the old rows and conditions. */
    public function withEntrySource(array $entry): array
    {
        $ref = ['data' => ['source' => (string) $entry['source'], 'measures' => [['key' => 'n', 'type' => 'count']]]];

        return [...self::entryDraft($ref, (string) $entry['key'], (string) $entry['label']), 'reset' => true];
    }

    /** "{{n:key}}" of a live number is still in the text or note: the number cannot be removed. */
    public static function numberInUse(array $item, string $key): bool
    {
        $lines = $item['type'] === 'note' ? [(string) ($item['text'] ?? '')] : [...(array) ($item['paragraphs'] ?? []), ...(array) ($item['bullets'] ?? [])];

        return str_contains(implode("\n", $lines), '{{n:'.$key.'}}');
    }

    /**
     * The item with the cards or live numbers of the form, checked like a table (sources, measures and conditions the account may use,
     * then ReportDefinition). A live number keeps its key; the text of a text or note is not touched.
     */
    public function numbersItem(WebAccount $account, array $draft, array $item): array
    {
        $sources = $this->sources($account);
        $refs = [];
        $keys = [];
        foreach (array_values((array) ($draft['entries'] ?? [])) as $n => $entry) {
            $dataset = $sources[(string) ($entry['source'] ?? '')] ?? null;
            if ($dataset === null) {
                $this->refuse(__('reports_page.edit_not_allowed'));
            }
            $type = (string) ($entry['type'] ?? '');
            $field = (string) ($entry['field'] ?? '');
            if (! in_array($type, $this->measureTypes($dataset), true)
                || (in_array($type, ReportSpec::FIELD_MEASURES, true) ? ! isset($this->measureFields($dataset)[$field]) : $field !== '')) {
                $this->refuse(__('reports_page.edit_not_allowed'));
            }
            $ref = (array) ($entry['ref'] ?? []);
            $same = ($ref['data']['source'] ?? null) === $dataset->key();
            $m = $same ? self::refMeasure($ref) : ['key' => 'n'];
            $m = array_filter([...$m, 'type' => $type, 'field' => $field === '' ? null : $field,
                'percent' => self::percentable($type) ? ($m['percent'] ?? null) : null], fn ($v) => $v !== null && $v !== '' && $v !== []);
            [$filters, $where] = $this->conditions($account, $dataset, (array) $entry);
            $data = array_filter([
                'source' => $dataset->key(),
                'rows' => $same ? ($ref['data']['rows'] ?? null) : null,
                'columns' => $same ? ($ref['data']['columns'] ?? null) : null,
                'measures' => [$m],
                'filters' => $filters,
                'where' => $where,
            ], fn ($v) => $v !== null && $v !== []);
            $out = ['data' => $data];
            if ($same) {
                foreach (['row', 'column', 'show'] as $part) {
                    if (isset($ref[$part])) {
                        $out[$part] = $ref[$part];
                    }
                }
            }
            try {
                $errors = ReportDefinition::spec($dataset, $data)->errors($dataset);
            } catch (InvalidQuerySpec $e) {
                $errors = $e->errors();
            }
            if ($errors !== []) {
                $this->refuse(__('reports_page.edit_invalid').' '.__('reports_page.number_n', ['n' => $n + 1]).': '.$this->reason((string) $errors[0], $data['measures'], $data));
            }
            if (($draft['item'] ?? '') === 'cards') {
                $refs[] = ['label' => trim((string) ($entry['label'] ?? '')), ...$out];
            } else {
                $key = (string) ($entry['key'] ?? '');
                if (isset($keys[$key])) {
                    $this->refuse(__('reports_page.number_key_twice', ['key' => $key]));
                }
                $keys[$key] = true;
                $refs[] = ['key' => $key, ...$out];
            }
        }
        if ($item['type'] === 'cards') {
            if ($refs === [] || count($refs) > ReportDefinition::MAX_CARDS) {
                $this->refuse(__('reports_page.cards_count', ['max' => ReportDefinition::MAX_CARDS]));
            }
            $item['cards'] = $refs;
        } else {
            if (count($refs) > ReportDefinition::MAX_NUMBERS) {
                $this->refuse(__('reports_page.numbers_count', ['max' => ReportDefinition::MAX_NUMBERS]));
            }
            if ($refs === []) {
                unset($item['numbers']);
            } else {
                $item['numbers'] = $refs;
            }
        }
        try {
            $this->definition->validate([['type' => 'page', 'title' => 'x', 'items' => [$item]]]);
        } catch (ValidationException $e) {
            $this->refuse(__('reports_page.edit_invalid').' '.collect($e->errors())->flatten()->first());
        }

        return $item;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['draft' => $message]);
    }
}
