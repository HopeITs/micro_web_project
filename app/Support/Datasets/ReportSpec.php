<?php

namespace App\Support\Datasets;

use JsonException;

/**
 * One pivot report over a Dataset (smart-search plan 2026-11, phase 3), as plain data so it can be stored in a saved
 * view or come from a URL:
 *   {"rows": {"field": "state"}, "columns": {"field": "request_date", "grain": "year"},
 *    "measure": {"type": "sum", "field": "amount"}, "filters": [{"field": "city", "op": "in", "values": [1]}]}
 * validate() is as strict as QuerySpec::validate(): an unknown field or measure, a field that cannot be grouped or
 * measured, a grain on a non-date, or an invalid filter is refused, so a spec from a URL or a stored view can never
 * reach SQL unchecked. The grouping SQL comes only from the dataset's own field registry.
 *
 * X6.3 R1 (statistical reports) adds, all optional, so every stored spec reads as before:
 *   - a dimension may carry "groups" (named sets of option values: [{"label": "New", "values": [1, 4]}]) or, for a bandable number
 *     field, "bands" ([{"from": 0, "to": 18, "label": "Children"}], from inclusive, to exclusive, either open), and "empty": "exclude"
 *     to leave out the rows where the field is not recorded (by default "not set" is a visible group). Values in no group keep their
 *     own group; numbers in no band fall in one "outside the bands" group.
 *   - "measures": several measures side by side, each {"key", "type", "field"?, "filters"?, "percent"?, "label"?}: types are the
 *     MEASURES plus "persons" / "families" (distinct beneficiaries / households, Dataset::personKey() / familyKey()); "filters" are
 *     conditions of that measure only (QuerySpec filters, the same rules as the report's filters); "percent" is "row", "column" or
 *     "total" (the share of the row's, column's or grand total of the same measure).
 * A spec using any of these is "extended" (isExtended()) and is computed by ReportQuery::table(), never by the single-measure run().
 * Group, band and measure labels are the only free text; they are short and refuse long runs of digits (no national or mobile number
 * can be stored in a report definition).
 *
 * X5.7 adds, also optional:
 *   - "subrows": up to MAX_SUBROWS more row fields under "rows" (nested rows, with a subtotal per outer value), each a dimension like rows;
 *   - "where": a condition tree with AND / OR and "has / has not" (App\Support\Datasets\Conditions), on the data and on one measure.
 * A relation in a "where" needs its own capabilities in a city (relationCapabilities()): the report then covers only those cities.
 */
final class ReportSpec
{
    public const MEASURES = ['count', 'distinct', 'sum', 'avg', 'min', 'max', 'share'];

    /** Measures that read a number or money field. */
    public const FIELD_MEASURES = ['sum', 'avg', 'min', 'max'];

    /** X6.3 R1: distinct beneficiaries and households (only in "measures"). */
    public const KEY_MEASURES = ['persons', 'families'];

    /** W1 (analyze): the middle value of a number or money field (only in "measures"; computed by ReportQuery::table()). */
    public const STAT_MEASURES = ['median'];

    /** W1: how many rows have the field recorded / not recorded (any field that is not sensitive or a contact number; only in "measures"). */
    public const VALUE_COUNTS = ['filled', 'empty'];

    public const PERCENTS = ['row', 'column', 'total'];

    public const EMPTY = ['show', 'exclude'];

    public const MAX_MEASURES = 8;

    public const MAX_MEASURE_FILTERS = 10;

    public const MAX_GROUPS = 30;

    public const MAX_BANDS = 20;

    public const MAX_LABEL = 80;

    /** X5.7: row fields under the first one (three levels in all). */
    public const MAX_SUBROWS = 2;

    /** A spec in JSON is never longer than this. */
    public const MAX_JSON = 65536;

    private const DIMENSION_KEYS = ['field', 'grain', 'groups', 'bands', 'empty', 'basis', 'empty_label'];

    /** X6.3: the date an age is counted at ("request": the field as it is; "report": today, Dataset::reportDateSql()). */
    public const BASES = ['request', 'report'];

