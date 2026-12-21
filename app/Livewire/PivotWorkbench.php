<?php

namespace App\Livewire;

use App\Livewire\Concerns\AddsToBasket;
use App\Livewire\Concerns\HasListBar;
use App\Livewire\Concerns\HasSmartFilters;
use App\Models\Report;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Ask\AskService;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\ReportDrill;
use App\Services\Reports\ReportExport;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportTable;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Services\Reports\TableExport;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ExplorePresets;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use App\Support\Datasets\SearchTerms;
use App\Support\Sections;
use App\Support\SmartSearch;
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
 * W4: the «جدول» and «رسم» modes of «البحث الذكي» (/analyze, every source the account reads; App\Support\SmartSearch). Its head (one box,
 * chips, cities, view switch, saved views, the one download) is shared with the records (ExplorePage); sections link here with `?ds=`. The numbers are ReportQuery::table()'s (every total computed by the database; money split by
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
    use AddsToBasket;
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

    /** W1: how the chart draws: bars, lying bars, a pie or a line. */
    public string $chartType = 'bar';

    public const CHART_TYPES = ['bar', 'hbar', 'pie', 'line'];

    /**
     * W1: the AND / OR conditions as the panel edits them (ReportItemEditor's draft shape: subject = field key or "@relation"); only the
     * complete, allowed ones reach the spec as its "where" (whereTree()).
     *
     * @var array{join: string, groups: list<array{join: string, items: list<array{subject: string, op: string, values: list<string>, from: string, to: string}>}>}
     */
    public array $conditions = ['join' => 'and', 'groups' => []];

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
            'analyze' => ['sort' => $this->sortBy, 'dir' => $this->sortDir, 'top' => $this->top, 'chart' => $this->showChart, 'chart_type' => $this->chartType]];
    }

    /** A view's filters; its `city` filter (a view saved on the records) becomes the city menu's choice. */
    protected function loadViewFilters(array $filters): void
    {
        $this->filters = $filters;
        $this->cities = [];
        $this->cityFilterToCities();
    }

    /** A stored dimension (field, grain and its groups, bands and "not set" choice) as the panel holds it. */
    private static function storedDimension(string $field, ?string $grain, array $options): array
    {
        return array_filter([
            'field' => $field, 'grain' => $grain,
            'groups' => array_values((array) ($options['groups'] ?? [])), 'bands' => array_values((array) ($options['bands'] ?? [])),
            'empty' => ($options['empty'] ?? null) === 'exclude' ? 'exclude' : null,
        ], fn ($v, $k) => in_array($k, ['field', 'grain'], true) || ($v !== null && $v !== []), ARRAY_FILTER_USE_BOTH);
    }

    protected function restoreViewExtra(array $spec): void
    {
        try {
            $stored = ReportSpec::fromArray($spec);
        } catch (InvalidQuerySpec) {
            $this->error = __('pivot.invalid');

            return;
        }
        $levels = [self::storedDimension($stored->rows, $stored->rowGrain, $stored->rowOptions),
            ...array_map(fn ($d) => self::storedDimension($d['field'], $d['grain'], $d['options']), $stored->subrows)];
        $this->rowFields = $levels;
        $this->columnField = $stored->columns === null ? null : self::storedDimension($stored->columns, $stored->columnGrain, $stored->columnOptions);
        $this->values = array_map(fn (array $m) => ['type' => $m['type'], 'field' => $m['field'], 'percent' => $m['percent']], $stored->measureList());
        $this->conditions = ReportItemEditor::treeDraft($stored->where);
        $extra = is_array($spec['analyze'] ?? null) ? $spec['analyze'] : [];
        $this->sortBy = is_string($extra['sort'] ?? null) ? $extra['sort'] : '';
        $this->sortDir = is_string($extra['dir'] ?? null) ? $extra['dir'] : 'desc';
        $this->top = is_int($extra['top'] ?? null) ? $extra['top'] : 0;
        $this->showChart = ($extra['chart'] ?? false) === true || ($extra === [] && ($spec['explore_view'] ?? null) === 'chart');
        $this->chartType = in_array($extra['chart_type'] ?? null, self::CHART_TYPES, true) ? $extra['chart_type'] : 'bar';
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
        $source = $source !== '' ? $source : (is_string(request()->query('ds')) ? request()->query('ds') : '');
        $this->source = in_array($source, $this->allowed, true) ? $source : $this->allowed[0];
        $this->defaults();
    }

    /**
     * W4 (Smart search): replaces the trait's mount hook (it runs after mount()). What the address asks for: a saved view (`view`: its own
     * source, applied here so the account's default view never overrides it; a list opens in the records), a ready view (`preset`), or
     * the state the records list or an old summary address hands over (`f`, `h`, `cities`, `rows`/`pc`/`m`, `v=chart`). Without any of
     * them, the account's default analysis. Keys and ids only come through the address; the search words come through the session token.
     */
    public function mountHasSmartFilters(): void
    {
        $query = request()->query();
        $viewId = is_numeric($query['view'] ?? null) ? (int) $query['view'] : 0;
        if ($viewId > 0 && $this->openSavedView($viewId)) {
            return;
        }
        if (! $this->takeIncoming($query)) {
            $this->applyDefaultView();
        }
    }

    /** A saved view the account may open (its own or a shared one) of a source it reads; a list goes to the records. */
    private function openSavedView(int $id): bool
    {
        $account = $this->account();
        $view = SavedView::query()->whereKey($id)->whereIn('kind', SavedView::KINDS)
            ->where(fn ($q) => $q->where('account_id', $account->id)->orWhere('is_shared', true))->first();
        if ($view === null || ! in_array($view->dataset, $this->allowed, true) || ! isset($this->sources()[$view->dataset])) {
            return false;
        }
        if (SmartSearch::viewMode($view) === 'records') {
            $this->redirect(route('explore.index', ['locale' => app()->getLocale(), 'ds' => $view->dataset, 's' => Sections::sectionForSource($view->dataset), 'view' => $view->id]));

            return true;
        }
        $this->source = $view->dataset;
        $this->datasetInstance = null;
        $this->defaults();
        $this->applyView($view->id);

        return true;
    }

    /** @return bool whether the address asked for anything (then the default view is not applied) */
    private function takeIncoming(array $query): bool
    {
        $asked = false;
        $token = $query['h'] ?? '';
        if (is_string($token) && preg_match('/\A[A-Za-z0-9]{16}\z/', $token) === 1) {
            $state = session(ExplorePage::HANDOFF_KEY, [])[$token] ?? null;
            if (is_array($state) && ($state['source'] ?? null) === $this->source) {
                if (is_array($state['pivot'] ?? null)) {
                    $this->restoreViewExtra($state['pivot']);
                    $this->error = null;
                }
                $this->search = mb_substr((string) ($state['search'] ?? ''), 0, 1000);
                $this->textFilters = $this->sanitizeFilters(is_array($state['textFilters'] ?? null) ? $state['textFilters'] : [], true);
                $asked = true;
            }
        }
        $preset = is_string($query['preset'] ?? null) ? ExplorePresets::find($this->source, $query['preset']) : null;
        if ($preset !== null) {
            $this->useLayout($preset['rows'], $preset['rowGrain'], $preset['columns'], $preset['columnGrain'], $preset['measure'], $preset['measureField'], $preset['view'] === 'chart', $preset['chart']);
            $this->putChecked($preset['filters']);
            $asked = true;
        } elseif (is_string($query['rows'] ?? null) && $query['rows'] !== '') {
            // An old address of the quick summary (or a pivot of the records): its one row, column and measure.
            $text = fn (string $key) => is_string($query[$key] ?? null) ? $query[$key] : '';
            $this->useLayout($text('rows'), $text('rg'), $text('pc'), $text('cg'), $text('m') ?: 'count', $text('mf'), ($query['v'] ?? null) === 'chart', $text('chart'));
            $asked = true;
        } elseif (($query['v'] ?? null) === 'chart') {
            $this->showChart = true;
            $asked = true;
        }
        if (is_array($query['f'] ?? null)) {
            $filters = $this->sanitizeFilters($query['f'], false);
            $asked = $asked || $filters !== [];
            $this->filters = [...$this->filters, ...$filters];
        }
        if (is_array($query['cities'] ?? null)) {
            $this->cities = array_values(array_map('intval', array_filter($query['cities'], 'is_numeric')));
            $asked = $asked || $this->cities !== [];
        }
        $this->cityFilterToCities();
        $this->settle();

        return $asked;
    }

    /** One row, column and measure (a ready view, an old summary address or a question) as the panel's rows, column and values. */
    private function useLayout(string $rows, string $rowGrain, string $columns, string $columnGrain, string $measure, string $measureField, bool $chart, string $chartKind): void
    {
        if ($rows === '') {
            return;
        }
        $value = $measure === 'share' ? ['type' => 'count', 'percent' => 'total'] : array_filter(['type' => $measure === '' ? 'count' : $measure, 'field' => $measureField === '' ? null : $measureField]);
        $this->restoreViewExtra(array_filter([
            'rows' => array_filter(['field' => $rows, 'grain' => $rowGrain === '' ? null : $rowGrain]),
            'columns' => $columns === '' ? null : array_filter(['field' => $columns, 'grain' => $columnGrain === '' ? null : $columnGrain]),
            'measures' => [['key' => 'm1', ...$value]],
            'analyze' => ['chart' => $chart, 'chart_type' => match ($chartKind) {
                'pie', 'doughnut' => 'pie', 'line' => 'line', default => 'bar'
            }],
        ], fn ($v) => $v !== null));
        if ($this->error === __('pivot.invalid')) {
            $this->error = null;
            $this->defaults();
        }
    }

    /** Filters that are already QuerySpec filters (a ready view, a question): checked again; a city goes to the city menu. */
    private function putChecked(array $list): void
    {
        $dataset = $this->dataset();
        foreach ($list as $filter) {
            $field = is_array($filter) && is_string($filter['field'] ?? null) ? $dataset->field($filter['field']) : null;
            if ($field === null || QuerySpec::filterErrors($dataset, $filter) !== []) {
                continue;
            }
            $value = ['op' => (string) $filter['op'], 'values' => array_values((array) $filter['values'])];
            if ($field->type === 'text' || $field->sensitive) {
                $this->textFilters[$field->key] = $value;
            } else {
                $this->filters[$field->key] = $value;
            }
        }
        $this->cityFilterToCities();
    }

    /** A `city` filter (from the records, a question or an address) becomes the city menu's choice: the cities have their own control here. */
    private function cityFilterToCities(): void
    {
        $city = $this->filters['city'] ?? null;
        unset($this->filters['city']);
        if (is_array($city) && ($city['op'] ?? null) === 'in') {
            $this->cities = array_values(array_unique([...array_map('intval', $this->cities), ...array_map('intval', array_filter((array) $city['values'], 'is_numeric'))]));
        }
    }

    // ---------------------------------------------------------------- W4: the head (one box, the view switch)

    /**
     * The one box: the words read by the ask parser (every source). What it understands is added as chips (filters, the city menu,
     * project numbers as the search) and a grouping it names fills the rows, column and value; words it cannot read are named under
     * the box. When it understands nothing, the words are a plain search (a chip too).
     */
    public function askWords(string $text = ''): void
    {
        $this->settle();
        $this->askNote = '';
        $this->error = null;
        $text = trim(mb_substr($text, 0, AskService::MAX_LENGTH));
        if ($text === '') {
            return;
        }
        $result = app(AskService::class)->parse($this->account(), $this->source, $text);
        if ($result === null) {
            return;
        }
        if ($result->isEmpty()) {
            $this->search = $text;

            return;
        }
        try {
            $checked = QuerySpec::fromArray(['filters' => $result->filters])->validate($this->dataset());
        } catch (InvalidQuerySpec) {
            $this->error = __('explore.ask_invalid');

            return;
        }
        $this->putChecked($checked->filters);
        $terms = array_filter(SearchTerms::split($result->search), fn ($t) => preg_match('/\d{10,}/', $t) !== 1);
        if ($terms !== []) {
            $this->search = implode(', ', $terms);
        }
        if ($result->report !== null) {
            $part = fn (mixed $v, string $key) => is_array($v) ? (string) ($v[$key] ?? '') : ($key === 'field' ? (string) $v : '');
            $measure = $result->report['measure'] ?? 'count';
            [$type, $field] = is_array($measure) ? [(string) ($measure['type'] ?? 'count'), (string) ($measure['field'] ?? '')]
                : [...explode(':', (string) $measure, 2), ''];
            $this->useLayout($part($result->report['rows'] ?? '', 'field'), $part($result->report['rows'] ?? '', 'grain'),
                $part($result->report['columns'] ?? '', 'field'), $part($result->report['columns'] ?? '', 'grain'), $type, $field, $this->showChart, $this->chartType);
        }
        if ($result->unknown !== []) {
            $this->askNote = __('ask.not_understood').' '.implode(app()->isLocale('en') ? ', ' : '، ', $result->unknown);
        }
        $this->activeViewId = null;
        $this->settle(true);
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->askNote = '';
    }

    /** The view switch: «جدول» and «رسم» are this workbench; «سجلات» lists the same rows (source, filters, search, cities) on the records. */
    public function setMode(string $mode): void
    {
        match ($mode) {
            'table' => $this->showChart = false,
            'chart' => $this->showChart = true,
            'records' => $this->toRecords(),
            default => null,
        };
    }

    public function toRecords(): void
    {
        $this->settle();
        $this->redirect($this->recordsUrl($this->sanitizeFilters($this->filters, false)));
    }

    /**
     * The records list with these filters (plus the chosen cities as its `city` filter); the search words, the name filters and this
     * analysis (rows, columns, values: keys only) travel through the session token, so «جدول» brings the same analysis back.
     */
    private function recordsUrl(array $filters): string
    {
        $dataset = $this->dataset();
        if ($this->cities !== [] && isset($dataset->filterable()['city'])) {
            $filters['city'] = ['op' => 'in', 'values' => array_map('strval', $this->cities)];
        }
        // An open range ("from 2026") holds a null end, which an address would drop (and the filter with it).
        $filters = array_map(fn (array $f) => [...$f, 'values' => array_map('strval', $f['values'])], $filters);
        $token = Str::random(16);
        $kept = session(ExplorePage::HANDOFF_KEY, []);
        $kept = is_array($kept) ? $kept : [];
        $kept[$token] = ['source' => $this->source, 'search' => trim($this->search), 'textFilters' => $this->sanitizeFilters($this->textFilters, true),
            'pivot' => $this->savedViewExtra()];
        session([ExplorePage::HANDOFF_KEY => array_slice($kept, -ExplorePage::HANDOFF_KEEP, null, true)]);

        return route('explore.index', array_filter(['locale' => app()->getLocale(), 'ds' => $this->source, 's' => Sections::sectionForSource($this->source), 'f' => $filters, 'h' => $token], fn ($v) => $v !== []));
    }

    /**
     * The fields a row or the column may use (never sensitive, never a contact number): option and date fields as they are, number and
     * money fields (W1) only as ranges ("bands").
     *
     * @return array<string, array{label: string, date: bool, bands: bool, options: bool}>
     */
    private function dimensions(): array
    {
        $out = app(ReportItemEditor::class)->dimensionFields($this->dataset());
        foreach (ReportSpec::bandableFields($this->dataset()) as $key => $f) {
            if (! isset($out[$key]) && ! $f->sensitive && ! $f->contact) {
                $out[$key] = ['label' => $f->label(), 'date' => false, 'bands' => true, 'options' => false, 'basis' => false];
            }
        }

        return $out;
    }

    /** @return list<string> the counts a value may be without a field (the share is a count with "% of total") */
    private function countTypes(): array
    {
        return array_values(array_diff(app(ReportItemEditor::class)->measureTypes($this->dataset()), ['share', ...ReportSpec::FIELD_MEASURES]));
    }

    /** @return list<string> every value type of the source: the counts, then the statistics of a field */
    private function valueTypes(): array
    {
        return [...$this->countTypes(), ...self::NUMBER_TYPES];
    }

    /** W1: the statistics a number or money field offers; any other field offers the counts of recorded / not recorded. */
    public const NUMBER_TYPES = ['sum', 'avg', 'median', 'min', 'max', 'filled', 'empty'];

    /** @return list<string> the value types one value may take: by its field (none: the counts) */
    private function typesFor(?string $field): array
    {
        return match (true) {
            $field === null => $this->countTypes(),
            isset($this->valueFields()[$field]) => self::NUMBER_TYPES,
            isset($this->countableFields()[$field]) => ReportSpec::VALUE_COUNTS,
            default => [],
        };
    }

    /** @return array<string, string> number and money fields a value may read */
    private function valueFields(): array
    {
        return app(ReportItemEditor::class)->measureFields($this->dataset());
    }

    /** @return array<string, string> W1: every field whose recorded / not recorded rows a value may count (never sensitive or a contact number) */
    private function countableFields(): array
    {
        return app(ReportItemEditor::class)->countableFields($this->dataset());
    }

    /** Types that may carry a share of the row, the column or the total. */
    private static function percentable(string $type): bool
    {
        return ReportItemEditor::percentable($type) || in_array($type, ReportSpec::VALUE_COUNTS, true);
    }

    /**
     * W1: first ranges of a number or money field the person can then change: ages by life stage, anything else in about five even steps
     * between the smallest and largest value of the rows the account reads (round numbers).
     *
     * @return list<array{from: int|float|null, to: int|float|null}>
     */
    private function defaultBands(string $key): array
    {
        if (preg_match('/(^|_)age($|_)/', $key) === 1) {
            return self::bandsFrom([18, 30, 45, 60]);
        }
        $field = $this->dataset()->field($key);
        $row = $field === null ? null : $this->filteredQuery()->toBase()->reorder()->selectRaw("MIN({$field->sql}) as lo, MAX({$field->sql}) as hi")->first();
        $lo = (float) ($row->lo ?? 0);
        $hi = (float) ($row->hi ?? 0);
        if ($hi <= $lo) {
            return self::bandsFrom([$lo > 0 ? $lo : 1]);
        }
        $raw = ($hi - $lo) / 5;
        $power = 10 ** floor(log10($raw));
        $step = $power * (($raw / $power) <= 1 ? 1 : (($raw / $power) <= 2 ? 2 : (($raw / $power) <= 5 ? 5 : 10)));
        $breaks = [];
        for ($b = floor($lo / $step) * $step + $step; $b < $hi && count($breaks) < 6; $b += $step) {
            $breaks[] = $b;
        }

        return self::bandsFrom($breaks === [] ? [$step] : $breaks);
    }

    /**
     * Ranges from their limits: "under the first", "from one to the next", "the last and over".
     *
     * @param  list<int|float>  $breaks
     * @return list<array{from: int|float|null, to: int|float|null}>
     */
    private static function bandsFrom(array $breaks): array
    {
        $breaks = array_map(fn ($b) => fmod((float) $b, 1.0) === 0.0 ? (int) $b : (float) $b, $breaks);
        $breaks = array_values(array_unique($breaks, SORT_NUMERIC));
        sort($breaks);
        $breaks = array_slice($breaks, 0, ReportSpec::MAX_BANDS - 1);
        $bands = [];
        $from = null;
        foreach ($breaks as $b) {
            $bands[] = ['from' => $from, 'to' => $b];
            $from = $b;
        }
        $bands[] = ['from' => $from, 'to' => null];

        return $bands;
    }

    /** @return list<int|float> the limits of a dimension's ranges, as the person edits them */
    public static function bandBreaks(array $bands): array
    {
        $out = [];
        foreach ($bands as $band) {
            foreach (['from', 'to'] as $side) {
                if (is_int($band[$side] ?? null) || is_float($band[$side] ?? null)) {
                    $out[] = $band[$side];
                }
            }
        }
        $out = array_values(array_unique($out, SORT_NUMERIC));
        sort($out);

        return $out;
    }

    /** A new dimension of a field: a date by year, a number by its first ranges. */
    private function newDimension(string $key, array $dim): array
    {
        return ['field' => $key, 'grain' => $dim['date'] ? 'year' : null, ...($dim['bands'] ? ['bands' => $this->defaultBands($key)] : [])];
    }

    /** A dimension of the panel as a ReportSpec dimension. */
    private static function specDimension(array $d): array
    {
        return array_filter(['field' => $d['field'], 'grain' => $d['grain'] ?? null, 'groups' => $d['groups'] ?? null,
            'bands' => $d['bands'] ?? null, 'empty' => $d['empty'] ?? null], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * A dimension sent by the browser put back inside the rules, or null when its field may not be used. Groups only on an option field,
     * ranges always (and only) on a number or money field; groups or ranges that do not pass ReportSpec are replaced (and reported).
     */
    private function cleanDimension(mixed $item, array $dims, bool &$dropped): ?array
    {
        $key = is_array($item) && is_string($item['field'] ?? null) ? $item['field'] : null;
        if ($key === null || ! isset($dims[$key])) {
            return null;
        }
        $dim = $dims[$key];
        $out = ['field' => $key, 'grain' => $dim['date'] ? (in_array($item['grain'] ?? null, Dataset::GRAINS, true) ? $item['grain'] : 'year') : null];
        if ($dim['options'] && is_array($item['groups'] ?? null) && $item['groups'] !== []) {
            $out['groups'] = array_values($item['groups']);
        }
        if ($dim['bands']) {
            $out['bands'] = is_array($item['bands'] ?? null) && $item['bands'] !== [] ? array_values($item['bands']) : $this->defaultBands($key);
        }
        if (($item['empty'] ?? null) === 'exclude') {
            $out['empty'] = 'exclude';
        }
        if (isset($out['groups']) || isset($out['bands'])) {
            try {
                $errors = ReportSpec::fromArray(['rows' => self::specDimension($out)])->errors($this->dataset());
            } catch (InvalidQuerySpec) {
                $errors = ['shape'];
            }
            if ($errors !== []) {
                $dropped = true;
                unset($out['groups']);
                if ($dim['bands']) {
                    $out['bands'] = $this->defaultBands($key);
                }
            }
        }

        return $out;
    }

    /** A first look that is not empty: by city (several cities) or by status, the count, and the first amount when there is money. */
    private function defaults(): void
    {
        $dims = $this->dimensions();
        $several = count(app(ReportQuery::class)->cityIds($this->account(), $this->dataset())) > 1;
        $row = null;
        foreach ([...($several ? ['city'] : []), 'state', 'status'] as $key) {
            if (isset($dims[$key]) && ! $dims[$key]['date'] && ! $dims[$key]['bands']) {
                $row = $key;
                break;
            }
        }
        $row ??= array_key_first(array_filter($dims, fn ($f) => ! $f['date'] && ! $f['bands'])) ?? array_key_first($dims);
        $this->rowFields = $row === null ? [] : [$this->newDimension($row, $dims[$row])];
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
        $rows = [];
        foreach ($this->rowFields as $item) {
            $clean = $this->cleanDimension($item, $dims, $dropped);
            if ($clean === null || isset($used[$clean['field']]) || count($rows) >= self::MAX_ROW_FIELDS) {
                $dropped = true;

                continue;
            }
            $rows[] = $clean;
            $used[$clean['field']] = true;
        }
        $column = null;
        if ($this->columnField !== null) {
            $clean = $this->cleanDimension($this->columnField, $dims, $dropped);
            if ($clean === null || isset($used[$clean['field']])) {
                $dropped = true;
            } else {
                $column = $clean;
            }
        }
        $values = [];
        foreach ($this->values as $item) {
            $type = is_array($item) && is_string($item['type'] ?? null) ? $item['type'] : null;
            $field = is_array($item) && is_string($item['field'] ?? null) && $item['field'] !== '' ? $item['field'] : null;
            if ($type === null || ! in_array($type, $this->typesFor($field), true) || count($values) >= self::MAX_VALUES) {
                $dropped = true;

                continue;
            }
            $percent = $item['percent'] ?? null;
            $percent = in_array($percent, ReportSpec::PERCENTS, true) && self::percentable($type) ? $percent : null;
            $values[] = ['type' => $type, 'field' => $field, 'percent' => $percent];
        }
        $this->conditions = $this->cleanConditions($this->conditions);
        $this->chartType = in_array($this->chartType, self::CHART_TYPES, true) ? $this->chartType : 'bar';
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
        return ReportSpec::fromArray([...$this->definition(), 'filters' => $this->querySpec()->filters])->validate($this->dataset());
    }

    /** The rows, columns, values and conditions as ReportSpec data (without the filters of the filter bar). */
    private function definition(): array
    {
        $measures = [];
        foreach (array_values($this->values) as $i => $v) {
            $measures[] = array_filter(['key' => 'm'.($i + 1), 'type' => $v['type'], 'field' => $v['field'], 'percent' => $v['percent']]);
        }

        return array_filter([
            'rows' => isset($this->rowFields[0]) ? self::specDimension($this->rowFields[0]) : null,
            'subrows' => array_map(self::specDimension(...), array_slice($this->rowFields, 1)),
            'columns' => $this->columnField === null ? null : self::specDimension($this->columnField),
            'measures' => $measures,
            'where' => $this->whereTree(),
        ], fn ($v) => $v !== null && $v !== []);
    }

    // ---------------------------------------------------------------- W1: conditions with AND / OR

    /** @return array<string, array{label: string, type: string, ops: list<string>, options: array<string, string>}> */
    private function conditionFields(): array
    {
        return app(ReportItemEditor::class)->conditionFields($this->dataset());
    }

    /** @return array<string, string> the relations "has / has not" may test for this account */
    private function conditionRelations(): array
    {
        return app(ReportItemEditor::class)->relations($this->account(), $this->dataset());
    }

    /** The conditions draft in its shape, with subjects the account may use only (anything else is dropped). */
    private function cleanConditions(mixed $draft): array
    {
        $fields = $this->conditionFields();
        $relations = null;
        $groups = [];
        foreach (array_slice(array_values(is_array($draft['groups'] ?? null) ? $draft['groups'] : []), 0, Conditions::MAX_GROUPS) as $group) {
            $items = [];
            foreach (array_slice(array_values(is_array($group['items'] ?? null) ? $group['items'] : []), 0, Conditions::MAX_ITEMS) as $item) {
                $subject = is_array($item) && is_string($item['subject'] ?? null) ? $item['subject'] : '';
                $op = is_string($item['op'] ?? null) ? $item['op'] : '';
                if (str_starts_with($subject, '@')) {
                    $relations ??= $this->conditionRelations();
                    if (! isset($relations[substr($subject, 1)]) || ! in_array($op, Conditions::RELATION_OPS, true)) {
                        continue;
                    }
                } elseif (! isset($fields[$subject]) || ! in_array($op, $fields[$subject]['ops'], true)) {
                    continue;
                }
                $text = fn ($v) => is_scalar($v) ? mb_substr(trim((string) $v), 0, 40) : '';
                $items[] = ['subject' => $subject, 'op' => $op,
                    'values' => array_values(array_slice(array_map('strval', array_filter((array) ($item['values'] ?? []), 'is_scalar')), 0, QuerySpec::MAX_VALUES)),
                    'from' => $text($item['from'] ?? ''), 'to' => $text($item['to'] ?? '')];
            }
            if ($items !== []) {
                $groups[] = ['join' => ($group['join'] ?? 'and') === 'or' ? 'or' : 'and', 'items' => $items];
            }
        }

        return ['join' => ($draft['join'] ?? 'and') === 'or' ? 'or' : 'and', 'groups' => $groups];
    }

    /** The complete conditions as a condition tree (null: none); a condition still waiting for its value is left out. */
    private function whereTree(): ?array
    {
        $dataset = $this->dataset();
        $groups = [];
        foreach ($this->conditions['groups'] ?? [] as $group) {
            $items = [];
            foreach ($group['items'] ?? [] as $item) {
                $subject = (string) ($item['subject'] ?? '');
                $op = (string) ($item['op'] ?? '');
                if (str_starts_with($subject, '@')) {
                    $one = ['relation' => substr($subject, 1), 'op' => $op];
                } else {
                    $values = match ($op) {
                        'in', 'not_in' => array_values((array) ($item['values'] ?? [])),
                        'between' => [($item['from'] ?? '') === '' ? null : $item['from'], ($item['to'] ?? '') === '' ? null : $item['to']],
                        'gt', 'lt' => ($item['from'] ?? '') === '' ? [] : [$item['from']],
                        default => [],
                    };
                    $one = ['field' => $subject, 'op' => $op, 'values' => $values];
                }
                if (Conditions::errors($dataset, ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$one]]]]) === []) {
                    $items[] = $one;
                }
            }
            if ($items !== []) {
                $groups[] = ['join' => $group['join'] === 'or' ? 'or' : 'and', 'items' => $items];
            }
        }

        return $groups === [] ? null : ['join' => $this->conditions['join'] === 'or' ? 'or' : 'and', 'groups' => $groups];
    }

    /** "+ Group": a new group of conditions (the first condition is chosen in it). */
    public function addConditionGroup(string $subject = ''): void
    {
        $this->settle();
        if (count($this->conditions['groups']) >= Conditions::MAX_GROUPS) {
            return;
        }
        $this->conditions['groups'][] = ['join' => 'and', 'items' => []];
        if ($subject !== '') {
            $this->addCondition(count($this->conditions['groups']) - 1, $subject);
        }
    }

    public function addCondition(int $group, string $subject): void
    {
        if (! isset($this->conditions['groups'][$group]) || count($this->conditions['groups'][$group]['items']) >= Conditions::MAX_ITEMS) {
            return;
        }
        $op = str_starts_with($subject, '@') ? 'has' : ($this->conditionFields()[$subject]['ops'][0] ?? '');
        $this->conditions['groups'][$group]['items'][] = ['subject' => $subject, 'op' => $op, 'values' => [], 'from' => '', 'to' => ''];
        $before = count($this->conditions['groups'][$group]['items']);
        $this->settle();
        if (count($this->conditions['groups'][$group]['items'] ?? []) < $before) {
            $this->error = __('pivot.field_refused');
        }
    }

    public function removeCondition(int $group, int $index): void
    {
        if (isset($this->conditions['groups'][$group]['items'][$index])) {
            array_splice($this->conditions['groups'][$group]['items'], $index, 1);
        }
        $this->settle();
    }

    /** The join of one group (all / any of its conditions), or of the groups ($group -1). */
    public function setConditionJoin(int $group, string $join): void
    {
        $join = $join === 'or' ? 'or' : 'and';
        if ($group < 0) {
            $this->conditions['join'] = $join;
        } elseif (isset($this->conditions['groups'][$group])) {
            $this->conditions['groups'][$group]['join'] = $join;
        }
    }

    public function setConditionOp(int $group, int $index, string $op): void
    {
        if (isset($this->conditions['groups'][$group]['items'][$index])) {
            $this->conditions['groups'][$group]['items'][$index]['op'] = $op;
            $this->settle();
        }
    }

    public function toggleConditionValue(int $group, int $index, string $value): void
    {
        if (! isset($this->conditions['groups'][$group]['items'][$index])) {
            return;
        }
        $values = $this->conditions['groups'][$group]['items'][$index]['values'];
        $this->conditions['groups'][$group]['items'][$index]['values'] = in_array($value, $values, true)
            ? array_values(array_diff($values, [$value])) : [...$values, $value];
        $this->settle();
    }

    /** A range (between), or one bound (more than / less than: $from). */
    public function setConditionRange(int $group, int $index, string $from = '', string $to = ''): void
    {
        if (isset($this->conditions['groups'][$group]['items'][$index])) {
            $this->conditions['groups'][$group]['items'][$index]['from'] = $from;
            $this->conditions['groups'][$group]['items'][$index]['to'] = $to;
            $this->settle();
        }
    }

    // ---------------------------------------------------------------- W1: groups and ranges of a row or the column

    /** @return array<string, mixed>|null the row (box "rows", its index) or the column ("columns") */
    private function &dimensionAt(string $box, int $index): ?array
    {
        $none = null;
        if ($box === 'rows' && isset($this->rowFields[$index])) {
            return $this->rowFields[$index];
        }
        if ($box === 'columns' && $this->columnField !== null) {
            return $this->columnField;
        }

        return $none;
    }

    /** The limits of a number's ranges as typed: "18, 30, 60" (Arabic digits and commas too). */
    public function setBands(string $box, int $index, string $limits): void
    {
        $this->settle();
        $this->error = null;
        $dim = &$this->dimensionAt($box, $index);
        if ($dim === null || ! isset($dim['bands'])) {
            return;
        }
        $limits = strtr($limits, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '،' => ',', '؛' => ',']);
        $numbers = [];
        foreach (preg_split('/[\s,;]+/u', $limits, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (! is_numeric($part) || abs((float) $part) > 1e12) {
                $this->error = __('pivot.bands_invalid');

                return;
            }
            $numbers[] = (float) $part;
        }
        $dim['bands'] = $numbers === [] ? $this->defaultBands($dim['field']) : self::bandsFrom($numbers);
        $this->settle(true);
    }

    /** A named group of values of an option field ("New" = new + approved): the values leave any other group. */
    public function addGroup(string $box, int $index, string $label, array $values): void
    {
        $this->settle();
        $this->error = null;
        $dim = &$this->dimensionAt($box, $index);
        $options = $dim === null ? [] : app(ReportItemEditor::class)->fieldOptions($this->dataset(), $dim['field']);
        $values = array_values(array_unique(array_filter(array_map('strval', array_filter($values, 'is_scalar')), fn ($v) => array_key_exists($v, $options))));
        $label = trim($label);
        if ($dim === null || $options === [] || $values === []) {
            return;
        }
        if (ReportSpec::labelError($label) !== null || in_array($label, array_column($dim['groups'] ?? [], 'label'), true)) {
            $this->error = __('pivot.group_label_invalid');

            return;
        }
        if (count($dim['groups'] ?? []) >= ReportSpec::MAX_GROUPS) {
            return;
        }
        $groups = [];
        foreach ($dim['groups'] ?? [] as $group) {
            $left = array_values(array_diff(array_map('strval', $group['values']), $values));
            if ($left !== []) {
                $groups[] = ['label' => $group['label'], 'values' => $left];
            }
        }
        $groups[] = ['label' => $label, 'values' => $values];
        $dim['groups'] = $groups;
        $this->settle(true);
    }

    public function removeGroup(string $box, int $index, int $group): void
    {
        $this->settle();
        $dim = &$this->dimensionAt($box, $index);
        if ($dim !== null && isset($dim['groups'][$group])) {
            array_splice($dim['groups'], $group, 1);
            if ($dim['groups'] === []) {
                unset($dim['groups']);
            }
        }
        $this->settle();
    }

    /** Show or leave out the rows where the field is not recorded. */
    public function toggleEmpty(string $box, int $index): void
    {
        $this->settle();
        $dim = &$this->dimensionAt($box, $index);
        if ($dim !== null) {
            if (($dim['empty'] ?? null) === 'exclude') {
                unset($dim['empty']);
            } else {
                $dim['empty'] = 'exclude';
            }
        }
        $this->settle();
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
        $this->askNote = '';
        $this->error = null;
        $this->filters = $this->textFilters = [];
        $this->editingFilter = null;
        $this->activeViewId = null;
        $this->viewNotice = null;
        $this->showChart = false;
        $this->chartType = 'bar';
        $this->conditions = ['join' => 'and', 'groups' => []];
        $this->defaults();
        $this->applyDefaultView();
    }

    /** "+" of a box (or a field dropped from the list): rows and columns take a groupable field, values a value type (and field). */
    public function addField(string $box, string $key, string $type = ''): void
    {
        $this->settle();
        $this->error = null;
        if ($box === 'values') {
            $this->addValue($type, $key);

            return;
        }
        $dims = $this->dimensions();
        if (! in_array($box, ['rows', 'columns'], true) || ! isset($dims[$key])) {
            $this->error = __('pivot.field_refused');

            return;
        }
        $item = $this->newDimension($key, $dims[$key]);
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

    /**
     * A value: a count of the source (no field), or a statistic of a field: a number or money field takes sum, average, median, smallest,
     * largest and the counts of recorded / not recorded, any other usable field the two counts. With a field and no type: the sum of a
     * number, else the count of recorded rows.
     */
    public function addValue(string $type, string $field = ''): void
    {
        $this->settle();
        $this->error = null;
        $field = $field === '' || in_array($type, $this->countTypes(), true) ? null : $field;
        if ($type === '' && $field !== null) {
            $type = isset($this->valueFields()[$field]) ? 'sum' : 'filled';
        }
        if (! in_array($type, $this->typesFor($field), true)) {
            $this->error = __('pivot.field_refused');

            return;
        }
        if (count($this->values) >= self::MAX_VALUES) {
            $this->error = __('pivot.values_full', ['max' => self::MAX_VALUES]);

            return;
        }
        $this->values[] = ['type' => $type, 'field' => $field, 'percent' => null];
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
        if (! isset($this->values[$index]) || ! in_array($type, $this->typesFor($this->values[$index]['field']), true)) {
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

    /** The chart's kind (it also shows the chart). */
    public function setChartType(string $type): void
    {
        if (in_array($type, self::CHART_TYPES, true)) {
            $this->chartType = $type;
            $this->showChart = true;
        }
    }

    public function resetAnalysis(): void
    {
        $this->clearFilters();
        $this->defaults();
        $this->conditions = ['join' => 'and', 'groups' => []];
        $this->showChart = false;
        $this->chartType = 'bar';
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
        if (! $this->drillable()) {
            return;
        }
        $dataset = $this->dataset();
        $add = [];
        $constraint = function (array $dim, string $key) use ($dataset): array {
            if (preg_match('/\A#g:(\d+)\z/', $key, $m) === 1) {
                $group = $dim['groups'][(int) $m[1]] ?? throw new \InvalidArgumentException('unknown group');

                return ['op' => 'in', 'values' => array_map('strval', $group['values'])];
            }

            return ReportDrill::constraint($dataset, $dim['field'], $dim['grain'], $key);
        };
        try {
            if ($row !== null) {
                $parts = explode(ReportTable::SEPARATOR, $row);
                if (count($parts) > count($this->rowFields)) {
                    return;
                }
                foreach ($parts as $i => $part) {
                    $add[$this->rowFields[$i]['field']] = $constraint($this->rowFields[$i], $part);
                }
            }
            if ($col !== null && $this->columnField !== null) {
                $add[$this->columnField['field']] = $constraint($this->columnField, $col);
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
        $cities = $this->cities;
        if (isset($filters['city'])) {
            $this->cities = []; // the cell's own cities (or the chosen ones) are in the filters already
        }
        $url = $this->recordsUrl($filters);
        $this->cities = $cities;
        $this->redirect($url);
    }

    /**
     * Whether a number can open its records: not with ranges (a range is not a list filter), not with AND / OR conditions and not when
     * "not set" rows are left out (the list would show other rows than the number counts).
     */
    private function drillable(): bool
    {
        foreach ([...$this->rowFields, ...($this->columnField === null ? [] : [$this->columnField])] as $dim) {
            if (isset($dim['bands']) || ($dim['empty'] ?? null) === 'exclude') {
                return false;
            }
        }

        return $this->whereTree() === null;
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
        $label = fn (string $key) => $dataset->field($key)?->label() ?? $key;
        $first = $this->values[0];
        $measure = __('report_builder.measure_'.$first['type']).($first['field'] !== null ? ' · '.$label($first['field']) : '');
        $title = mb_substr(__('reports_page.question_title', ['measure' => $measure, 'rows' => $label($this->rowFields[0]['field'])])
            .($this->columnField !== null ? ' · '.$label($this->columnField['field']) : ''), 0, ReportDefinition::MAX_TITLE);
        // The rows (with their groups and ranges), columns, values and AND / OR conditions as they are; the filters checked above.
        $item = ['type' => 'table', 'title' => $title, 'data' => ['source' => $this->source, ...$this->definition(), ...($filters === [] ? [] : ['filters' => $filters])]];
        try {
            app(ReportDefinition::class)->validate([['type' => 'page', 'title' => $dataset->label(), 'items' => [$item]]]);
        } catch (ValidationException) {
            $this->error = __('data.summary_not_addable');

            return;
        }
        $payload = ['item' => $item, 'notes' => array_values(array_unique($notes)), 'report' => $target?->id,
            'page_title' => mb_substr($dataset->label(), 0, ReportDefinition::MAX_TITLE)];
        if ($this->toBasket) {
            // In "my report" a page is named by its result (which names the source); the analysis's cities stay the report's choice.
            $this->putInBasket(['page_title' => $title] + $payload);

            return;
        }
        $token = Str::random(16);
        $kept = session(ExplorePage::DOCUMENT_KEY, []);
        $kept = is_array($kept) ? $kept : [];
        $kept[$token] = $payload;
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
        $filterBar = $this->filterBar();
        $types = $this->valueTypes();
        $countable = $this->countableFields();
        $fieldOptions = [];
        foreach ([...$this->rowFields, ...($this->columnField === null ? [] : [$this->columnField])] as $d) {
            if ($dims[$d['field']]['options'] ?? false) {
                $fieldOptions[$d['field']] = app(ReportItemEditor::class)->fieldOptions($dataset, $d['field']);
            }
        }
        $conditionFields = $this->conditionFields();
        foreach ($this->conditions['groups'] as $group) {
            foreach ($group['items'] as $item) {
                // An option field's values are listed only for the conditions using it (they may be long lists).
                if (isset($conditionFields[$item['subject']]) && $conditionFields[$item['subject']]['options'] !== []) {
                    $fieldOptions[$item['subject']] ??= $conditionFields[$item['subject']]['options'];
                }
            }
        }

        return view('livewire.pivot-workbench', [
            'dataset' => $dataset,
            'sources' => array_map(fn (Dataset $d) => $d->label(), $this->sources()),
            'dims' => $dims,
            'valueFields' => $this->valueFields(),
            'otherFields' => array_diff_key($countable, $this->valueFields()),
            'fieldLabels' => $countable,
            'countTypes' => $this->countTypes(),
            'typesOf' => fn (?string $field) => $this->typesFor($field),
            'table' => $table,
            'slices' => $slices,
            'levels' => array_map(fn (array $r) => $dims[$r['field']]['label'] ?? $r['field'], $this->rowFields),
            'charts' => $this->showChart ? array_map(fn ($i) => $table->chart($i, $chartMeasure), array_keys($table->slices)) : [],
            'chartMeasure' => $chartMeasure,
            'maxCols' => $maxCols,
            'head' => [
                'mode' => $this->showChart ? 'chart' : 'table', 'source' => $this->source, 'summary' => true,
                'sources' => SmartSearch::sourceOptions($this->sources(), $this->source, true),
                'chips' => $filterBar['chips'], 'search' => $this->search, 'askNote' => $this->askNote, 'placeholder' => __('smart.ask_placeholder'),
                'cities' => $this->listBarCities(), 'chosen' => array_map('strval', $this->cities),
                'total' => (int) $this->filteredQuery()->toBase()->reorder()->count(),
                'filterBar' => $filterBar, 'views' => $filterBar['views'], 'saved' => SmartSearch::saved($this->account()),
                'export' => $this->canExport() ? 'pivot' : null,
            ],
            'filterBar' => $filterBar,
            'reportMenu' => ExplorePage::reportMenuFor($this->account()),
            'percentable' => array_map(fn ($t) => self::percentable($t), array_combine($types, $types)),
            'fieldOptions' => $fieldOptions,
            'conditionFields' => array_map(fn (array $f) => array_diff_key($f, ['options' => 1]), $conditionFields),
            'conditionRelations' => $this->conditionRelations(),
            'drillable' => $this->drillable(),
        ]);
    }
}
