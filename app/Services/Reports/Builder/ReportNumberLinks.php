<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Models\WebAccount;
use App\Services\Reports\CellConditions;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportTable;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\ReportSpec;
use App\Support\Sections;
use Throwable;

/**
 * X17.4.2: the list behind each number of a report table or card on the screen (never in print or files). The conditions are written by
 * CellConditions, as on the statistics page: a number whose rows the list cannot hold exactly (people counted once, shares, a measure
 * with its own "or", years on a source that is not the projects...) has no link. The list checks the account's access again.
 */
final class ReportNumberLinks
{
    /** Longer than this the number has no link: some servers refuse longer addresses. */
    public const MAX_ADDRESS = 2000;

    public function __construct(private ReportItemEditor $editor, private ReportQuery $query) {}

    /**
     * @param  array  $traces  ReportComputer::$traces: one per table or cards element, in the document's order
     * @return list<array<int|string, array<int, string>>> per element: row number (or "total") => column => address
     */
    public function for(WebAccount $account, array $traces): array
    {
        return array_map(function (array $trace) use ($account) {
            try {
                return $this->element($account, $trace);
            } catch (Throwable $e) {
                report($e); // a link is an extra: the number itself is still right

                return [];
            }
        }, $traces);
    }

    private function element(WebAccount $account, array $trace): array
    {
        /** @var ReportTable $table */
        $table = $trace['table'];
        $dataset = $table->dataset;
        $filters = $this->filters($account, $dataset, $table->spec, $trace['meta']);
        if ($filters === null) {
            return [];
        }
        $dims = array_map(fn (array $level) => ['field' => $level['field'], 'grain' => $level['grain'], ...$level['options']], $table->spec->rowLevels($dataset));
        $column = $table->spec->columns === null ? null
            : ['field' => $table->spec->columns, 'grain' => $table->spec->grain($dataset, 'columns'), ...$table->spec->columnOptions];
        foreach ([...$dims, ...($column === null ? [] : [$column])] as $dim) {
            if (($dim['basis'] ?? 'request') !== 'request') {
                return []; // the age counted today: the list holds the age at the request
            }
        }
        $measures = array_column($table->measures, null, 'key');
        $trees = array_keys($this->editor->conditionFields($dataset, false));
        $out = [];
        foreach ([...$trace['rows'], 'total' => null] as $r => $row) {
            foreach ($trace['pick'] as $c => [$col, $measure, $percent]) {
                $address = $percent ? null : $this->address($dataset, $dims, $column, $row, $col, $trace['currency'], $measures[$measure], $filters, $table->spec->where, $trees);
                if ($address !== null) {
                    $out[$r][$trace['offset'] + $c] = $address;
                }
            }
        }

        return $out;
    }

    /** @return array<string, array{op: string, values: list<mixed>}>|null the table's own filters, its cities and (projects) its years; null: a list cannot say them */
    private function filters(WebAccount $account, Dataset $dataset, ReportSpec $spec, array $meta): ?array
    {
        $filters = [];
        foreach ($spec->filters->filters as $f) {
            $field = $dataset->field($f['field']);
            if (isset($filters[$f['field']]) || $field === null || $field->type === 'text' || $field->sensitive || $field->contact) {
                return null;
            }
            $filters[$f['field']] = ['op' => $f['op'], 'values' => $f['values']];
        }
        $add = [];
        if (array_diff($this->query->cityIds($account, $dataset), $meta['cities']) !== []) {
            if (! isset($dataset->filterable()['city'])) {
                return null;
            }
            $add[] = CellConditions::item('city', 'in', array_map('strval', $meta['cities']));
        }
        if ($meta['years'] !== null) {
            if ($dataset->key() !== 'projects') {
                return null;
            }
            [$from, $to] = $meta['years'];
            $add[] = CellConditions::item('request_date', 'between', [$from === null ? null : $from.'-01-01', $to === null ? null : $to.'-12-31']);
        }
        $merged = CellConditions::merge($dataset, $filters, null, $add, []);

        return $merged === null ? null : $merged['filters'];
    }

    private function address(Dataset $dataset, array $dims, ?array $column, ?string $row, ?string $col, ?string $currency, array $measure, array $filters, ?array $where, array $trees): ?string
    {
        if (in_array($measure['type'], ['distinct', ...ReportSpec::KEY_MEASURES], true) || ($measure['where'] ?? null) !== null) {
            return null;
        }
        $keys = $row === null ? [] : explode(ReportTable::SEPARATOR, $row);
        $cell = array_map(fn (array $f) => CellConditions::item($f['field'], $f['op'], $f['values']), $measure['filters'] ?? []);
        foreach ([...array_map(null, $dims, array_pad($keys, count($dims), null)), ...($column === null ? [] : [[$column, $col]])] as [$dim, $key]) {
            if ($key !== null) {
                array_push($cell, ...CellConditions::forKey($dataset, $dim, $key));
            } elseif (($dim['empty'] ?? null) === 'exclude') {
                $cell[] = CellConditions::item($dim['field'], 'not_empty');
            }
        }
        if ($currency !== null && $dataset->currencyField() !== null) {
            $cell[] = CellConditions::item($dataset->currencyField(), $currency === '' ? 'empty' : 'in', $currency === '' ? [] : [$currency]);
        }
        if (in_array($measure['type'], ReportSpec::VALUE_COUNTS, true)) {
            $cell[] = CellConditions::item((string) $measure['field'], $measure['type'] === 'empty' ? 'empty' : 'not_empty');
        }
        foreach ($cell as $c) {
            $field = isset($c['field']) ? $dataset->field($c['field']) : null;
            // A text condition never goes in an address; and a blank code reads "not recorded" in a number, not in the list's condition.
            if ($field !== null && ($field->type === 'text' || ($field->type === 'enum' && in_array($c['op'], ['empty', 'not_empty'], true)))) {
                return null;
            }
        }
        $merged = CellConditions::merge($dataset, $filters, $where, $cell, $trees);
        if ($merged === null || ($merged['where'] !== null && Conditions::errors($dataset, $merged['where']) !== [])) {
            return null;
        }
        $address = route('explore.index', array_filter([
            'locale' => app()->getLocale(), 'ds' => $dataset->key(), 's' => Sections::sectionForSource($dataset->key()),
            // A grouping in the address says "something was asked", so the list's default view does not replace these conditions.
            'rows' => isset($dataset->groupable()[$dims[0]['field']]) ? $dims[0]['field'] : (string) array_key_first($dataset->groupable()),
            'f' => array_map(fn (array $f) => ['op' => $f['op'], 'values' => array_map('strval', $f['values'])], $merged['filters']),
            'w' => $merged['where'] === null ? '' : json_encode($merged['where'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ], fn ($v) => $v !== [] && $v !== '' && $v !== null));

        return strlen($address) > self::MAX_ADDRESS ? null : $address;
    }
}
