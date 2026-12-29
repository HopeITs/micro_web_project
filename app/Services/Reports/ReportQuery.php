<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\Field;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Runs a ReportSpec as ONE GROUP BY query (smart-search plan 2026-11, phase 3) and shapes the rows as a pivot (ReportResult).
 *
 *   SELECT <rows> g_r, <columns> g_c, <currency> g_cur, COUNT(*) m_n, ... FROM <dataset base> WHERE city IN (...) AND <filters>
 *   GROUP BY g_r, g_c, g_cur
 *
 * - Cities: only those where the account holds every view capability of the dataset (plus `$extraCapabilities`, e.g. the
 *   export capability), on top of the CityScope the dataset's base query already carries.
 * - Every select expression is also a GROUP BY item (by alias) or an aggregate, so the query is valid under ONLY_FULL_GROUP_BY.
 * - Money is never added across currencies: a money measure forces the dataset's currency as one more grouping, and the
 *   result has one slice (table) per currency.
 * - The measures are kept as parts (rows, distinct keys, sum, count of values, min, max) so row, column and grand totals
 *   are exact for every measure, including an average, without a second query.
 */
final class ReportQuery
{
    public const MAX_ROWS = 200;

    public const MAX_COLUMNS = 40;

    public function __construct(private AccountAccess $access) {}

    /** @return list<int> the cities a report of this dataset covers for the account */
    public function cityIds(WebAccount $account, Dataset $dataset, array $extraCapabilities = []): array
    {
        return $this->access->citiesWithAll($account, [...$dataset->viewCapabilities(), ...$extraCapabilities])->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<string>  $extraCapabilities  further per-city capabilities the covered cities must hold
     * @param  string  $search  the words of a page's search box, applied as the dataset searches its list
     *
     * @throws InvalidQuerySpec
     */
    public function run(WebAccount $account, Dataset $dataset, ReportSpec $spec, array $extraCapabilities = [], string $search = ''): ReportResult
    {
        $spec->validate($dataset);
        if ($spec->isExtended()) {
            throw new InvalidQuerySpec(['spec: groups, bands, "exclude not set", several measures or measure conditions are computed by ReportQuery::table()']);
        }
        $cities = $this->cityIds($account, $dataset, $extraCapabilities);
        if ($cities === []) {
            return new ReportResult($spec, $dataset, [], [], [], false);
        }

        $rowField = $dataset->field($spec->rows);
        $colField = $spec->columns === null ? null : $dataset->field($spec->columns);
        $measure = $spec->measureField === null ? null : $dataset->field($spec->measureField);
        $currency = $measure?->type === 'money' ? $dataset->field((string) $dataset->currencyField()) : null;

        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities);
        $dataset->search($query, $search);
        $spec->filters->apply($query, $dataset, [], false);
        $base = $query->toBase()->reorder();

        $select = [DB::raw($dataset->groupSql($rowField, $spec->grain($dataset, 'rows')).' as g_r')];
        $group = ['g_r'];
        if ($colField !== null) {
            $select[] = DB::raw($dataset->groupSql($colField, $spec->grain($dataset, 'columns')).' as g_c');
            $group[] = 'g_c';
        }
        if ($currency !== null) {
            $select[] = DB::raw("{$currency->sql} as g_cur");
            $group[] = 'g_cur';
        }
        $select[] = DB::raw('COUNT(*) as m_n');
        match ($spec->measure) {
            'distinct' => $select[] = DB::raw('COUNT(DISTINCT '.$dataset->measureKey().') as m_d'),
            'sum' => $select[] = DB::raw("SUM({$measure->sql}) as m_s"),
            'avg' => array_push($select, DB::raw("SUM({$measure->sql}) as m_s"), DB::raw("COUNT({$measure->sql}) as m_c")),
            'min' => $select[] = DB::raw("MIN({$measure->sql}) as m_min"),
            'max' => $select[] = DB::raw("MAX({$measure->sql}) as m_max"),
            default => null,
        };
        $rows = $dataset->lean($base->select($select)->groupBy(...$group))->get();

        return $this->shape($spec, $dataset, $rowField, $colField, $currency !== null, $rows);
    }

