<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use Illuminate\Support\Facades\Lang;

/**
 * X17.4.2: what a table, chart or cards of a report counts, in one sentence under it: "Number of projects by city, then status. Only:
 * Funding: funded". A definition's fields and values only (never a text condition, a definition holds none); no record is read.
 */
final class ReportItemWords
{
    /** @param  array<string, mixed>  $data  the item's data definition */
    public static function sentence(array $data): string
    {
        $dataset = DatasetRegistry::find((string) ($data['source'] ?? ''))?->keepingHidden();
        if ($dataset === null) {
            return '';
        }
        $comma = app()->isLocale('en') ? ', ' : '، ';
        $label = fn (mixed $d) => (string) $dataset->field((string) (is_array($d) ? ($d['field'] ?? '') : $d))?->label();
        $by = array_values(array_filter(array_map($label, array_filter([$data['rows'] ?? null, ...($data['subrows'] ?? []), $data['columns'] ?? null]))));
        $what = implode($comma, array_unique(array_map(fn (array $m) => self::measure($dataset, $m), $data['measures'] ?? [['type' => 'count']])));
        $text = $by === [] ? $what : __('reports_page.words_by', ['what' => $what, 'by' => implode(__('reports_page.words_then'), $by)]);
        $only = self::conditions($dataset, $data);

        return $text.($only === [] ? '' : '. '.__('reports_page.words_only', ['conditions' => implode($comma, $only)]));
    }

    private static function measure(Dataset $dataset, array $m): string
    {
        if (trim((string) ($m['label'] ?? '')) !== '') {
            return (string) $m['label'];
        }
        if (($m['type'] ?? 'count') === 'count') {
            return Lang::has('pivot.count.'.$dataset->key()) ? __('pivot.count.'.$dataset->key()) : __('reports_page.count_of', ['source' => $dataset->label()]);
        }

        return __('report_builder.measure_'.$m['type']).(($m['field'] ?? null) === null ? '' : ': '.$dataset->field((string) $m['field'])?->label());
    }

    /** @return list<string> each condition that narrows every record counted: "field: values" */
    private static function conditions(Dataset $dataset, array $data): array
    {
        $out = array_map(fn (array $f) => self::one($dataset, $f), $data['filters'] ?? []);
        $where = $data['where'] ?? null;
        $or = $where !== null && ((($where['join'] ?? 'and') === 'or' && count($where['groups']) > 1)
            || array_filter($where['groups'], fn (array $g) => $g['join'] === 'or' && count($g['items']) > 1) !== []);
        if ($or) {
            // "any of": what each one says depends on the others, so only their fields are named.
            $names = array_map(fn (array $f) => (string) $dataset->field($f['field'])?->label(), Conditions::filters($where));
            foreach (Conditions::relations($where) as $key) {
                $names[] = (string) __($dataset->relations()[$key]['label'] ?? '');
            }

            return [...$out, __('reports_page.words_any', ['fields' => implode(__('reports_page.words_or'), array_unique(array_filter($names)))])];
        }
        foreach ($where['groups'] ?? [] as $group) {
            foreach ($group['items'] as $item) {
                $out[] = isset($item['relation'])
                    ? __('reports_page.op_'.$item['op'], ['relation' => __($dataset->relations()[$item['relation']]['label'] ?? '')])
                    : self::one($dataset, $item);
            }
        }

        return array_values(array_filter($out));
    }

    private static function one(Dataset $dataset, array $filter): string
    {
        $field = $dataset->field((string) $filter['field']);
        if ($field === null) {
            return '';
        }
        $values = array_values((array) ($filter['values'] ?? []));
        $options = $field->hasOptions() ? $field->options() : [];
        $names = array_map(fn ($v) => (string) ($options[(string) $v] ?? $v), $values);
        $list = count($names) > 3 ? implode('، ', array_slice($names, 0, 3)).' +'.(count($names) - 3) : implode('، ', $names);
        $said = match ($filter['op']) {
            'in', 'contains' => $list,
            'not_in' => __('hc.filter_not').' '.$list,
            'empty' => __('reports_page.op_empty'),
            'not_empty' => __('reports_page.op_not_empty'),
            'gt' => __('pivot.op_gt').' '.($values[0] ?? ''),
            'lt' => __('pivot.op_lt').' '.($values[0] ?? ''),
            'between' => count($values) === 1 ? __('hc.filter_preset_'.$values[0]) : trim(($values[0] ?? '…').' – '.($values[1] ?? '…')),
            default => $list,
        };

        return $said === $field->label() ? $said : $field->label().': '.$said;
    }
}
