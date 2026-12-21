<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasListBar;
use App\Livewire\Concerns\HasSmartFilters;
use App\Models\Report;
use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\ReportDrill;
use App\Services\Reports\ReportExport;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportTable;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Services\Reports\TableExport;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * M1 (search and reports plan, Dec 2026): «تحليل» — a pivot table like a spreadsheet's for people who do not build reports. A field panel
 * beside the table holds four boxes: Rows (up to 3 fields), Columns (1), Values (up to 8 measures) and Filters; fields are added with "+",
 * removed, reordered and moved between boxes by drag or by buttons (keyboard and phone).
 *
 * Embedded as a tab of a section: <livewire:pivot-workbench :datasets="['search_loans', 'installments']"/>; with no list, every source the
 * account reads (the /analyze page). The numbers are ReportQuery::table()'s (every total computed by the database; money split by
 * currency); this class only holds the choices, checks them and draws them.
 *
 * Rules: every field key the browser sends is checked against the source's own lists (ReportItemEditor: groupable, never sensitive or a
 * contact number) and the whole spec through ReportSpec::validate() before any query; the cities are always the account's own where it
 * holds every view capability of the source (ReportQuery::cityIds), a chosen city only narrows them; the export needs the source's export
 * capability per city (ReportExport); the search words and name / national number filters stay in the component, never in an address.
 * Its filters are not in the address either, so the host page keeps its own.
 */
class PivotWorkbench extends Component
{
    use HasListBar;
    use HasSmartFilters;

    public const MAX_ROW_FIELDS = 1 + ReportSpec::MAX_SUBROWS;

    public const MAX_VALUES = ReportSpec::MAX_MEASURES;

    /** Columns x values shown at most (the rest is counted in the totals and named in a message). */
    public const MAX_CELLS = 60;

    public const BOXES = ['rows', 'columns', 'values', 'filters'];

    /** The filters live in the component only (redeclared without the trait's address binding: the host page has its own `f`). */
    public array $filters = [];

    /** @var list<string> the sources this workbench may show (set once on mount) */
    #[Locked]
    public array $allowed = [];

    public string $source = '';

    /** @var list<array{field: string, grain: ?string}> */
    public array $rowFields = [];

    /** @var array{field: string, grain: ?string}|null */
    public ?array $columnField = null;

    /** @var list<array{type: string, field: ?string, percent: ?string}> */
    public array $values = [];

    /** The measure key ("m1"...) the rows are ordered by; '' = the list's own order. */
    public string $sortBy = '';

    public string $sortDir = 'desc';

    public int $top = 0;

    public bool $showChart = false;

    /** Search box words (can hold a name): component state only. */
    public string $search = '';

    /** @var list<int> the chosen cities; only ever narrows the account's own */
    public array $cities = [];

    public ?string $error = null;

    public string $auditedSignature = '';

    private ?Dataset $datasetInstance = null;

    private ?string $datasetInstanceKey = null;

    // ---------------------------------------------------------------- source, account and the trait hooks

    protected function dataset(): Dataset
    {
        if ($this->datasetInstance === null || $this->datasetInstanceKey !== $this->source) {
            $this->datasetInstance = DatasetRegistry::find($this->source) ?? throw new \LogicException('unknown source');
            $this->datasetInstanceKey = $this->source;
        }

        return $this->datasetInstance;
    }

