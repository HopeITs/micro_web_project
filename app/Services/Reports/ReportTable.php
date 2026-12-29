<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Support\Datasets\Dataset;
use App\Support\Datasets\ReportSpec;

/**
 * X6.3 R1: the answer of ReportQuery::table() — several measures side by side over the same rows (and columns), one slice per currency
 * (a single slice, currency null, when no money is measured). Every cell, row total, column total and grand total was computed by the
 * database for its own grouping, so distinct counts (records, persons, families) are exact everywhere, and a percent is the value over
 * the row's, the column's or the grand total of the same measure.
 *
 * Keys are the raw group values as strings ("" = not set; a lookup id; an enum code; a year or month), "#g:<n>" for the n-th named group,
 * "#b:<n>" for the n-th band and "#b:out" for numbers outside the bands.
 *
 * X5.7: with several row fields ($levels > 1) a row key is the path of its values joined by SEPARATOR ("<outer>, unit separator, <inner>"); the rows
 * are listed depth first, every outer value after its inner rows as their subtotal (its own row, computed by the database).
 */
final class ReportTable
{
    public const SEPARATOR = "\x1F";

    /**
     * @param  list<array{key: string, type: string, field: ?string, filters: list<array>, percent: ?string, label: ?string}>  $measures
     * @param  list<array{currency: ?string, rows: list<string>, cols: list<string>, cells: array<string, array<string, array<string, ?float>>>, rowTotals: array<string, array<string, ?float>>, colTotals: array<string, array<string, ?float>>, grand: array<string, ?float>}>  $slices
     * @param  array<string, string>  $rowLabels  every row key => label, in order
     * @param  array<string, string>  $colLabels  every column key => label, in order
     * @param  list<int>  $cities  the cities the numbers cover
     */
    public function __construct(
        public readonly ReportSpec $spec,
        public readonly Dataset $dataset,
        public readonly array $measures,
        public readonly array $slices,
        public readonly array $rowLabels,
        public readonly array $colLabels,
        public readonly bool $hasColumns,
        public readonly array $cities,
        public readonly int $levels = 1,
        public readonly int $hiddenRows = 0,
    ) {}

    /** The row orders sorted() takes. */
    public const DIRECTIONS = ['desc', 'asc'];

    /**
     * M1 (analyze): the rows of every slice ordered by one measure's row total (siblings under the same outer value are ordered among
     * themselves, every outer value still after its inner rows), and optionally only the first $top outer values. Nothing is added up
     * here: every cell and total stays the database's own, so the grand total still covers every row (hiddenRows says how many outer
     * values are left out). A null or unknown $measure keeps the engine's order (with $top: the first measure, largest first).
     *
     * @param  list<int>  $natural  X17: row levels (from 1) that keep the engine's order whatever the measure (years, months, ranges); $top
     *                              still picks the largest ones
     */
    public function sorted(?string $measure, string $direction = 'desc', int $top = 0, array $natural = []): self
    {
        $keys = array_column($this->measures, 'key');
        if (! in_array($measure, $keys, true)) {
            if ($top <= 0) {
                return $this;
            }
            [$measure, $direction] = [$keys[0] ?? null, 'desc'];
        }
        $direction = in_array($direction, self::DIRECTIONS, true) ? $direction : 'desc';
        $root = "\x1Eroot"; // never a row key: a key is a group value or a path of them
        $slices = [];
        $hidden = 0;
        foreach ($this->slices as $data) {
            $children = [];
            foreach ($data['rows'] as $r) {
                $parts = $this->levels > 1 ? explode(self::SEPARATOR, (string) $r) : [(string) $r];
                $children[count($parts) === 1 ? $root : implode(self::SEPARATOR, array_slice($parts, 0, -1))][] = (string) $r;
            }
            $value = fn (string $r): ?float => $data['rowTotals'][$r][$measure] ?? null;
            foreach ($children as $parent => $listed) {
                $list = $listed;
                usort($list, function (string $a, string $b) use ($value, $direction): int {
                    [$va, $vb] = [$value($a), $value($b)];
                    if ($va === null || $vb === null) {
                        return ($va === null) <=> ($vb === null); // no value last, whatever the direction
                    }

                    return $direction === 'asc' ? $va <=> $vb : $vb <=> $va;
                });
                if ($top > 0 && $parent === $root && count($list) > $top) {
                    $hidden = max($hidden, count($list) - $top);
                    $list = array_slice($list, 0, $top);
                }
                $level = $parent === $root ? 1 : substr_count((string) $parent, self::SEPARATOR) + 2;
                $children[$parent] = in_array($level, $natural, true) ? array_values(array_intersect($listed, $list)) : $list;
            }
            $walk = function (string $parent) use (&$walk, $children): array {
                $out = [];
                foreach ($children[$parent] ?? [] as $r) {
                    array_push($out, ...$walk($r));
                    $out[] = $r;
                }

                return $out;
            };
            $data['rows'] = $walk($root);
            $slices[] = $data;
        }

        return new self($this->spec, $this->dataset, $this->measures, $slices, $this->rowLabels, $this->colLabels, $this->hasColumns, $this->cities, $this->levels, $hidden);
    }