    private const MEASURE_KEYS = ['key', 'type', 'field', 'filters', 'percent', 'label', 'where', 'base'];

    /** X6.3: the base of a measure's share: "set" leaves out the rows whose first row field is not recorded ("share of documented"). */
    public const BASES_OF_SHARE = ['set'];

    public readonly QuerySpec $filters;

    /**
     * @param  array{groups?: list<array{label: string, values: list<string|int>}>, bands?: list<array{from: int|float|null, to: int|float|null, label?: string}>, empty?: string}  $rowOptions
     * @param  array{groups?: list<array{label: string, values: list<string|int>}>, bands?: list<array{from: int|float|null, to: int|float|null, label?: string}>, empty?: string}  $columnOptions
     * @param  list<array{key: string, type: string, field: ?string, filters: list<array>, percent: ?string, label: ?string}>  $measures  empty: the single legacy measure
     */
    public function __construct(
        public readonly string $rows,
        public readonly ?string $rowGrain = null,
        public readonly ?string $columns = null,
        public readonly ?string $columnGrain = null,
        public readonly string $measure = 'count',
        public readonly ?string $measureField = null,
        ?QuerySpec $filters = null,
        public readonly array $rowOptions = [],
        public readonly array $columnOptions = [],
        public readonly array $measures = [],
        public readonly array $subrows = [],
        public readonly ?array $where = null,
    ) {
        $this->filters = $filters ?? new QuerySpec;
    }

