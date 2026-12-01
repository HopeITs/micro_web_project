<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Models\WebAccount;
use App\Services\Reports\Saved\ReportDefinition;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\Field;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Validation\ValidationException;

/**
 * X6.3 R3c: the editor of one table or chart of a report (ReportsPage). It turns the item into a flat "draft" the page binds to, offers
 * only the sources the account may read and, of each, only the fields a report may use (never a sensitive or contact field), and turns
 * the draft back into an item checked against those choices and then by ReportDefinition. Nothing here computes values.
 *
 *   $draft = $editor->draft($item);                 // for the form
 *   $item  = $editor->item($account, $draft);       // ValidationException on anything not allowed
 *
 * Kept as they are unless the user changes what they belong to: the value groups and age bands of a dimension (dropped only when its
 * field changes; bands stay editable, group labels stay editable), the conditions of the data and of each measure (dropped only when the
 * source changes, and the form says so). One row field and one column field: several row fields, and/or conditions and "has / has not"
 * are not offered.
 */
final class ReportItemEditor
{
    public const KINDS = ['table', 'bar', 'hbar', 'pie'];

    public function __construct(private ReportDefinition $definition) {}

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
                $out[$key] = ['label' => $f->label(), 'date' => $f->type === 'date', 'bands' => false, 'options' => $f->hasOptions()];
            }
        }
        foreach ($dataset->bandable() as $key => $f) {
            if (self::usable($f) && ! isset($out[$key])) {
                $out[$key] = ['label' => $f->label(), 'date' => false, 'bands' => true, 'options' => false];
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

    /** Types that may carry a share of the row, the column or the total. */
    public static function percentable(string $type): bool
    {
        return in_array($type, ['count', 'distinct', 'sum', ...ReportSpec::KEY_MEASURES], true);
    }

    // ---------------------------------------------------------------- item <-> draft

    /** @return array<string, mixed> */
    public function draft(array $item): array
    {
        $data = $item['data'];
        $dimension = function (mixed $d): array {
            $d = is_array($d) ? $d : ['field' => (string) ($d ?? '')];

            return [
                'field' => (string) ($d['field'] ?? ''),
                'grain' => (string) ($d['grain'] ?? ''),
                'groups' => array_map(fn ($g) => ['label' => (string) $g['label'], 'values' => $g['values']], (array) ($d['groups'] ?? [])),
                'bands' => array_map(fn ($b) => ['from' => isset($b['from']) ? (string) $b['from'] : '', 'to' => isset($b['to']) ? (string) $b['to'] : '',
                    'label' => (string) ($b['label'] ?? '')], (array) ($d['bands'] ?? [])),
                'empty' => (string) ($d['empty'] ?? ''),
                'lost' => '',
            ];
        };
        $rows = $dimension($data['rows'] ?? null);
        $columns = $dimension($data['columns'] ?? null);

        return [
            'kind' => $item['type'] === 'chart' ? (string) $item['chart'] : 'table',
            'title' => (string) ($item['title'] ?? ''),
            'total' => (bool) ($item['total'] ?? true),
            'percent' => (bool) ($item['percent'] ?? false),
            'source' => (string) $data['source'],
            'rows' => $rows,
            'columns' => $columns,
            'measures' => array_map(fn ($m) => [
                'key' => (string) ($m['key'] ?? ''), 'type' => (string) $m['type'], 'field' => (string) ($m['field'] ?? ''),
                'percent' => (string) ($m['percent'] ?? ''), 'label' => (string) ($m['label'] ?? ''), 'filters' => (array) ($m['filters'] ?? []),
            ], (array) $data['measures']),
            'filters' => (array) ($data['filters'] ?? []),
            'dropped' => false,
            // The dimensions as the item had them: choosing their field again brings back their groups and bands.
            'original' => ['source' => (string) $data['source'], 'rows' => $rows, 'columns' => $columns],
        ];
    }

    /** A new source: its first row field, no columns, a count, and none of the old conditions (they belong to the old source). */
    public function withSource(array $draft, Dataset $dataset): array
    {
        $fields = $this->dimensionFields($dataset);
        $first = isset($fields['state']) && ! $fields['state']['bands'] ? 'state'
            : (string) (array_key_first(array_filter($fields, fn ($f) => ! $f['bands'])) ?? array_key_first($fields));
        $draft['dropped'] = $draft['dropped'] || $draft['filters'] !== [] || array_filter(array_column($draft['measures'], 'filters')) !== [];
        $draft['rows'] = $this->freshDimension($first, $fields[$first] ?? null);
        $draft['columns'] = $this->freshDimension('', null);
        foreach (['rows', 'columns'] as $dimension) {
            $draft[$dimension]['lost'] = self::carried($draft['original'][$dimension] ?? null);
        }
        $draft['measures'] = [['key' => '', 'type' => 'count', 'field' => '', 'percent' => '', 'label' => '', 'filters' => []]];
        $draft['filters'] = [];

        return $draft;
    }

    /** A new field for the rows or the columns: its own grain or starting bands; the old field's groups and bands do not apply. */
    public function withField(array $draft, string $dimension, Dataset $dataset): array
    {
        $key = (string) $draft[$dimension]['field'];
        $original = $draft['original'][$dimension] ?? null;
        if ($original !== null && ($draft['original']['source'] ?? null) === $dataset->key() && $original['field'] === $key) {
            $draft[$dimension] = $original; // the item's own field again: its groups or bands come back

            return $draft;
        }
        $draft[$dimension] = $this->freshDimension($key, $this->dimensionFields($dataset)[$key] ?? null);
        $draft[$dimension]['lost'] = self::carried($original);

        return $draft;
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

        return ['key' => 'm'.$n, 'type' => 'count', 'field' => '', 'percent' => '', 'label' => '', 'filters' => []];
    }

    private function freshDimension(string $key, ?array $field): array
    {
        return [
            'field' => $key,
            'grain' => ($field['date'] ?? false) ? 'year' : '',
            'groups' => [],
            'bands' => ($field['bands'] ?? false) ? [['from' => '', 'to' => '18', 'label' => ''], ['from' => '18', 'to' => '', 'label' => '']] : [],
            'empty' => '',
            'lost' => '',
        ];
    }

    /**
     * The item the draft describes, refused (ValidationException on `draft`) when it uses a source or field the account may not use or
     * is not a valid definition.
     */
    public function item(WebAccount $account, array $draft): array
    {
        $source = (string) ($draft['source'] ?? '');
        $dataset = $this->sources($account)[$source] ?? null;
        if ($dataset === null || ! in_array($draft['kind'] ?? null, self::KINDS, true)) {
            $this->refuse(__('reports_page.edit_not_allowed'));
        }
        $fields = $this->dimensionFields($dataset);
        $rows = $this->dimension($draft['rows'] ?? [], $fields, true);
        $columns = $this->dimension($draft['columns'] ?? [], $fields, false);
        if ($columns !== null && $columns['field'] === $rows['field']) {
            $this->refuse(__('reports_page.edit_same_field'));
        }
        $types = $this->measureTypes($dataset);
        $measureFields = $this->measureFields($dataset);
        $measures = [];
        foreach (array_values((array) ($draft['measures'] ?? [])) as $m) {
            $type = (string) ($m['type'] ?? '');
            $field = (string) ($m['field'] ?? '');
            if (! in_array($type, $types, true) || (in_array($type, ReportSpec::FIELD_MEASURES, true) ? ! isset($measureFields[$field]) : $field !== '')) {
                $this->refuse(__('reports_page.edit_not_allowed'));
            }
            $percent = (string) ($m['percent'] ?? '');
            $measures[] = array_filter([
                'key' => trim((string) ($m['key'] ?? '')),
                'type' => $type,
                'field' => $field,
                'percent' => self::percentable($type) && in_array($percent, ReportSpec::PERCENTS, true) ? $percent : '',
                'label' => trim((string) ($m['label'] ?? '')),
                'filters' => array_values((array) ($m['filters'] ?? [])),
            ], fn ($v) => $v !== '' && $v !== []);
        }
        if ($measures === [] || count($measures) > ReportSpec::MAX_MEASURES) {
            $this->refuse(__('reports_page.edit_measures', ['max' => ReportSpec::MAX_MEASURES]));
        }
        $data = array_filter([
            'source' => $source,
            'rows' => $rows,
            'columns' => $columns,
            'measures' => $measures,
            'filters' => array_values((array) ($draft['filters'] ?? [])),
        ], fn ($v) => $v !== null && $v !== []);
        $title = trim((string) ($draft['title'] ?? ''));
        $item = $draft['kind'] === 'table'
            ? array_filter(['type' => 'table', 'title' => $title, 'data' => $data, 'total' => ($draft['total'] ?? true) ? null : false], fn ($v) => $v !== null && $v !== '')
            : array_filter(['type' => 'chart', 'chart' => $draft['kind'], 'title' => $title, 'data' => $data, 'percent' => ($draft['percent'] ?? false) ? true : null],
                fn ($v) => $v !== null && $v !== '');

        // The engine's own check first, so a refusal names its reason (ReportDefinition only says which part).
        try {
            $errors = ReportDefinition::spec($dataset, $data)->errors($dataset);
        } catch (InvalidQuerySpec $e) {
            $errors = $e->errors();
        }
        if ($errors !== []) {
            $this->refuse(__('reports_page.edit_invalid').' '.$this->reason((string) $errors[0], $data['measures']));
        }
        try {
            $this->definition->validate([['type' => 'page', 'title' => 'x', 'items' => [$item]]]);
        } catch (ValidationException $e) {
            $this->refuse(__('reports_page.edit_invalid').' '.collect($e->errors())->flatten()->first());
        }

        return $item;
    }

    /** @param  array<string, array{label: string, date: bool, bands: bool, options: bool}>  $fields */
    private function dimension(mixed $d, array $fields, bool $required): ?array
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
            $out['groups'] = array_values(array_map(fn ($g) => ['label' => trim((string) $g['label']), 'values' => array_values((array) $g['values'])], $d['groups']));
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
        if (in_array($d['empty'] ?? '', ReportSpec::EMPTY, true)) {
            $out['empty'] = $d['empty'];
        }

        return $out;
    }

    /** An engine error in words the person can act on; an unknown one is shown as it is. */
    private function reason(string $error, array $measures): string
    {
        $measure = fn (string $i) => (string) ($measures[(int) $i]['label'] ?? __('reports_page.edit_measure_n', ['n' => (int) $i + 1]));

        return match (true) {
            preg_match('/^measures\.(\d+): key \[(.+)\] is used twice/', $error, $m) === 1 => __('reports_page.reason_key_twice', ['measure' => $measure($m[1]), 'key' => $m[2]]),
            preg_match('/^measures\.(\d+): key:/', $error, $m) === 1 => __('reports_page.reason_key', ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): a percent does not apply/', $error, $m) === 1 => __('reports_page.reason_percent', ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): this data has no (beneficiary|family)/', $error, $m) === 1 => __('reports_page.reason_no_'.($m[2] === 'family' ? 'family' : 'person'), ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): .*needs a number or money field/', $error, $m) === 1 => __('reports_page.reason_field', ['measure' => $measure($m[1])]),
            preg_match('/^measures\.(\d+): label:/', $error, $m) === 1 => __('reports_page.reason_label', ['measure' => $measure($m[1])]),
            preg_match('/^(rows|columns)\.bands\.(\d+): from must be below to/', $error, $m) === 1 => __('reports_page.reason_band_order', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns)\.bands\.(\d+)\.label:/', $error, $m) === 1 => __('reports_page.reason_band_label', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns)\.groups\.(\d+)\.label: used twice/', $error, $m) === 1 => __('reports_page.reason_group_twice', ['n' => (int) $m[2] + 1]),
            preg_match('/^(rows|columns)\.groups\.(\d+)\.label:/', $error, $m) === 1 => __('reports_page.reason_group_label', ['n' => (int) $m[2] + 1]),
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

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['draft' => $message]);
    }
}