    /**
     * M1 (analyze): series for <x-hc.chart> of one measure: the outer row values are the labels; each column is one series (one series of
     * the row totals without columns). The values are the database's, never added up here.
     *
     * @return array{labels: list<string>, datasets: list<array{label: string, data: list<float|null>}>}
     */
    public function chart(int $slice, string $measure, int $maxLabels = 30, int $maxSeries = 10): array
    {
        $pivot = $this->pivot($slice);
        $rows = array_slice(array_values(array_filter($pivot['rows'], fn (array $row) => $row['level'] === 1)), 0, $maxLabels);
        $labels = array_map(fn (array $row) => $row['label'], $rows);
        $number = fn (?array $pair) => ($pair['value'] ?? null) === null ? null : round((float) $pair['value'], 2);
        if (! $this->hasColumns) {
            $label = collect($pivot['measures'])->firstWhere('key', $measure)['label'] ?? '';

            return ['labels' => $labels, 'datasets' => [['label' => $label, 'data' => array_map(fn ($row) => $number($row['total'][$measure] ?? null), $rows)]]];
        }
        $datasets = [];
        foreach (array_slice($pivot['cols'], 0, $maxSeries) as $col) {
            $datasets[] = ['label' => $col['label'], 'data' => array_map(fn ($row) => $number($row['cells'][$col['key']][$measure] ?? null), $rows)];
        }

        return ['labels' => $labels, 'datasets' => $datasets];
    }

    public function isEmpty(): bool
    {
        return $this->slices === [];
    }

    public function byCurrency(): bool
    {
        return $this->slices !== [] && $this->slices[0]['currency'] !== null;
    }

    /** @return list<array{key: string, label: string, type: string, percent: ?string, money: bool}> the measures as columns of the table */
    public function measureHeads(): array
    {
        return array_map(fn (array $m) => [
            'key' => $m['key'], 'label' => $this->measureLabel($m), 'type' => $m['type'], 'percent' => $this->percentKind($m),
            'money' => $m['field'] !== null && ! in_array($m['type'], ReportSpec::VALUE_COUNTS, true) && $this->dataset->field($m['field'])?->type === 'money',
        ], $this->measures);
    }

    /** The user's label, else "Count of rows", "Sum: Amount", ... in the current language. */
    public function measureLabel(array $m): string
    {
        if ($m['label'] !== null && trim($m['label']) !== '') {
            return trim($m['label']);
        }
        $type = __('report_builder.measure_'.$m['type']);
        $field = $m['field'] === null ? null : $this->dataset->field($m['field'])?->label();

        return $field === null ? $type : "{$type}: {$field}";
    }

    /**
     * One number: a measure's value for a row and column key (null = their total), or its percent when $percent (the measure's own kind,
     * else "total"). Null when there is no such group or nothing to show. Used for live numbers in a report's text ({{n:key}}).
     */
    public function number(string $measure, ?string $row = null, ?string $col = null, int $slice = 0, bool $percent = false): ?float
    {
        $data = $this->slices[$slice] ?? null;
        $m = $this->find($measure);
        if ($data === null || $m === null) {
            return null;
        }
        $value = $this->raw($data, $measure, $row, $col);

        return $percent ? $this->percent($data, $m, $value, $row, $col, $this->percentKind($m) ?? 'total') : $value;
    }