    /** @throws InvalidQuerySpec when the shape is wrong (the meaning is checked by validate()) */
    public static function fromArray(array $data): self
    {
        $dimension = function (string $name, mixed $value): array {
            if ($value === null || $value === '') {
                return [null, null, []];
            }
            if (is_string($value)) {
                return [$value, null, []];
            }
            if (! is_array($value) || ! is_string($value['field'] ?? null) || ! (is_string($value['grain'] ?? null) || ($value['grain'] ?? null) === null)) {
                throw new InvalidQuerySpec(["{$name}: a field key (and optional grain) is needed"]);
            }
            if (($unknown = array_diff(array_map('strval', array_keys($value)), self::DIMENSION_KEYS)) !== []) {
                throw new InvalidQuerySpec(["{$name}: unknown key [".implode(', ', $unknown).']']);
            }
            $options = [];
            foreach (['groups', 'bands'] as $list) {
                if (array_key_exists($list, $value) && $value[$list] !== null) {
                    if (! is_array($value[$list]) || ! array_is_list($value[$list])) {
                        throw new InvalidQuerySpec(["{$name}.{$list}: a list is needed"]);
                    }
                    if ($value[$list] !== []) {
                        $options[$list] = $value[$list];
                    }
                }
            }
            if (($value['empty'] ?? null) !== null) {
                $options['empty'] = $value['empty'];
            }
            if (($value['basis'] ?? null) !== null) {
                $options['basis'] = $value['basis'];
            }
            if (($value['empty_label'] ?? null) !== null) {
                $options['empty_label'] = $value['empty_label'];
            }

            return [$value['field'], ($value['grain'] ?? '') === '' ? null : $value['grain'], $options];
        };
        [$rows, $rowGrain, $rowOptions] = $dimension('rows', $data['rows'] ?? null);
        [$columns, $columnGrain, $columnOptions] = $dimension('columns', $data['columns'] ?? null);
        $subrows = [];
        if (($data['subrows'] ?? null) !== null) {
            if (! is_array($data['subrows']) || ! array_is_list($data['subrows']) || count($data['subrows']) > self::MAX_SUBROWS) {
                throw new InvalidQuerySpec(['subrows: a list of at most '.self::MAX_SUBROWS.' row fields is needed']);
            }
            foreach ($data['subrows'] as $i => $item) {
                [$key, $grain, $options] = $dimension("subrows.{$i}", $item);
                if ($key === null) {
                    throw new InvalidQuerySpec(["subrows.{$i}: a field key (and optional grain) is needed"]);
                }
                $subrows[] = ['field' => $key, 'grain' => $grain, 'options' => $options];
            }
        }
        $where = $data['where'] ?? null;
        if ($where !== null && ! is_array($where)) {
            throw new InvalidQuerySpec(['where: a condition tree is needed']);
        }
        $measure = $data['measure'] ?? 'count';
        if (is_string($measure)) {
            $measure = ['type' => $measure];
        }
        if (! is_array($measure) || ! is_string($measure['type'] ?? null) || ! (is_string($measure['field'] ?? null) || ($measure['field'] ?? null) === null)) {
            throw new InvalidQuerySpec(['measure: a type (and a field for sum, avg, min, max) is needed']);
        }
        $filters = $data['filters'] ?? [];
        if (! is_array($filters)) {
            throw new InvalidQuerySpec(['filters: a list of filters is needed']);
        }

        $measures = [];
        if (($data['measures'] ?? null) !== null) {
            if (! is_array($data['measures']) || ! array_is_list($data['measures'])) {
                throw new InvalidQuerySpec(['measures: a list of measures is needed']);
            }
            if (count($data['measures']) > self::MAX_MEASURES) {
                throw new InvalidQuerySpec(['measures: at most '.self::MAX_MEASURES.' measures']);
            }
            foreach ($data['measures'] as $i => $item) {
                if (! is_array($item) || ! is_string($item['type'] ?? null)) {
                    throw new InvalidQuerySpec(["measures.{$i}: an object with a type is needed"]);
                }
                if (($unknown = array_diff(array_map('strval', array_keys($item)), self::MEASURE_KEYS)) !== []) {
                    throw new InvalidQuerySpec(["measures.{$i}: unknown key [".implode(', ', $unknown).']']);
                }
                $conditions = $item['filters'] ?? [];
                if (! is_array($conditions) || ! array_is_list($conditions)) {
                    throw new InvalidQuerySpec(["measures.{$i}.filters: a list of filters is needed"]);
                }
                if (count($conditions) > self::MAX_MEASURE_FILTERS) {
                    throw new InvalidQuerySpec(["measures.{$i}.filters: at most ".self::MAX_MEASURE_FILTERS.' conditions']);
                }
                if (($item['where'] ?? null) !== null && ! is_array($item['where'])) {
                    throw new InvalidQuerySpec(["measures.{$i}.where: a condition tree is needed"]);
                }
                foreach (['key', 'field', 'percent', 'label'] as $text) {
                    if (($item[$text] ?? null) !== null && ! is_string($item[$text])) {
                        throw new InvalidQuerySpec(["measures.{$i}.{$text}: text is needed"]);
                    }
                }
                $measures[] = [
                    'key' => ($item['key'] ?? '') === '' ? 'm'.($i + 1) : $item['key'],
                    'type' => $item['type'],
                    'field' => ($item['field'] ?? '') === '' ? null : $item['field'],
                    'filters' => QuerySpec::fromArray(['filters' => $conditions])->filters,
                    'percent' => ($item['percent'] ?? '') === '' ? null : $item['percent'],
                    'label' => ($item['label'] ?? '') === '' ? null : $item['label'],
                    'where' => $item['where'] ?? null,
                    'base' => ($item['base'] ?? '') === '' ? null : $item['base'],
                ];
            }
            if ($measures !== []) {
                // The legacy pair reads as the first measure (old screens, the audit trail).
                $measure = ['type' => $measures[0]['type'], 'field' => $measures[0]['field']];
            }
        }

        return new self($rows ?? '', $rowGrain, $columns, $columnGrain, $measure['type'], ($measure['field'] ?? '') === '' ? null : $measure['field'],
            QuerySpec::fromArray(['filters' => $filters]), $rowOptions, $columnOptions, $measures, $subrows, $where);
    }

    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_JSON) {
            throw new InvalidQuerySpec(['spec: too long']);
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidQuerySpec(['spec: not valid JSON']);
        }

        return self::fromArray(is_array($data) ? $data : []);
    }

    public function toArray(): array
    {
        $out = [
            'rows' => [...array_filter(['field' => $this->rows, 'grain' => $this->rowGrain]), ...$this->rowOptions],
            'columns' => $this->columns === null ? null : [...array_filter(['field' => $this->columns, 'grain' => $this->columnGrain]), ...$this->columnOptions],
            'measure' => ['type' => $this->measure, 'field' => $this->measureField],
            'filters' => $this->filters->filters,
        ];
        if ($this->measures !== []) {
            $out['measures'] = $this->measures;
        }
        if ($this->subrows !== []) {
            $out['subrows'] = array_map(fn (array $d) => [...array_filter(['field' => $d['field'], 'grain' => $d['grain']]), ...$d['options']], $this->subrows);
        }
        if ($this->where !== null) {
            $out['where'] = $this->where;
        }

        return $out;
    }

    public function withFilters(QuerySpec $filters): self
    {
        return new self($this->rows, $this->rowGrain, $this->columns, $this->columnGrain, $this->measure, $this->measureField, $filters,
            $this->rowOptions, $this->columnOptions, $this->measures, $this->subrows, $this->where);
    }

    /** The grain a date dimension is grouped by ("year" when none was chosen); null for any other field. */
    public function grain(Dataset $dataset, string $dimension): ?string
    {
        $key = $dimension === 'rows' ? $this->rows : $this->columns;
        $grain = $dimension === 'rows' ? $this->rowGrain : $this->columnGrain;

        return $dataset->field((string) $key)?->type === 'date' ? ($grain ?? 'year') : null;
    }

    /**
     * X5.7: the row levels from the outer one: field, grain (a date: "year" when none) and options of "rows", then of each "subrows".
     *
     * @return list<array{field: string, grain: ?string, options: array}>
     */
    public function rowLevels(Dataset $dataset): array
    {
        $levels = [['field' => $this->rows, 'grain' => $this->grain($dataset, 'rows'), 'options' => $this->rowOptions]];
        foreach ($this->subrows as $d) {
            $levels[] = ['field' => $d['field'], 'grain' => $dataset->field($d['field'])?->type === 'date' ? ($d['grain'] ?? 'year') : null, 'options' => $d['options']];
        }

        return $levels;
    }

    /** @return list<string> the per-city capabilities the relations of the conditions need (on top of the dataset's own) */
    public function relationCapabilities(Dataset $dataset): array
    {
        $relations = $dataset->relations();
        $keys = Conditions::relations($this->where);
        foreach ($this->measures as $m) {
            array_push($keys, ...Conditions::relations($m['where'] ?? null));
        }
        $out = [];
        foreach (array_unique($keys) as $key) {
            array_push($out, ...($relations[$key]['capabilities'] ?? []));
        }

        return array_values(array_unique($out));
    }

    /** @return array{groups?: list<array>, bands?: list<array>, empty?: string} the groups, bands and "not set" choice of a dimension */
    public function options(string $dimension): array
    {
        return $dimension === 'rows' ? $this->rowOptions : $this->columnOptions;
    }

    /**
     * The measures to compute: the "measures" list, or the single legacy measure as one item (key "m1").
     *
     * @return list<array{key: string, type: string, field: ?string, filters: list<array>, percent: ?string, label: ?string}>
     */
    public function measureList(): array
    {
        return $this->measures !== [] ? $this->measures
            : [['key' => 'm1', 'type' => $this->measure, 'field' => $this->measureField, 'filters' => [], 'percent' => null, 'label' => null, 'where' => null, 'base' => null]];
    }

    /** True when the spec uses anything only ReportQuery::table() computes (groups, bands, "exclude not set", several or conditional measures). */
    public function isExtended(): bool
    {
        if ($this->rowOptions !== [] || $this->columnOptions !== [] || count($this->measures) > 1 || $this->subrows !== [] || $this->where !== null) {
            return true;
        }
        foreach ($this->measures as $m) {
            if ($m['filters'] !== [] || ($m['where'] ?? null) !== null || $m['percent'] !== null || $m['label'] !== null || ($m['base'] ?? null) !== null || in_array($m['type'], [...self::KEY_MEASURES, ...self::STAT_MEASURES, ...self::VALUE_COUNTS], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the fields the report reads (dataset-side names, never values), for the audit trail */
    public function fieldKeys(): array
    {
        $fields = [$this->rows];
        foreach ([$this->columns, $this->measureField] as $key) {
            if ($key !== null) {
                $fields[] = $key;
            }
        }
        foreach ($this->subrows as $d) {
            $fields[] = $d['field'];
        }
        foreach ([...$this->filters->filters, ...Conditions::filters($this->where)] as $filter) {
            $fields[] = $filter['field'];
        }
        foreach ($this->measures as $m) {
            if ($m['field'] !== null) {
                $fields[] = $m['field'];
            }
            foreach ([...$m['filters'], ...Conditions::filters($m['where'] ?? null)] as $filter) {
                $fields[] = $filter['field'];
            }
        }

        return array_values(array_unique($fields));
    }

    /** @return list<string> every problem found; empty when the report is valid for the dataset */
    public function errors(Dataset $dataset): array
    {
        $errors = [];
        $groupable = $dataset->groupable();
        $bandable = self::bandableFields($dataset);
        $dimensions = ['rows' => [$this->rows, $this->rowGrain, $this->rowOptions], 'columns' => [$this->columns, $this->columnGrain, $this->columnOptions]];
        foreach ($this->subrows as $i => $d) {
            $dimensions["subrows.{$i}"] = [$d['field'], $d['grain'], $d['options']];
        }
        foreach ($dimensions as $name => [$key, $grain, $options]) {
            if ($key === null || $key === '') {
                if ($name === 'rows') {
                    $errors[] = 'rows: a field is needed';
                }

                continue;
            }
            $hasBands = isset($options['bands']);
            $field = $hasBands ? ($bandable[$key] ?? null) : ($groupable[$key] ?? null);
            if ($field === null) {
                $errors[] = isset($bandable[$key]) && ! $hasBands
                    ? "{$name}: number field [{$key}] is grouped only by bands"
                    : "{$name}: field [{$key}] cannot be grouped".($hasBands ? ' by bands' : '');

                continue;
            }
            if ($grain !== null && ($field->type !== 'date' || ! in_array($grain, Dataset::GRAINS, true))) {
                $errors[] = "{$name}: grain [{$grain}] does not apply to {$field->type} field [{$key}]";
            }
            if (isset($options['basis']) && (! in_array($options['basis'], self::BASES, true)
                || ($options['basis'] === 'report' && $dataset->reportDateSql($key) === null))) {
                $errors[] = "{$name}.basis: field [{$key}] has no age at the report date";
            }
            if (isset($options['empty_label']) && ($error = self::labelError($options['empty_label'])) !== null) {
                $errors[] = "{$name}.empty_label: {$error}";
            }
            foreach (self::optionErrors($field, $options) as $error) {
                $errors[] = "{$name}.{$error}";
            }
        }
        if ($this->columns !== null && $this->columns === $this->rows) {
            $errors[] = 'columns: the same field as the rows';
        }
        if (count($this->subrows) > self::MAX_SUBROWS) {
            $errors[] = 'subrows: at most '.self::MAX_SUBROWS.' row fields under the rows';
        }
        $used = [$this->rows => true, ...($this->columns === null ? [] : [$this->columns => true])];
        foreach ($this->subrows as $i => $d) {
            if (isset($used[$d['field']])) {
                $errors[] = "subrows.{$i}: field [{$d['field']}] is already a row or the columns";
            }
            $used[$d['field']] = true;
        }
        if ($this->where !== null) {
            array_push($errors, ...Conditions::errors($dataset, $this->where, 'where'));
        }

        if ($this->measures === []) {
            if (! in_array($this->measure, self::MEASURES, true)) {
                $errors[] = "measure: unknown measure [{$this->measure}]";
            } elseif (in_array($this->measure, self::FIELD_MEASURES, true)) {
                $field = $this->measureField === null ? null : ($dataset->measurable()[$this->measureField] ?? null);
                if ($field === null) {
                    $errors[] = 'measure: '.$this->measure.' needs a number or money field of this dataset'.($this->measureField !== null ? " (not [{$this->measureField}])" : '');
                }
            } elseif ($this->measureField !== null) {
                $errors[] = "measure: {$this->measure} takes no field";
            }
        } else {
            $keys = [];
            foreach ($this->measures as $i => $m) {
                foreach (self::measureErrors($dataset, $m) as $error) {
                    $errors[] = "measures.{$i}: {$error}";
                }
                if (isset($keys[$m['key']])) {
                    $errors[] = "measures.{$i}: key [{$m['key']}] is used twice";
                }
                $keys[$m['key']] = true;
            }
        }

        foreach ($this->filters->errors($dataset) as $error) {
            $errors[] = $error;
        }

        return $errors;
    }

    /**
     * The fields a dimension may group by bands: the dataset's bandable numbers and, W1, its money fields (only where the dataset has a
     * currency: ReportQuery::table() then splits the table by currency, so a band never adds amounts of two currencies).
     *
     * @return array<string, Field>
     */
    public static function bandableFields(Dataset $dataset): array
    {
        $money = $dataset->currencyField() === null ? [] : array_filter($dataset->measurable(), fn (Field $f) => $f->type === 'money');

        return $dataset->bandable() + $money;
    }

    /** @return list<string> */
    private static function measureErrors(Dataset $dataset, array $m): array
    {
        $errors = [];
        if (! is_string($m['key']) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $m['key']) !== 1) {
            $errors[] = 'key: lower-case letters, digits and "_" only, starting with a letter (at most 32)';
        }
        $type = $m['type'];
        if (! in_array($type, [...self::MEASURES, ...self::KEY_MEASURES, ...self::STAT_MEASURES, ...self::VALUE_COUNTS], true)) {
            return [...$errors, "unknown measure [{$type}]"];
        }
        if (in_array($type, self::VALUE_COUNTS, true)) {
            $field = $m['field'] === null ? null : $dataset->field($m['field']);
            if ($field === null || $field->sensitive || $field->contact) {
                $errors[] = "{$type} needs a field of this dataset that is not sensitive".($m['field'] !== null ? " (not [{$m['field']}])" : '');
            }
        } elseif (in_array($type, [...self::FIELD_MEASURES, ...self::STAT_MEASURES], true)) {
            if ($m['field'] === null || ! isset($dataset->measurable()[$m['field']])) {
                $errors[] = "{$type} needs a number or money field of this dataset".($m['field'] !== null ? " (not [{$m['field']}])" : '');
            }
        } elseif ($m['field'] !== null) {
            $errors[] = "{$type} takes no field";
        }
        if ($type === 'persons' && $dataset->personKey() === null) {
            $errors[] = 'this data has no beneficiary to count';
        }
        if ($type === 'families' && $dataset->familyKey() === null) {
            $errors[] = 'this data has no family to count';
        }
        if (($m['base'] ?? null) !== null && (! in_array($m['base'], self::BASES_OF_SHARE, true) || ($m['percent'] === null && $type !== 'share'))) {
            $errors[] = 'base: "set" and only with a share';
        }
        if ($m['percent'] !== null) {
            if (! in_array($m['percent'], self::PERCENTS, true)) {
                $errors[] = "unknown percent [{$m['percent']}]";
            } elseif (! in_array($type, ['count', 'distinct', 'sum', ...self::KEY_MEASURES, ...self::VALUE_COUNTS], true)) {
                $errors[] = "a percent does not apply to {$type}";
            }
        }
        if ($m['label'] !== null && ($error = self::labelError($m['label'])) !== null) {
            $errors[] = "label: {$error}";
        }
        foreach ($m['filters'] as $j => $filter) {
            foreach (QuerySpec::filterErrors($dataset, $filter) as $error) {
                $errors[] = "filters.{$j}: {$error}";
            }
        }
        if (($m['where'] ?? null) !== null) {
            array_push($errors, ...Conditions::errors($dataset, $m['where'], 'where'));
        }

        return $errors;
    }

    /** @return list<string> problems of a dimension's groups, bands and "not set" choice */
    private static function optionErrors(Field $field, array $options): array
    {
        $errors = [];
        if (isset($options['empty']) && ! in_array($options['empty'], self::EMPTY, true)) {
            $errors[] = 'empty: "show" or "exclude"';
        }
        if (isset($options['groups'], $options['bands'])) {
            return [...$errors, 'groups: groups and bands cannot be combined'];
        }
        if (isset($options['groups'])) {
            $groups = $options['groups'];
            if (! $field->hasOptions()) {
                return [...$errors, "groups: field [{$field->key}] has no list of values to group"];
            }
            if (count($groups) > self::MAX_GROUPS) {
                return [...$errors, 'groups: at most '.self::MAX_GROUPS.' groups'];
            }
            $allowed = $field->options();
            $seen = [];
            $labels = [];
            $total = 0;
            foreach ($groups as $i => $group) {
                if (! is_array($group) || array_diff(array_map('strval', array_keys($group)), ['label', 'values']) !== []
                    || ! is_array($group['values'] ?? null) || ! array_is_list($group['values']) || $group['values'] === []) {
                    $errors[] = "groups.{$i}: a label and a non-empty list of values are needed";

                    continue;
                }
                if (($error = self::labelError($group['label'] ?? null)) !== null) {
                    $errors[] = "groups.{$i}.label: {$error}";
                } elseif (isset($labels[trim($group['label'])])) {
                    $errors[] = "groups.{$i}.label: used twice";
                } else {
                    $labels[trim($group['label'])] = true;
                }
                foreach ($group['values'] as $value) {
                    if (! is_string($value) && ! is_int($value) || ! array_key_exists((string) $value, $allowed)) {
                        $errors[] = "groups.{$i}: value [".(is_scalar($value) ? $value : '?')."] is not an option of [{$field->key}]";

                        continue 2;
                    }
                    if (isset($seen[(string) $value])) {
                        $errors[] = "groups.{$i}: value [{$value}] is already in another group";

                        continue 2;
                    }
                    $seen[(string) $value] = true;
                }
                $total += count($group['values']);
            }
            if ($total > QuerySpec::MAX_VALUES) {
                $errors[] = 'groups: too many values';
            }
        }
        if (isset($options['bands'])) {
            $bands = $options['bands'];
            if (count($bands) > self::MAX_BANDS) {
                return [...$errors, 'bands: at most '.self::MAX_BANDS.' bands'];
            }
            foreach ($bands as $i => $band) {
                if (! is_array($band) || array_diff(array_map('strval', array_keys($band)), ['from', 'to', 'label']) !== []) {
                    $errors[] = "bands.{$i}: from, to and an optional label are needed";

                    continue;
                }
                $from = $band['from'] ?? null;
                $to = $band['to'] ?? null;
                $number = fn ($v) => $v === null || ((is_int($v) || is_float($v)) && is_finite((float) $v) && abs((float) $v) <= 1e12);
                if (! $number($from) || ! $number($to) || ($from === null && $to === null)) {
                    $errors[] = "bands.{$i}: from and to are numbers (one may be open)";
                } elseif ($from !== null && $to !== null && $from >= $to) {
                    $errors[] = "bands.{$i}: from must be below to";
                }
                if (array_key_exists('label', $band) && $band['label'] !== null && ($error = self::labelError($band['label'])) !== null) {
                    $errors[] = "bands.{$i}.label: {$error}";
                }
            }
        }

        return $errors;
    }

    /** A user's label: short plain text without control characters and without a long run of digits (a national or mobile number). */
    public static function labelError(mixed $label): ?string
    {
        if (! is_string($label) || trim($label) === '') {
            return 'text is needed';
        }
        if (! mb_check_encoding($label, 'UTF-8')) {
            return 'not valid text';
        }
        if (mb_strlen($label) > self::MAX_LABEL) {
            return 'at most '.self::MAX_LABEL.' characters';
        }
        if (preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $label) === 1) {
            return 'no control characters';
        }
        if (preg_match('/(?:\p{Nd}[\s\-.\/]*){7,}/u', $label) === 1) {
            return 'no long numbers (a national or mobile number is never stored in a report)';
        }

        return null;
    }

    /** @throws InvalidQuerySpec */
    public function validate(Dataset $dataset): self
    {
        $errors = $this->errors($dataset);
        if ($errors !== []) {
            throw new InvalidQuerySpec($errors);
        }

        return $this;
    }
}