    // ---------------------------------------------------------------- X6.3 R1: the statistical report table

    /**
     * Every measure of the spec side by side over the same rows (and columns), each with its own conditions, as a ReportTable.
     *
     * Totals are never added up from the cells: the same SELECT runs once per grouping (rows x columns, rows, columns, everything), so a
     * distinct count (records, persons, families) is exact in every total and every percent of a row, column or grand total.
     * The cities, the search words and the report's filters are those of run(); a measure's conditions only narrow that measure,
     * inside the same city-scoped rows (CASE WHEN ... inside the aggregate), so they can never reach another city's rows, and the
     * national and mobile numbers read as empty outside the cities where the signed-in account manages people (ContactAccess).
     *
     * @param  list<string>  $extraCapabilities  further per-city capabilities the covered cities must hold
     * @param  string  $search  the words of a page's search box, applied as the dataset searches its list
     * @param  list<int>|null  $onlyCities  X6.3 R3a: a report's chosen cities; only ever narrows the account's own (null: all of them)
     * @param  (\Closure(\Illuminate\Database\Eloquent\Builder): void)|null  $narrow  X6.3 R3a: a further condition on the source's rows
     *                                                                                (a report's years, see SharedFilters / Dataset::narrowToProjects())
     *
     * @throws InvalidQuerySpec
     */
    public function table(WebAccount $account, Dataset $dataset, ReportSpec $spec, array $extraCapabilities = [], string $search = '',
        ?array $onlyCities = null, ?\Closure $narrow = null): ReportTable
    {
        $spec->validate($dataset);
        $measures = $spec->measureList();
        $levels = $spec->rowLevels($dataset);
        $rowField = $dataset->field($spec->rows);
        $colField = $spec->columns === null ? null : $dataset->field($spec->columns);
        // X5.7: a "has / has not" condition reads related records: only the cities where those may be read too.
        $cities = $this->cityIds($account, $dataset, [...$extraCapabilities, ...$spec->relationCapabilities($dataset)]);
        if ($onlyCities !== null) {
            $cities = array_values(array_intersect($cities, array_map('intval', $onlyCities)));
        }
        if ($cities === []) {
            return new ReportTable($spec, $dataset, $measures, [], [], [], $colField !== null, [], count($levels));
        }

        $money = false;
        foreach ($measures as $m) {
            $money = $money || ($m['field'] !== null && ! in_array($m['type'], ReportSpec::VALUE_COUNTS, true) && $dataset->field($m['field'])?->type === 'money');
        }
        // W1: amounts grouped by bands are split by currency too (a band never holds two currencies).
        foreach ([...array_column($levels, 'field'), $spec->columns] as $key) {
            $money = $money || ($key !== null && $dataset->field($key)?->type === 'money' && $dataset->currencyField() !== null);
        }
        $currency = $money ? $dataset->field((string) $dataset->currencyField()) : null;
        $rowDims = array_map(fn (array $level) => self::dimensionSql($dataset, $dataset->dimensionField($level['field'], $level['options']), $level['grain'], $level['options']), $levels);
        $colDim = $colField === null ? null : self::dimensionSql($dataset, $colField, $spec->grain($dataset, 'columns'), $spec->options('columns'));
        $aggregates = [];
        foreach ($measures as $i => $m) {
            $aggregates[$m['key']] = self::measureSql($dataset, $m, "a{$i}");
        }

        // One SELECT per grouping: every row level (its subtotals) with and without the columns, the columns alone and everything, so
        // every total is computed by the database (distinct counts stay exact). At most 3 levels: 8 queries for an element with columns.
        $sets = [];
        for ($depth = 1; $depth <= count($levels); $depth++) {
            if ($colField !== null) {
                $sets[] = [$depth, true];
            }
            $sets[] = [$depth, false];
        }
        if ($colField !== null) {
            $sets[] = [0, true];
        }
        $sets[] = [0, false];
        // X6.3: a share of the documented rows needs the totals of the rows whose first row field is recorded (one or two more queries).
        if (array_filter($measures, fn ($m) => ($m['base'] ?? null) === 'set') !== []) {
            if ($colField !== null) {
                $sets[] = [0, true, true];
            }
            $sets[] = [0, false, true];
        }
        $found = [];
        foreach ($sets as $set) {
            [$depth, $byCol] = $set;
            $setOnly = $set[2] ?? false;
            $parts = [];
            $bindings = [];
            $group = [];
            for ($l = 0; $l < $depth; $l++) {
                $parts[] = $rowDims[$l][0]." as g_r{$l}";
                array_push($bindings, ...$rowDims[$l][1]);
                $group[] = "g_r{$l}";
            }
            if ($byCol) {
                [$parts[], $more] = [$colDim[0].' as g_c', $colDim[1]];
                array_push($bindings, ...$more);
                $group[] = 'g_c';
            }
            if ($currency !== null) {
                $parts[] = "{$currency->sql} as g_cur";
                $group[] = 'g_cur';
            }
            $parts[] = 'COUNT(*) as g_n';
            foreach ($aggregates as [$sql, $more]) {
                $parts[] = $sql;
                array_push($bindings, ...$more);
            }
            $query = $this->tableBase($dataset, $spec, $cities, $search, $narrow)->select([])->selectRaw(implode(', ', $parts), $bindings);
            if ($setOnly) {
                $query->whereRaw('('.$rowDims[0][0].') IS NOT NULL', $rowDims[0][1]);
            }
            if ($group !== []) {
                $query->groupBy(...$group);
            }
            foreach ($dataset->lean($query)->get() as $row) {
                if ((int) $row->g_n === 0) {
                    continue; // the grand total of no rows
                }
                $slice = $currency === null ? '' : self::key($row->g_cur);
                $values = [];
                foreach ($measures as $i => $m) {
                    $values[$m['key']] = self::measureValue($m['type'], $row, "a{$i}");
                }
                $path = [];
                for ($l = 0; $l < $depth; $l++) {
                    $path[] = self::key($row->{"g_r{$l}"});
                }
                $found[$slice][$setOnly ? 'set' : $depth][$byCol ? 'c' : '-'][implode(ReportTable::SEPARATOR, $path)][$byCol ? self::key($row->g_c) : ''] = $values;
            }
        }
        // W1: a median per grouping, one window query each (the same city-scoped rows, conditions and currency split as the cells).
        foreach ($measures as $m) {
            if (! in_array($m['type'], ReportSpec::STAT_MEASURES, true)) {
                continue;
            }
            foreach ($sets as $set) {
                $this->medians($found, $dataset, $spec, $m, $set, $rowDims, $colDim, $currency, $cities, $search, $narrow);
            }
        }

        return $this->shapeTable($spec, $dataset, $measures, $levels, $colField, $currency !== null, $found, $cities);
    }