    private function account(): WebAccount
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return $account;
    }

    /** @return array<string, Dataset> the allowed sources the account reads now */
    private function sources(): array
    {
        $readable = DatasetRegistry::readableBy($this->account());

        return array_intersect_key($readable, array_flip($this->allowed));
    }

    /** @return list<int> the cities the numbers cover: the account's (every view capability of the source), narrowed by the chosen ones */
    private function coveredCities(): array
    {
        $own = app(ReportQuery::class)->cityIds($this->account(), $this->dataset());
        $chosen = array_values(array_intersect($own, array_map('intval', $this->cities)));

        return $chosen === [] ? $own : $chosen;
    }

    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $dataset = $this->dataset();
        $cities = $this->coveredCities();
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $cities === [] ? [0] : $cities);
        $dataset->search($query, $this->search);

        return $this->applySmartFilters($query, $exceptField);
    }

    /** The cities have their own menu. */
    protected function smartFilterHidden(): array
    {
        return ['city'];
    }

    /** The search box only searches here (no ask box). */
    protected function askDataset(): ?string
    {
        return null;
    }

    protected function savedViewKind(): string
    {
        return 'report';
    }

    protected function savedViewShareCapability(): string
    {
        return $this->dataset()->viewCapabilities()[0];
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return DB::table('cities')->whereIn('id', app(ReportQuery::class)->cityIds($this->account(), $this->dataset()))->orderBy('id')
            ->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
    }

    /** A saved analysis keeps its rows, columns and values (field keys and measure names only) besides the filters. */
    protected function savedViewExtra(): array
    {
        return [...array_diff_key($this->spec()->toArray(), ['filters' => 1]),
            'analyze' => ['sort' => $this->sortBy, 'dir' => $this->sortDir, 'top' => $this->top, 'chart' => $this->showChart]];
    }

    protected function restoreViewExtra(array $spec): void
    {
        try {
            $stored = ReportSpec::fromArray($spec);
        } catch (InvalidQuerySpec) {
            $this->error = __('pivot.invalid');

            return;
        }
        $levels = [['field' => $stored->rows, 'grain' => $stored->rowGrain], ...array_map(fn ($d) => ['field' => $d['field'], 'grain' => $d['grain']], $stored->subrows)];
        $this->rowFields = $levels;
        $this->columnField = $stored->columns === null ? null : ['field' => $stored->columns, 'grain' => $stored->columnGrain];
        $this->values = array_map(fn (array $m) => ['type' => $m['type'], 'field' => $m['field'], 'percent' => $m['percent']], $stored->measureList());
        $extra = is_array($spec['analyze'] ?? null) ? $spec['analyze'] : [];
        $this->sortBy = is_string($extra['sort'] ?? null) ? $extra['sort'] : '';
        $this->sortDir = is_string($extra['dir'] ?? null) ? $extra['dir'] : 'desc';
        $this->top = is_int($extra['top'] ?? null) ? $extra['top'] : 0;
        $this->showChart = ($extra['chart'] ?? false) === true;
        $this->settle(true);
    }

    // ---------------------------------------------------------------- mount and consistency

    /** @param  list<string>  $datasets  the sources offered (empty: every one the account reads) */
    public function mount(array $datasets = [], string $source = ''): void
    {
        $readable = DatasetRegistry::readableBy($this->account());
        $keys = $datasets === [] ? array_keys($readable) : array_values(array_filter($datasets, fn ($k) => is_string($k) && isset($readable[$k])));
        abort_if($keys === [], 403);
        $this->allowed = array_values(array_unique($keys));
        $this->source = in_array($source, $this->allowed, true) ? $source : $this->allowed[0];
        $this->defaults();
    }

    /** @return array<string, array{label: string, date: bool}> the fields a row or the column may use (never sensitive, never a contact number) */
    private function dimensions(): array
    {
        return array_filter(app(ReportItemEditor::class)->dimensionFields($this->dataset()), fn (array $f) => ! $f['bands']);
    }

    /** @return list<string> the value types of the source (the share is a count with "% of total") */
    private function valueTypes(): array
    {
        return array_values(array_diff(app(ReportItemEditor::class)->measureTypes($this->dataset()), ['share']));
    }

    /** @return array<string, string> number and money fields a value may read */
    private function valueFields(): array
    {
        return app(ReportItemEditor::class)->measureFields($this->dataset());
    }

    /** A first look that is not empty: by city (several cities) or by status, the count, and the first amount when there is money. */
    private function defaults(): void
    {
        $dims = $this->dimensions();
        $several = count(app(ReportQuery::class)->cityIds($this->account(), $this->dataset())) > 1;
        $row = null;
        foreach ([...($several ? ['city'] : []), 'state', 'status'] as $key) {
            if (isset($dims[$key]) && ! $dims[$key]['date']) {
                $row = $key;
                break;
            }
        }
        $row ??= array_key_first(array_filter($dims, fn ($f) => ! $f['date'])) ?? array_key_first($dims);
        $this->rowFields = $row === null ? [] : [['field' => $row, 'grain' => ($dims[$row]['date'] ?? false) ? 'year' : null]];
        $this->columnField = null;
        $this->values = [['type' => 'count', 'field' => null, 'percent' => null]];
        foreach ($this->valueFields() as $key => $label) {
            if ($this->dataset()->field($key)?->type === 'money') {
                $this->values[] = ['type' => 'sum', 'field' => $key, 'percent' => null];
                break;
            }
        }
        $this->sortBy = '';
        $this->sortDir = 'desc';
        $this->top = 0;
    }

    /**
     * Puts every choice the browser may have changed back inside the rules: an allowed source the account reads, known groupable fields
     * (each once, at most 3 rows and 1 column), known value types and fields, a known order. Returns whether anything was dropped.
     */
    private function settle(bool $say = false): bool
    {
        $sources = $this->sources();
        abort_if($sources === [], 403);
        if (! isset($sources[$this->source])) {
            $this->source = (string) array_key_first($sources);
            $this->datasetInstance = null;
            $this->defaults();
        }
        $dims = $this->dimensions();
        $dropped = false;
        $used = [];
        $grain = function (array $dim, mixed $grain): ?string {
            return $dim['date'] ? (in_array($grain, Dataset::GRAINS, true) ? $grain : 'year') : null;
        };
        $rows = [];
        foreach ($this->rowFields as $item) {
            $key = is_array($item) && is_string($item['field'] ?? null) ? $item['field'] : null;
            if ($key === null || ! isset($dims[$key]) || isset($used[$key]) || count($rows) >= self::MAX_ROW_FIELDS) {
                $dropped = true;

                continue;
            }
            $rows[] = ['field' => $key, 'grain' => $grain($dims[$key], $item['grain'] ?? null)];
            $used[$key] = true;
        }
        $column = null;
        if ($this->columnField !== null) {
            $key = is_string($this->columnField['field'] ?? null) ? $this->columnField['field'] : null;
            if ($key === null || ! isset($dims[$key]) || isset($used[$key])) {
                $dropped = true;
            } else {
                $column = ['field' => $key, 'grain' => $grain($dims[$key], $this->columnField['grain'] ?? null)];
            }
        }
        $types = $this->valueTypes();
        $fields = $this->valueFields();
        $values = [];
        foreach ($this->values as $item) {
            $type = is_array($item) && is_string($item['type'] ?? null) ? $item['type'] : null;
            $field = is_array($item) && is_string($item['field'] ?? null) ? $item['field'] : null;
            $needsField = in_array($type, ReportSpec::FIELD_MEASURES, true);
            if (! in_array($type, $types, true) || ($needsField && ! isset($fields[$field])) || count($values) >= self::MAX_VALUES) {
                $dropped = true;

                continue;
            }
            $percent = $item['percent'] ?? null;
            $percent = in_array($percent, ReportSpec::PERCENTS, true) && ReportItemEditor::percentable($type) ? $percent : null;
            $values[] = ['type' => $type, 'field' => $needsField ? $field : null, 'percent' => $percent];
        }
        $this->rowFields = $rows;
        $this->columnField = $column;
        $this->values = $values;
        if ($rows === [] || $values === []) {
            $keep = [$rows, $values];
            $this->defaults();
            $this->rowFields = $rows === [] ? $this->rowFields : $keep[0];
            $this->values = $values === [] ? $this->values : $keep[1];
            if ($this->columnField === null && $column !== null && ! in_array($column['field'], array_column($this->rowFields, 'field'), true)) {
                $this->columnField = $column;
            }
        }
        if (! in_array($this->sortBy, array_keys($this->measureKeys()), true)) {
            $this->sortBy = '';
        }
        $this->sortDir = in_array($this->sortDir, ReportTable::DIRECTIONS, true) ? $this->sortDir : 'desc';
        $this->top = in_array($this->top, ReportResult::TOPS, true) ? $this->top : 0;
        $own = app(ReportQuery::class)->cityIds($this->account(), $this->dataset());
        $this->cities = array_values(array_intersect($own, array_map('intval', array_filter($this->cities, 'is_numeric'))));
        if ($dropped && $say) {
            $this->error = __('pivot.field_refused');
        }

        return $dropped;
    }

    /** @return array<string, int> measure key => position in values */
    private function measureKeys(): array
    {
        $out = [];
        foreach (array_keys($this->values) as $i) {
            $out['m'.($i + 1)] = $i;
        }

        return $out;
    }

    /**
     * The choices as a ReportSpec, checked by ReportSpec::validate() for this source.
     *
     * @throws InvalidQuerySpec
     */
    private function spec(): ReportSpec
    {
        $dim = fn (array $d) => array_filter(['field' => $d['field'], 'grain' => $d['grain']]);
        $measures = [];
        foreach (array_values($this->values) as $i => $v) {
            $measures[] = array_filter(['key' => 'm'.($i + 1), 'type' => $v['type'], 'field' => $v['field'], 'percent' => $v['percent']]);
        }

        return ReportSpec::fromArray([
            'rows' => isset($this->rowFields[0]) ? $dim($this->rowFields[0]) : null,
            'subrows' => array_map($dim, array_slice($this->rowFields, 1)),
            'columns' => $this->columnField === null ? null : $dim($this->columnField),
            'measures' => $measures,
            'filters' => $this->querySpec()->filters,
        ])->validate($this->dataset());
    }

    // ---------------------------------------------------------------- the panel

    public function setSource(string $key): void
    {
        if (! in_array($key, $this->allowed, true) || ! isset($this->sources()[$key]) || $key === $this->source) {
            return;
        }
        $this->source = $key;
        $this->datasetInstance = null;
        $this->cities = [];
        $this->search = '';
        $this->error = null;
        $this->filters = $this->textFilters = [];
        $this->editingFilter = null;
        $this->activeViewId = null;
        $this->viewNotice = null;
        $this->showChart = false;
        $this->defaults();
        $this->applyDefaultView();
    }

    /** "+" of a box (or a field dropped from the list): rows and columns take a groupable field, values a value type (and field). */
    public function addField(string $box, string $key, string $type = ''): void
    {
        $this->settle();
        $this->error = null;
        if ($box === 'values') {
            $this->addValue($type !== '' ? $type : 'sum', $key);

            return;
        }
        $dims = $this->dimensions();
        if (! in_array($box, ['rows', 'columns'], true) || ! isset($dims[$key])) {
            $this->error = __('pivot.field_refused');

            return;
        }
        $item = ['field' => $key, 'grain' => $dims[$key]['date'] ? 'year' : null];
        $this->takeOut($key);
        if ($box === 'rows') {
            if (count($this->rowFields) >= self::MAX_ROW_FIELDS) {
                $this->error = __('pivot.rows_full', ['max' => self::MAX_ROW_FIELDS]);
                $this->settle();

                return;
            }
            $this->rowFields[] = $item;
        } else {
            if ($this->columnField !== null && count($this->rowFields) < self::MAX_ROW_FIELDS) {
                $this->rowFields[] = $this->columnField; // the old column is kept as a row rather than lost
            }
            $this->columnField = $item;
        }
        $this->settle();
    }

    /** A value: a type of the source, with a number or money field for sum, average, smallest and largest. */
    public function addValue(string $type, string $field = ''): void
    {
        $this->settle();
        $this->error = null;
        $needsField = in_array($type, ReportSpec::FIELD_MEASURES, true);
        if (! in_array($type, $this->valueTypes(), true) || ($needsField && ! isset($this->valueFields()[$field]))) {
            $this->error = __('pivot.field_refused');

            return;
        }
        if (count($this->values) >= self::MAX_VALUES) {
            $this->error = __('pivot.values_full', ['max' => self::MAX_VALUES]);

            return;
        }
        $this->values[] = ['type' => $type, 'field' => $needsField ? $field : null, 'percent' => null];
    }

    /** A value's place among the values (the arrow buttons of its chip). */
    public function moveValue(int $index, int $step): void
    {
        $this->moveField('values', $index, 'values', $index + ($step < 0 ? -1 : 1));
    }

    /** A row field's place among the rows (the arrow buttons of its chip). */
    public function moveRow(int $index, int $step): void
    {
        $this->moveField('rows', $index, 'rows', $index + ($step < 0 ? -1 : 1));
    }

    public function removeField(string $box, int $index): void
    {
        $this->settle();
        $this->error = null;
        if ($box === 'rows' && isset($this->rowFields[$index])) {
            array_splice($this->rowFields, $index, 1);
        } elseif ($box === 'columns') {
            $this->columnField = null;
        } elseif ($box === 'values' && isset($this->values[$index]) && count($this->values) > 1) {
            array_splice($this->values, $index, 1);
            $this->sortBy = '';
        }
        $this->settle();
    }

    /**
     * Drag and the move buttons: an item of rows / columns / values to a place in the same box, or a row or column field to the other box
     * (rows hold three at most: a full rows box refuses). Values only move among values.
     */
    public function moveField(string $from, int $index, string $to, int $position): void
    {
        $this->settle();
        $this->error = null;
        if ($from === 'values' || $to === 'values') {
            if ($from !== $to || ! isset($this->values[$index])) {
                return;
            }
            $item = array_splice($this->values, $index, 1);
            array_splice($this->values, max(0, min($position, count($this->values))), 0, $item);
            $this->sortBy = '';

            return;
        }
        $item = match ($from) {
            'rows' => $this->rowFields[$index] ?? null,
            'columns' => $this->columnField,
            default => null,
        };
        if ($item === null || ! in_array($to, ['rows', 'columns'], true)) {
            return;
        }
        if ($to === 'rows' && $from === 'columns' && count($this->rowFields) >= self::MAX_ROW_FIELDS) {
            $this->error = __('pivot.rows_full', ['max' => self::MAX_ROW_FIELDS]);

            return;
        }
        if ($from === 'rows') {
            array_splice($this->rowFields, $index, 1);
        } else {
            $this->columnField = null;
        }
        if ($to === 'rows') {
            array_splice($this->rowFields, max(0, min($position, count($this->rowFields))), 0, [$item]);
        } else {
            if ($this->columnField !== null) {
                $this->rowFields[] = $this->columnField; // swap: the old column goes to the rows
            }
            $this->columnField = $item;
        }
        $this->settle();
    }

    public function setGrain(string $box, int $index, string $grain): void
    {
        if (! in_array($grain, Dataset::GRAINS, true)) {
            return;
        }
        if ($box === 'rows' && isset($this->rowFields[$index])) {
            $this->rowFields[$index]['grain'] = $grain;
        } elseif ($box === 'columns' && $this->columnField !== null) {
            $this->columnField['grain'] = $grain;
        }
        $this->settle();
    }

    /** Another calculation for a value: among the field types when it reads a field, else among the counts. */
    public function setValueType(int $index, string $type): void
    {
        $this->settle();
        if (! isset($this->values[$index]) || ! in_array($type, $this->valueTypes(), true)) {
            return;
        }
        $hasField = $this->values[$index]['field'] !== null;
        if ($hasField !== in_array($type, ReportSpec::FIELD_MEASURES, true)) {
            return;
        }
        $this->values[$index]['type'] = $type;
        $this->settle();
    }

    public function setValuePercent(int $index, string $percent = ''): void
    {
        $this->settle();
        if (isset($this->values[$index])) {
            $this->values[$index]['percent'] = $percent === '' ? null : $percent;
            $this->settle();
        }
    }

    public function setSort(string $by = '', string $dir = 'desc'): void
    {
        $this->sortBy = $by;
        $this->sortDir = $dir;
        $this->settle();
    }

    public function setTop(int $top): void
    {
        $this->top = $top;
        $this->settle();
    }

    public function toggleChart(): void
    {
        $this->showChart = ! $this->showChart;
    }

    public function resetAnalysis(): void
    {
        $this->clearFilters();
        $this->defaults();
        $this->showChart = false;
        $this->activeViewId = null;
    }

    public function toggleCity(int $id): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($id, $chosen, true) ? array_values(array_diff($chosen, [$id])) : [...$chosen, $id];
        $this->settle();
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search', 'askNote', 'error']);
        $this->clearSmartFilters();
    }

    public function updated(string $property): void
    {
        if ($property !== 'search') {
            $this->settle(true);
        }
    }

    /** A field taken out of rows and columns (before it is put somewhere else). */
    private function takeOut(string $key): void
    {
        $this->rowFields = array_values(array_filter($this->rowFields, fn ($r) => ($r['field'] ?? null) !== $key));
        if (($this->columnField['field'] ?? null) === $key) {
            $this->columnField = null;
        }
    }

    // ---------------------------------------------------------------- the numbers

    private function table(?ReportSpec $spec = null, array $extraCapabilities = []): ReportTable
    {
        $spec ??= $this->spec();
        $chosen = array_values(array_intersect(app(ReportQuery::class)->cityIds($this->account(), $this->dataset()), $this->cities));

        return app(ReportQuery::class)->table($this->account(), $this->dataset(), $spec, $extraCapabilities, $this->search, $chosen === [] ? null : $chosen)
            ->sorted($this->sortBy === '' ? null : $this->sortBy, $this->sortDir, $this->top);
    }

    /**
     * A number of the table: the data page lists its records, with this analysis's filters and the number's row values, column value and
     * currency (keys and ids in the address; the search words and name filters through the session, as the data page's own handoff).
     */
    public function drill(?string $row = null, ?string $col = null, ?string $currency = null): void
    {
        $this->settle();
        $dataset = $this->dataset();
        $add = [];
        try {
            if ($row !== null) {
                $parts = explode(ReportTable::SEPARATOR, $row);
                if (count($parts) > count($this->rowFields)) {
                    return;
                }
                foreach ($parts as $i => $part) {
                    $add[$this->rowFields[$i]['field']] = ReportDrill::constraint($dataset, $this->rowFields[$i]['field'], $this->rowFields[$i]['grain'], $part);
                }
            }
            if ($col !== null && $this->columnField !== null) {
                $add[$this->columnField['field']] = ReportDrill::constraint($dataset, $this->columnField['field'], $this->columnField['grain'], $col);
            }
        } catch (Throwable) {
            return; // a malformed date key from a tampered request
        }
        if ($currency !== null && $dataset->currencyField() !== null) {
            $add[$dataset->currencyField()] = ['op' => 'in', 'values' => [$currency]];
        }
        $filters = $this->sanitizeFilters($this->filters, false);
        if ($this->cities !== [] && isset($dataset->filterable()['city'])) {
            $filters['city'] = ['op' => 'in', 'values' => array_map('strval', $this->cities)];
        }
        foreach ($add as $key => $filter) {
            $field = $dataset->field($key);
            if ($field === null || $field->type === 'text' || $field->sensitive
                || QuerySpec::filterErrors($dataset, ['field' => $key, 'op' => $filter['op'], 'values' => $filter['values']]) !== []) {
                return;
            }
            $filters[$key] = ['op' => $filter['op'], 'values' => array_map('strval', $filter['values'])];
        }
        // Loans and instalments stay in their own section: the cell's rows open in its list (the city menu is that list's own setting).
        // Typed search words travel only through the data page's session handoff, so with words the data page lists the rows.
        $list = ['search_loans' => ['finance.loans', []], 'installments' => ['finance.payments', ['view' => 'all']]][$this->source] ?? null;
        if ($list !== null && trim($this->search) === '' && $this->sanitizeFilters($this->textFilters, true) === []
            && ($filters['city']['op'] ?? 'in') === 'in') {
            $cities = array_map('intval', $filters['city']['values'] ?? []);
            unset($filters['city']);
            $this->redirect(route($list[0], array_filter(['locale' => app()->getLocale()] + $list[1] + ['cities' => $cities, 'f' => $filters], fn ($v) => $v !== [])));

            return;
        }
        $query = ['locale' => app()->getLocale(), 'ds' => $this->source, 'f' => $filters];
        $private = ['source' => $this->source, 'search' => trim($this->search), 'textFilters' => $this->sanitizeFilters($this->textFilters, true)];
        if ($private['search'] !== '' || $private['textFilters'] !== []) {
            $token = Str::random(16);
            $kept = session(ExplorePage::HANDOFF_KEY, []);
            $kept = is_array($kept) ? $kept : [];
            $kept[$token] = $private;
            session([ExplorePage::HANDOFF_KEY => array_slice($kept, -ExplorePage::HANDOFF_KEEP, null, true)]);
            $query['h'] = $token;
        }
        $this->redirect(route('explore.index', array_filter($query, fn ($v) => $v !== [])));
    }

    public function canExport(): bool
    {
        return app(ReportExport::class)->allowed($this->account(), $this->source);
    }

    /** Excel / CSV of what is shown, through the report export's single-use token (rechecks the export capability per city, audits). */
    public function exportPivot(string $format = 'xlsx'): void
    {
        abort_unless(in_array($format, TableExport::FORMATS, true), 422);
        $account = $this->account();
        $this->settle();
        abort_unless($this->canExport(), 403);
        try {
            $spec = $this->spec();
        } catch (InvalidQuerySpec) {
            abort(422);
        }
        $token = Str::random(40);
        Cache::put(ReportExport::TOKEN_PREFIX.$token, [
            'account' => $account->id, 'format' => $format, 'dataset' => $this->source, 'spec' => $spec->toArray(), 'search' => $this->search,
            'kind' => 'table', 'cities' => array_map('intval', $this->cities), 'sort' => ['by' => $this->sortBy, 'dir' => $this->sortDir, 'top' => $this->top],
        ], now()->addMinutes(5));
        $this->redirect(route('reports.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    /**
     * "Add to a report": this analysis as a table page of a new report or at the end of one of the person's own reports (the data page's
     * mechanism and session key). Definition only: the search words, the cities and name / national number / mobile filters never go.
     */
    public function addToReport(int|string|null $id = null): void
    {
        $account = $this->account();
        abort_unless(app(ReportStore::class)->allowed($account), 403);
        $target = null;
        if ($id !== null && $id !== '') {
            abort_unless(is_int($id) || preg_match('/\A\d{1,9}\z/', $id) === 1, 404);
            $target = Report::query()->where('account_id', $account->id)->find((int) $id, ['id']);
            abort_if($target === null, 403);
        }
        $this->settle();
        $dataset = $this->dataset();
        $notes = $this->cities !== [] ? [__('reports_page.question_city')] : [];
        $filters = [];
        foreach ($this->querySpec()->filters as $filter) {
            $field = $dataset->field($filter['field']);
            if ($field === null || $field->key === 'city' || $field->type === 'text' || $field->sensitive || $field->contact) {
                $notes[] = __('reports_page.question_dropped');

                continue;
            }
            $filters[] = $filter;
        }
        if (trim($this->search) !== '') {
            $notes[] = __('reports_page.question_dropped');
        }
        $dim = fn (array $d) => array_filter(['field' => $d['field'], 'grain' => $d['grain']]);
        $label = fn (string $key) => $dataset->field($key)?->label() ?? $key;
        $first = $this->values[0];
        $measure = __('report_builder.measure_'.$first['type']).($first['field'] !== null ? ' · '.$label($first['field']) : '');
        $title = mb_substr(__('reports_page.question_title', ['measure' => $measure, 'rows' => $label($this->rowFields[0]['field'])])
            .($this->columnField !== null ? ' · '.$label($this->columnField['field']) : ''), 0, ReportDefinition::MAX_TITLE);
        $measures = [];
        foreach ($this->values as $i => $v) {
            $measures[] = array_filter(['key' => 'm'.($i + 1), 'type' => $v['type'], 'field' => $v['field'], 'percent' => $v['percent']]);
        }
        $item = ['type' => 'table', 'title' => $title, 'data' => array_filter([
            'source' => $this->source,
            'rows' => $dim($this->rowFields[0]),
            'subrows' => count($this->rowFields) > 1 ? array_map($dim, array_slice($this->rowFields, 1)) : null,
            'columns' => $this->columnField === null ? null : $dim($this->columnField),
            'measures' => $measures,
            'filters' => $filters === [] ? null : $filters,
        ], fn ($v) => $v !== null)];
        try {
            app(ReportDefinition::class)->validate([['type' => 'page', 'title' => $dataset->label(), 'items' => [$item]]]);
        } catch (ValidationException) {
            $this->error = __('data.summary_not_addable');

            return;
        }
        $token = Str::random(16);
        $kept = session(ExplorePage::DOCUMENT_KEY, []);
        $kept = is_array($kept) ? $kept : [];
        $kept[$token] = ['item' => $item, 'notes' => array_values(array_unique($notes)), 'report' => $target?->id,
            'page_title' => mb_substr($dataset->label(), 0, ReportDefinition::MAX_TITLE)];
        session([ExplorePage::DOCUMENT_KEY => array_slice($kept, -ExplorePage::HANDOFF_KEEP, null, true)]);
        session()->forget(ExplorePage::TARGET_KEY);
        $this->redirect(route('reports.documents', ['locale' => app()->getLocale(), 'add' => $token, ...($target === null ? [] : ['r' => $target->id])]));
    }

    /** Audited once per distinct source, fields and values (never values typed by the person), as the summary audits its views. */
    private function audit(ReportSpec $spec): void
    {
        $measures = implode('.', array_map(fn (array $m) => $m['type'].($m['field'] !== null ? '-'.$m['field'] : ''), $spec->measureList()));
        $signature = implode('|', [$this->source, implode(',', array_column($this->rowFields, 'field')), $this->columnField['field'] ?? '', $measures, implode(',', $spec->fieldKeys())]);
        if ($signature === $this->auditedSignature) {
            return;
        }
        $this->auditedSignature = $signature;
        app(AccountAuditTrail::class)->record($this->account()->id, 'reports.statistics', 'succeeded', decision: mb_substr(implode('/', array_filter([
            'analyze', 'ds:'.$this->source, 'rows:'.implode('.', array_column($this->rowFields, 'field')),
            $this->columnField !== null ? 'cols:'.$this->columnField['field'] : null, 'm:'.$measures, 'fields:'.implode('.', $spec->fieldKeys()),
        ])), 0, 1024));
    }

    public function render(): View
    {
        $this->settle();
        $dataset = $this->dataset();
        try {
            $spec = $this->spec();
        } catch (InvalidQuerySpec) {
            $this->error = __('pivot.invalid');
            $this->defaults();
            $spec = $this->spec();
        }
        $table = $this->table($spec);
        $this->audit($spec);

        $maxCols = max(1, intdiv(self::MAX_CELLS, max(1, count($this->values))));
        $slices = [];
        foreach (array_keys($table->slices) as $i) {
            $pivot = $table->pivot($i);
            if (count($pivot['cols']) > $maxCols) {
                $pivot['cols'] = array_slice($pivot['cols'], 0, $maxCols);
                $pivot['truncated'] = true;
            }
            $slices[] = $pivot;
        }
        $chartMeasure = $this->sortBy !== '' ? $this->sortBy : 'm1';
        $dims = $this->dimensions();
        $listBar = $this->listBar((int) $this->filteredQuery()->toBase()->reorder()->count());
        $listBar['filter_bar']['views'] = null; // the saved analyses have their own row
        $types = $this->valueTypes();

        return view('livewire.pivot-workbench', [
            'dataset' => $dataset,
            'sources' => array_map(fn (Dataset $d) => $d->label(), $this->sources()),
            'dims' => $dims,
            'valueFields' => $this->valueFields(),
            'countTypes' => array_values(array_diff($types, ReportSpec::FIELD_MEASURES)),
            'fieldTypes' => array_values(array_intersect($types, ReportSpec::FIELD_MEASURES)),
            'table' => $table,
            'slices' => $slices,
            'levels' => array_map(fn (array $r) => $dims[$r['field']]['label'] ?? $r['field'], $this->rowFields),
            'charts' => $this->showChart ? array_map(fn ($i) => $table->chart($i, $chartMeasure), array_keys($table->slices)) : [],
            'chartMeasure' => $chartMeasure,
            'maxCols' => $maxCols,
            'listBar' => $listBar,
            'filterBar' => $this->filterBar(),
            'canExport' => $this->canExport(),
            'reportMenu' => ExplorePage::reportMenuFor($this->account()),
            'percentable' => array_map(fn ($t) => ReportItemEditor::percentable($t), array_combine($types, $types)),
        ]);
    }
}