    /**
     * The table of one slice: per row its cells (by column key) and its total, the column totals and the grand total, each as
     * measure key => {value, pct} (pct null unless the measure asks for a percent). At most ReportQuery::MAX_ROWS rows and MAX_COLUMNS
     * columns are listed (`truncated`), but every total covers everything.
     *
     * Every row also has its level (1 = the outer field), the labels of its path from the outer value and whether it is a subtotal
     * (an outer value's own row when there are several row fields).
     *
     * @return array{currency: ?string, measures: list<array>, cols: list<array{key: string, label: string}>, rows: list<array{key: string, label: string, level: int, labels: list<string>, subtotal: bool, cells: array<string, array<string, array{value: ?float, pct: ?float}>>, total: array<string, array{value: ?float, pct: ?float}>}>, colTotals: array<string, array<string, array{value: ?float, pct: ?float}>>, grand: array<string, array{value: ?float, pct: ?float}>, truncated: bool}
     */
    public function pivot(int $slice = 0, bool $all = false): array
    {
        $data = $this->slices[$slice];
        $rowKeys = $all ? $data['rows'] : array_slice($data['rows'], 0, ReportQuery::MAX_ROWS);
        $colKeys = $all ? $data['cols'] : array_slice($data['cols'], 0, ReportQuery::MAX_COLUMNS);
        $pair = function (?string $r, ?string $c) use ($data): array {
            $out = [];
            foreach ($this->measures as $m) {
                $value = $this->raw($data, $m['key'], $r, $c);
                $kind = $this->percentKind($m);
                // X6.3: with the base "set", the total row is the documented total (100 %), not the total with "not set" in it.
                if ($r === null && ($m['base'] ?? null) === 'set' && $kind !== null && $kind !== 'row') {
                    $value = $c === null ? ($data['setGrand'][$m['key']] ?? null) : ($data['setColTotals'][$c][$m['key']] ?? null);
                }
                $out[$m['key']] = ['value' => $value, 'pct' => $kind === null ? null : $this->percent($data, $m, $value, $r, $c, $kind)];
            }

            return $out;
        };

        $rows = [];
        foreach ($rowKeys as $r) {
            $cells = [];
            foreach ($colKeys as $c) {
                $cells[$c] = $pair($r, $c);
            }
            $parts = $this->levels > 1 ? explode(self::SEPARATOR, $r) : [$r];
            $labels = [];
            foreach (array_keys($parts) as $n) {
                $prefix = implode(self::SEPARATOR, array_slice($parts, 0, $n + 1));
                $labels[] = $this->rowLabels[$prefix] ?? $parts[$n];
            }
            $rows[] = ['key' => $r, 'label' => $this->rowLabels[$r] ?? $r, 'level' => count($parts), 'labels' => $labels,
                'subtotal' => count($parts) < $this->levels, 'cells' => $cells, 'total' => $pair($r, null)];
        }
        $cols = [];
        $colTotals = [];
        foreach ($colKeys as $c) {
            $cols[] = ['key' => $c, 'label' => $this->colLabels[$c] ?? $c];
            $colTotals[$c] = $pair(null, $c);
        }

        return ['currency' => $data['currency'], 'measures' => $this->measureHeads(), 'cols' => $cols, 'rows' => $rows, 'colTotals' => $colTotals,
            'grand' => $pair(null, null), 'truncated' => count($data['rows']) > count($rowKeys) || count($data['cols']) > count($colKeys)];
    }

    /** "share" is a count shown as its percent of the grand total. */
    private function percentKind(array $m): ?string
    {
        return $m['type'] === 'share' ? 'total' : $m['percent'];
    }

    private function find(string $key): ?array
    {
        foreach ($this->measures as $m) {
            if ($m['key'] === $key) {
                return $m;
            }
        }

        return null;
    }

    private function raw(array $data, string $measure, ?string $row, ?string $col): ?float
    {
        return match (true) {
            $row !== null && $col !== null => $data['cells'][$row][$col][$measure] ?? null,
            $row !== null => $data['rowTotals'][$row][$measure] ?? null,
            $col !== null => $data['colTotals'][$col][$measure] ?? null,
            default => $data['grand'][$measure] ?? null,
        };
    }

    private function percent(array $data, array $m, ?float $value, ?string $row, ?string $col, string $kind): ?float
    {
        if ($value === null) {
            return null;
        }
        // X6.3: a share of the documented rows: the "not set" row has none, and the base leaves it out.
        if (($m['base'] ?? null) === 'set' && $kind !== 'row') {
            if ($row !== null && explode(self::SEPARATOR, $row)[0] === '') {
                return null;
            }
            $base = $kind === 'column' && $col !== null ? ($data['setColTotals'][$col][$m['key']] ?? null) : ($data['setGrand'][$m['key']] ?? null);

            return $base === null || (float) $base === 0.0 ? null : $value / $base * 100;
        }
        $base = match ($kind) {
            'row' => $row !== null ? $this->raw($data, $m['key'], $row, null) : $this->raw($data, $m['key'], null, null),
            'column' => $col !== null ? $this->raw($data, $m['key'], null, $col) : $this->raw($data, $m['key'], null, null),
            default => $this->raw($data, $m['key'], null, null),
        };

        return $base === null || (float) $base === 0.0 ? null : $value / $base * 100;
    }
}