    /**
     * W1: the median of one measure for one grouping set, written into $found next to the other measures. Portable SQL (SQLite 3.25+,
     * MySQL 8, MariaDB 10.2+): the values of each group are numbered in order (ROW_NUMBER) and counted (COUNT OVER); the middle one, or the
     * average of the two middle ones, is the median: 2 x position between count and count + 2.
     *
     * @param  array{0: int, 1: bool, 2?: bool}  $set
     * @param  list<array{0: string, 1: list<mixed>}>  $rowDims
     * @param  array{0: string, 1: list<mixed>}|null  $colDim
     */
    private function medians(array &$found, Dataset $dataset, ReportSpec $spec, array $m, array $set, array $rowDims, ?array $colDim,
        ?Field $currency, array $cities, string $search, ?\Closure $narrow): void
    {
        [$depth, $byCol] = $set;
        $setOnly = $set[2] ?? false;
        $parts = [];
        $bindings = [];
        $group = [];
        for ($l = 0; $l < $depth; $l++) {
            $parts[] = $rowDims[$l][0]." as g_r{$l}";
            array_push($bindings, ...$rowDims[$l][1]);
            $group[] = "g_r{$l}";
        }
        if ($byCol) {
            $parts[] = $colDim[0].' as g_c';
            array_push($bindings, ...$colDim[1]);
            $group[] = 'g_c';
        }
        if ($currency !== null) {
            $parts[] = "{$currency->sql} as g_cur";
            $group[] = 'g_cur';
        }
        $value = $dataset->field((string) $m['field'])->sql;
        $parts[] = "({$value}) as g_v";
        $inner = $this->tableBase($dataset, $spec, $cities, $search, $narrow)->select([])->selectRaw(implode(', ', $parts), $bindings)
            ->whereRaw("({$value}) IS NOT NULL");
        if ($setOnly) {
            $inner->whereRaw('('.$rowDims[0][0].') IS NOT NULL', $rowDims[0][1]);
        }
        [$condition, $more] = self::conditionSql($dataset, $m['filters'], $m['where'] ?? null);
        if ($condition !== null) {
            $inner->whereRaw($condition, $more);
        }
        $partition = $group === [] ? '' : 'PARTITION BY '.implode(', ', $group).' ';
        $numbered = DB::query()->fromSub($dataset->lean($inner), 'mt')->select([...$group, 'g_v'])
            ->selectRaw("ROW_NUMBER() OVER ({$partition}ORDER BY g_v) as g_rn, COUNT(*) OVER (".rtrim($partition).') as g_cnt');
        $query = DB::query()->fromSub($numbered, 'mn')->select($group)->selectRaw('AVG(g_v) as g_med')
            ->whereRaw('2 * g_rn BETWEEN g_cnt AND g_cnt + 2');
        if ($group !== []) {
            $query->groupBy(...$group);
        }
        foreach ($query->get() as $row) {
            $slice = $currency === null ? '' : self::key($row->g_cur);
            $path = [];
            for ($l = 0; $l < $depth; $l++) {
                $path[] = self::key($row->{"g_r{$l}"});
            }
            $at = [$slice, $setOnly ? 'set' : $depth, $byCol ? 'c' : '-', implode(ReportTable::SEPARATOR, $path), $byCol ? self::key($row->g_c) : ''];
            if (isset($found[$at[0]][$at[1]][$at[2]][$at[3]][$at[4]])) {
                $found[$at[0]][$at[1]][$at[2]][$at[3]][$at[4]][$m['key']] = $row->g_med === null ? null : (float) $row->g_med;
            }
        }
    }

    /** The city-scoped, searched and filtered rows of a table, without the rows whose dimension is excluded as "not set". */
    private function tableBase(Dataset $dataset, ReportSpec $spec, array $cities, string $search, ?\Closure $narrow = null): Builder
    {
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities);
        if ($narrow !== null) {
            $narrow($query);
        }
        $dataset->search($query, $search);
        $spec->filters->apply($query, $dataset, [], false);
        if ($spec->where !== null) {
            Conditions::apply($query, $dataset, $spec->where);
        }
        $excluded = [[$spec->columns, $spec->options('columns')]];
        foreach ($spec->rowLevels($dataset) as $level) {
            $excluded[] = [$level['field'], $level['options']];
        }
        foreach ($excluded as [$key, $options]) {
            if ($key === null || ($options['empty'] ?? 'show') !== 'exclude') {
                continue;
            }
            $field = $dataset->dimensionField($key, $options);
            $query->whereRaw("({$field->sql}) IS NOT NULL");
            if ($field->type === 'enum') {
                $query->whereRaw("({$field->sql}) <> ''");
            }
        }

        return $query->toBase()->reorder();
    }

    /**
     * SQL (and bindings) grouping a dimension: the field (a date by its grain), or with groups "#g:<n>" for a value of group n and the
     * value itself otherwise, or with bands "#b:<n>" for band n (the first band that holds the number) and "#b:out" for a number in
     * none. NULL stays NULL ("not set").
     *
     * @return array{0: string, 1: list<int|float|string>}
     */
    public static function dimensionSql(Dataset $dataset, Field $field, ?string $grain, array $options): array
    {
        $sql = $dataset->groupSql($field, $grain);
        $bindings = [];
        if (isset($options['groups'])) {
            $text = DB::connection()->getDriverName() === 'sqlite' ? 'TEXT' : 'CHAR';
            $cases = [];
            foreach (array_values($options['groups']) as $i => $group) {
                // Ids and numeric codes compare as numbers (an expression has no column type to convert a text value on SQLite).
                $values = array_map(fn ($v) => is_int($v) || ctype_digit((string) $v) ? (int) $v : (string) $v, $group['values']);
                $cases[] = "WHEN ({$sql}) IN (".implode(', ', array_fill(0, count($values), '?')).") THEN '#g:{$i}'";
                array_push($bindings, ...$values);
            }

            return ["(CASE WHEN ({$sql}) IS NULL THEN NULL ".implode(' ', $cases)." ELSE CAST(({$sql}) AS {$text}) END)", $bindings];
        }
        if (isset($options['bands'])) {
            $cases = [];
            foreach (array_values($options['bands']) as $i => $band) {
                $test = [];
                foreach (['from' => '>=', 'to' => '<'] as $side => $operator) {
                    if (($band[$side] ?? null) !== null) {
                        $test[] = "({$sql}) {$operator} ?";
                        $bindings[] = $band[$side] + 0;
                    }
                }
                $cases[] = 'WHEN '.implode(' AND ', $test)." THEN '#b:{$i}'";
            }

            return ["(CASE WHEN ({$sql}) IS NULL THEN NULL ".implode(' ', $cases)." ELSE '#b:out' END)", $bindings];
        }

        return [$sql, []];
    }

    /**
     * The aggregates of one measure as select items named "<alias>" (and "<alias>_c" for an average's count), with its conditions inside.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private static function measureSql(Dataset $dataset, array $m, string $alias): array
    {
        [$condition, $bindings] = self::conditionSql($dataset, $m['filters'], $m['where'] ?? null);
        $when = fn (string $value) => $condition === null ? $value : "CASE WHEN {$condition} THEN {$value} END";
        $twice = [...$bindings, ...$bindings];
        $field = $m['field'] === null ? null : $dataset->field($m['field'])->sql;

        return match ($m['type']) {
            'count', 'share' => [$condition === null ? "COUNT(*) as {$alias}" : "SUM(CASE WHEN {$condition} THEN 1 ELSE 0 END) as {$alias}", $bindings],
            'distinct' => ['COUNT(DISTINCT '.$when($dataset->measureKey()).") as {$alias}", $bindings],
            'persons' => ['COUNT(DISTINCT '.$when((string) $dataset->personKey()).") as {$alias}", $bindings],
            'families' => ['COUNT(DISTINCT '.$when((string) $dataset->familyKey()).") as {$alias}", $bindings],
            'sum' => ['SUM('.$when($field).") as {$alias}", $bindings],
            'avg' => ['SUM('.$when($field).") as {$alias}, COUNT(".$when($field).") as {$alias}_c", $twice],
            'min' => ['MIN('.$when($field).") as {$alias}", $bindings],
            'max' => ['MAX('.$when($field).") as {$alias}", $bindings],
            'median' => ["NULL as {$alias}", []], // W1: computed by medians()
            'filled', 'empty' => (function () use ($dataset, $m, $field, $condition, $bindings, $alias) {
                // Text-like values also read '' as not recorded (never a number: MySQL compares 0 = '' as true).
                $blank = in_array($dataset->field($m['field'])->type, ['text', 'enum'], true) ? " OR ({$field}) = ''" : '';
                $test = $m['type'] === 'empty' ? "(({$field}) IS NULL{$blank})" : "(({$field}) IS NOT NULL".($blank === '' ? '' : " AND ({$field}) <> ''").')';

                return ['SUM(CASE WHEN '.$test.($condition === null ? '' : " AND {$condition}")." THEN 1 ELSE 0 END) as {$alias}", $bindings];
            })(),
        };
    }

    /**
     * A measure's conditions as one SQL predicate on the dataset's base query (the same compiled WHERE the report's own filters make),
     * or null when it has none.
     *
     * @param  list<array>  $filters  already validated
     * @return array{0: ?string, 1: list<mixed>}
     */
    private static function conditionSql(Dataset $dataset, array $filters, ?array $where = null): array
    {
        if ($filters === [] && $where === null) {
            return [null, []];
        }
        $query = $dataset->query()->getModel()->newModelQuery();
        (new QuerySpec($filters))->apply($query, $dataset, [], false);
        if ($where !== null) {
            Conditions::apply($query, $dataset, $where);
        }
        $base = $query->toBase();
        $sql = preg_replace('/\Awhere\s+/i', '', $base->getGrammar()->compileWheres($base));

        return ["({$sql})", $base->getBindings()];
    }

    private static function measureValue(string $type, object $row, string $alias): ?float
    {
        $value = $row->{$alias} ?? null;

        return match ($type) {
            'count', 'share', 'distinct', 'persons', 'families', 'filled', 'empty' => (float) ($value ?? 0),
            'avg' => (int) ($row->{$alias.'_c'} ?? 0) > 0 ? (float) $value / (int) $row->{$alias.'_c'} : null,
            default => $value === null ? null : (float) $value,
        };
    }

    /**
     * @param  list<array{field: string, grain: ?string, options: array}>  $levels  the row levels (ReportSpec::rowLevels())
     * @param  array<string, array<int, array<string, array<string, array<string, array<string, ?float>>>>>>  $found  slice => depth => "c"|"-" => row path => column => measure => value
     */
    private function shapeTable(ReportSpec $spec, Dataset $dataset, array $measures, array $levels, ?Field $colField, bool $byCurrency, array $found, array $cities): ReportTable
    {
        $depthCount = count($levels);
        $fields = array_map(fn (array $level) => $dataset->field($level['field']), $levels);
        $colOptions = $spec->options('columns');
        $paths = [];
        $colKeys = [];
        foreach ($found as $sets) {
            for ($depth = 1; $depth <= $depthCount; $depth++) {
                foreach (array_keys($sets[$depth]['-'] ?? []) as $path) {
                    $paths[$depth][(string) $path] = true;
                }
            }
            foreach (array_keys($sets[0]['c'][''] ?? []) as $c) {
                $colKeys[(string) $c] = true;
            }
        }
        // Depth first: under each outer value its inner rows, then the outer value's own row (its subtotal).
        $rowLabels = [];
        $walk = function (int $depth, ?string $prefix) use (&$walk, &$rowLabels, $paths, $levels, $fields, $depthCount): array {
            $children = [];
            foreach (array_keys($paths[$depth] ?? []) as $path) {
                $parts = explode(ReportTable::SEPARATOR, (string) $path);
                if ($prefix === null || implode(ReportTable::SEPARATOR, array_slice($parts, 0, $depth - 1)) === $prefix) {
                    $children[$parts[$depth - 1]] = (string) $path;
                }
            }
            $out = [];
            foreach (self::groupOrder($fields[$depth - 1], $levels[$depth - 1]['options'], array_map('strval', array_keys($children))) as $key) {
                $path = $children[$key];
                $rowLabels[$path] = self::groupLabel($fields[$depth - 1], $levels[$depth - 1]['options'], $key);
                if ($depth < $depthCount) {
                    array_push($out, ...$walk($depth + 1, $path));
                }
                $out[] = $path;
            }

            return $out;
        };
        $rowOrder = $walk(1, null);
        $colOrder = $colField === null ? [] : self::groupOrder($colField, $colOptions, array_keys($colKeys));
        $colLabels = [];
        foreach ($colOrder as $key) {
            $colLabels[$key] = self::groupLabel($colField, $colOptions, $key);
        }

        ksort($found);
        $slices = [];
        foreach ($found as $currency => $sets) {
            if (! isset($sets[1]['-'])) {
                continue;
            }
            $cells = [];
            $rowTotals = [];
            for ($depth = 1; $depth <= $depthCount; $depth++) {
                foreach ($sets[$depth]['c'] ?? [] as $r => $byCol) {
                    foreach ($byCol as $c => $values) {
                        $cells[(string) $r][(string) $c] = $values;
                    }
                }
                foreach ($sets[$depth]['-'] ?? [] as $r => $byCol) {
                    $rowTotals[(string) $r] = $byCol[''];
                }
            }
            $colTotals = [];
            foreach ($sets[0]['c'] ?? [] as $byCol) {
                foreach ($byCol as $c => $values) {
                    $colTotals[(string) $c] = $values;
                }
            }
            $slices[] = [
                'currency' => $byCurrency ? (string) $currency : null,
                'rows' => array_values(array_filter($rowOrder, fn ($r) => isset($rowTotals[$r]))),
                'cols' => array_values(array_filter($colOrder, fn ($c) => isset($colTotals[$c]))),
                'cells' => $cells,
                'rowTotals' => $rowTotals,
                'colTotals' => $colTotals,
                'grand' => $sets[0]['-']['']['']
                    ?? array_fill_keys(array_column($measures, 'key'), null),
                'setGrand' => $sets['set']['-'][''][''] ?? null,
                'setColTotals' => array_map(fn ($byCol) => $byCol, $sets['set']['c'][''] ?? []),
            ];
        }

        return new ReportTable($spec, $dataset, $measures, $slices, $rowLabels, $colLabels, $colField !== null, $cities, $depthCount);
    }

    /** Label of a group key of a dimension with groups or bands (see dimensionSql()); otherwise as label(). */
    public static function groupLabel(Field $field, array $options, string $key): string
    {
        if ($key === '' && trim((string) ($options['empty_label'] ?? '')) !== '') {
            return trim((string) $options['empty_label']); // X6.3: "not set" under a name of the report's own ("unspecified")
        }
        if (preg_match('/\A#g:(\d+)\z/', $key, $m) === 1 && isset($options['groups'][(int) $m[1]])) {
            return trim((string) $options['groups'][(int) $m[1]]['label']);
        }
        if ($key === '#b:out') {
            return __('report_builder.band_outside');
        }
        if (preg_match('/\A#b:(\d+)\z/', $key, $m) === 1 && isset($options['bands'][(int) $m[1]])) {
            $band = $options['bands'][(int) $m[1]];
            if (($band['label'] ?? null) !== null && trim((string) $band['label']) !== '') {
                return trim((string) $band['label']);
            }
            $number = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');

            return match (true) {
                ($band['from'] ?? null) === null => __('report_builder.band_under', ['to' => $number($band['to'])]),
                ($band['to'] ?? null) === null => __('report_builder.band_from', ['from' => $number($band['from'])]),
                default => __('report_builder.band_range', ['from' => $number($band['from']), 'to' => $number($band['to'])]),
            };
        }

        return self::label($field, $key);
    }

    /**
     * Groups first in their order, then bands in theirs and "outside the bands", then the plain values as order() puts them, "not set" last.
     *
     * @param  list<string|int>  $keys
     * @return list<string>
     */
    public static function groupOrder(Field $field, array $options, array $keys): array
    {
        $keys = array_map('strval', $keys);
        $special = [];
        $plain = [];
        foreach ($keys as $key) {
            if (preg_match('/\A#(g|b):(\d+|out)\z/', $key, $m) === 1) {
                $special[$key] = $m[2] === 'out' ? PHP_INT_MAX : (int) $m[2];
            } else {
                $plain[] = $key;
            }
        }
        asort($special);

        return [...array_map('strval', array_keys($special)), ...self::order($field, $plain)];
    }

    private function shape(ReportSpec $spec, Dataset $dataset, Field $rowField, ?Field $colField, bool $byCurrency, iterable $rows): ReportResult
    {
        $slices = [];
        $rowKeys = [];
        $colKeys = [];
        foreach ($rows as $row) {
            $r = self::key($row->g_r);
            $c = $colField === null ? '' : self::key($row->g_c);
            $slice = $byCurrency ? self::key($row->g_cur) : '';
            $rowKeys[$r] = true;
            $colKeys[$c] = true;
            $slices[$slice]['cells'][$r][$c] = [
                'n' => (int) $row->m_n, 'd' => (int) ($row->m_d ?? 0), 's' => (float) ($row->m_s ?? 0), 'c' => (int) ($row->m_c ?? 0),
                'min' => isset($row->m_min) ? (float) $row->m_min : null, 'max' => isset($row->m_max) ? (float) $row->m_max : null,
            ];
        }

        $rowOrder = self::order($rowField, array_keys($rowKeys));
        $colOrder = $colField === null ? [''] : self::order($colField, array_keys($colKeys));
        $rowLabels = [];
        foreach ($rowOrder as $key) {
            $rowLabels[$key] = self::label($rowField, $key);
        }
        $colLabels = [];
        foreach ($colOrder as $key) {
            $colLabels[$key] = $colField === null ? '' : self::label($colField, $key);
        }

        ksort($slices);
        $out = [];
        foreach ($slices as $currency => $slice) {
            $presentCols = [];
            foreach ($slice['cells'] as $cells) {
                foreach (array_keys($cells) as $c) {
                    $presentCols[(string) $c] = true;
                }
            }
            $out[] = [
                'currency' => $byCurrency ? (string) $currency : null,
                'rows' => array_values(array_intersect($rowOrder, array_map('strval', array_keys($slice['cells'])))),
                'cols' => array_values(array_intersect($colOrder, array_map('strval', array_keys($presentCols)))),
                'cells' => $slice['cells'],
            ];
        }

        return new ReportResult($spec, $dataset, $out, $rowLabels, $colLabels, $colField !== null);
    }

    /** null and '' are the same "not set" group. */
    private static function key(mixed $value): string
    {
        return $value === null || $value === '' ? '' : (string) $value;
    }

    /** Label of one group value: the lookup / enum option in the current language, the year or month, or "not set". */
    public static function label(Field $field, string $key): string
    {
        if ($key === '') {
            return __('report_builder.not_set');
        }

        return $field->type === 'date' ? $key : ($field->options()[$key] ?? $key);
    }

    /**
     * Option fields in the order of their list (lookup order), dates ascending, anything unknown after them, "not set" last.
     *
     * @param  list<string|int>  $keys
     * @return list<string>
     */
    private static function order(Field $field, array $keys): array
    {
        $keys = array_map('strval', $keys);
        $position = $field->type === 'date' ? [] : array_flip(array_map('strval', array_keys($field->options())));
        usort($keys, function (string $a, string $b) use ($position) {
            if ($a === '' || $b === '') {
                return $a === '' ? ($b === '' ? 0 : 1) : -1;
            }
            $pa = $position[$a] ?? PHP_INT_MAX;
            $pb = $position[$b] ?? PHP_INT_MAX;

            return $pa <=> $pb ?: strnatcmp($a, $b);
        });

        return $keys;
    }
}
