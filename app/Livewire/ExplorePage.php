<?php

namespace App\Livewire;

use App\Livewire\Concerns\AddsToBasket;
use App\Livewire\Concerns\HasConditions;
use App\Livewire\Concerns\HasDatasetColumns;
use App\Livewire\Concerns\HasSmartFilters;
use App\Livewire\Concerns\PicksRows;
use App\Models\Report;
use App\Models\SavedView;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Services\Applications\ApplicationService;
use App\Services\Ask\AskService;
use App\Services\People\PeopleService;
use App\Services\Reports\Builder\ReportItemEditor;
use App\Services\Reports\FullExtract;
use App\Services\Reports\ReachCounter;
use App\Services\Reports\ReportDrill;
use App\Services\Reports\ReportExport;
use App\Services\Reports\ReportQuery;
use App\Services\Reports\ReportResult;
use App\Services\Reports\Saved\ReportBasket;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use App\Services\Reports\Search\SearchModes;
use App\Services\Reports\TableExport;
use App\Services\Reports\WorkspaceListExport;
use App\Support\CountCache;
use App\Support\Datasets\Conditions;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;
use App\Support\Datasets\ExplorePresets;
use App\Support\Datasets\Field;
use App\Support\Datasets\InvalidQuerySpec;
use App\Support\Datasets\ListTitle;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\ReportSpec;
use App\Support\Datasets\SearchTerms;
use App\Support\Datasets\SearchTypeDataset;
use App\Support\ProjectStatus;
use App\Support\Sections;
use App\Support\SmartSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * The one search page of "Data & reports" (task X2). X5.4 brought the projects list into it: the search box, the cities, the
 * application path, the projects' saved views and their export. One dataset at a time, ONE set of filters (HasSmartFilters: the same
 * filters and saved views the lists and the report builder use) and three views over exactly those filters: List (dynamic columns,
 * sort, page size, export), Pivot (rows / columns / measure, totals, drill-down into the list) and Chart.
 *
 * X6.1 (the owner found the page too complex): the list is one table. The source is the title, the application path is a row of tabs,
 * one box searches and takes questions, each column filters under its header, every other condition sits in a side panel, and one
 * "Download" dialog holds every file. The head shows the three counting units (projects) or the count and the money totals per currency
 * (never added across currencies).
 *
 * Authorisation is the report builder's: a dataset is offered only where the account holds its view capabilities in some city, and
 * every view (list, KPI, pivot, chart) covers only the cities where it holds ALL of them (ReportQuery::cityIds), on top of the
 * CityScope the dataset's base query carries. Exports go through the existing single-use tokens and their capability / audit code.
 *
 * Everything in the address is a field key, a grain, a measure name or a lookup id; each is checked against the dataset on every
 * request. Free text (names, national numbers) lives only in the component state, never in the address.
 *
 * X6.4 (owner, 3 Dec 2026: "move the reports to a place separate from search and filtering"): this class draws TWO pages over the
 * same state and the same rules. Here (the data page, `explore.index`) only the list: search, filters, saved views, columns, table and
 * its download. ReportSummary (the same class, isSummary() true, `reports.summary`, first tab of Reports) draws the pivot, the chart,
 * the 15 statistics axes, the ready questions and the summary's download. "Turn this result into a report" and "Edit filters" carry
 * the source, filters, columns, sort and grouping in the address (ids and keys only, as before); the search words and text filters
 * (names, national numbers, mobiles) go through the session under a short random token (handoffUrl / takeHandoff), never the address.
 *
 * W4 (owner, Dec 2026): the data page is the «سجلات» mode of «البحث الذكي» (App\Support\SmartSearch); «جدول» and «رسم» are the
 * workbench (PivotWorkbench, /analyze), which replaces the quick summary. Both draw the same head (smart-search/head), and the switch
 * carries the source, filters, cities, search words (session token) and the workbench's own analysis both ways.
 *
 * X17.2 (Stitch 4, 9, 11): the data page is drawn with the list pieces (resources/views/components/list): the title is the sentence of the
 * conditions, every condition is a chip, the panel of conditions is closed until asked for, each column name opens its own menu, and rows
 * can be picked (PicksRows). The address holds the whole state: the AND / OR conditions in `w`, and in `h` a session token for the search
 * words and text filters, which never travel themselves.
 */
class ExplorePage extends Component
{
    use AddsToBasket;
    use HasConditions;
    use HasDatasetColumns {
        canExportTable as traitCanExportTable;
    }
    use HasSmartFilters {
        applyView as traitApplyView;
    }
    use PicksRows;
    use WithPagination;

    public const CHARTS = ['bar', 'stacked', 'line', 'pie', 'doughnut'];

    /** The session key of the handoffs between the data page and the summary: token => {source, search, textFilters}. */
    public const HANDOFF_KEY = 'explore.handoff';

    /** How many handoffs a session keeps (older ones are dropped; a dropped token only loses the search words). */
    public const HANDOFF_KEEP = 10;

    /**
     * The token of a handoff (handoffUrl), read on opening. While the list has search words or text filters the address keeps a token
     * for them (keepPrivate()), so a reload and the browser's back show the same rows; another person's session finds nothing under it.
     */
    #[Url(as: 'h', except: '')]
    public string $handoff = '';

    /** X17.2: the AND / OR conditions in force, as JSON (field keys, codes, numbers and dates only: Conditions refuses anything sensitive). */
    #[Url(as: 'w', except: '')]
    public string $whereParam = '';

    #[Url(as: 'ds', except: '')]
    public string $source = '';

    /** W4: a saved view opened from «المحفوظة» (`?view=ID`; read once on opening, then cleared). */
    #[Url(as: 'view', except: 0)]
    public int $openView = 0;

    /** W4: the workbench's analysis (rows, columns, values: keys only) kept while the records are shown, so «جدول» brings it back. */
    #[Locked]
    public array $pivotState = [];

    /** The section whose tab this is (App\Support\Sections); empty on the data page itself, which offers every source. */
    #[Url(as: 's', except: '')]
    public string $section = '';

    /** list | pivot | chart */
    #[Url(as: 'v', except: 'list')]
    public string $show = 'list';

    #[Url(as: 'rows', except: '')]
    public string $rows = '';

    #[Url(as: 'rg', except: '')]
    public string $rowGrain = '';

    #[Url(as: 'pc', except: '')]
    public string $columns = '';

    #[Url(as: 'cg', except: '')]
    public string $columnGrain = '';

    #[Url(as: 'm', except: 'count')]
    public string $measure = 'count';

    #[Url(as: 'mf', except: '')]
    public string $measureField = '';

    #[Url(as: 'chart', except: 'bar')]
    public string $chart = 'bar';

    /** X4 W2b (from the statistics page): row order of the pivot and chart: default | desc | asc | name. */
    #[Url(as: 'o', except: 'default')]
    public string $order = 'default';

    /** X4 W2b: only the largest N rows, the rest added up in one row (0 = every row). */
    #[Url(as: 'top', except: 0)]
    public int $top = 0;

    /** The search box. Free text (a name, a national number): component state only, never in the address. */
    public string $search = '';

    public string $auditedSignature = '';

    public ?string $error = null;

    /** What the last question in the search box left unsaid: nothing understood, or the words that were not used. */
    public string $askNote = '';

    /** What the words just written in the search box were read as; said once, then the chips say it. */
    private string $askRead = '';

    private bool $askEmpty = false;

    private ?Dataset $datasetInstance = null;

    private ?string $datasetInstanceKey = null;

    /** False: the data page (the list). ReportSummary answers true: the quick summary under Reports (pivot and chart). */
    protected function isSummary(): bool
    {
        return false;
    }

    protected function dataset(): Dataset
    {
        if ($this->datasetInstance === null || $this->datasetInstanceKey !== $this->source) {
            $this->datasetInstance = DatasetRegistry::find($this->source) ?? DatasetRegistry::find('projects');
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

    /** @return array<string, Dataset> */
    private function readable(): array
    {
        return DatasetRegistry::readableBy($this->account());
    }

    /** @return list<int> the cities every view covers: where the account holds all the dataset's view capabilities (and its relations') */
    private function cities(): array
    {
        return app(ReportQuery::class)->cityIds($this->account(), $this->dataset(), $this->relationCapabilities());
    }

    protected function conditionsChanged(): void
    {
        $this->conditions = $this->cleanConditions($this->conditions);
        $this->error = null;
        $this->resetPage();
    }

    /** The one query all three views and the KPI tiles start from: city scope, the search box, the AND / OR conditions and the bar's filters. */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $query = $this->dataset()->query();
        $cities = $this->cities();
        $query->whereIn($this->dataset()->cityColumn(), $cities === [] ? [0] : $cities);
        $this->dataset()->search($query, $this->search);
        if (($where = $this->whereTree()) !== null) {
            Conditions::apply($query, $this->dataset(), $where);
        }

        return $this->applySmartFilters($query, $exceptField);
    }

    // ---------------------------------------------------------------- shortcuts of the filters: city chips and the application path

    /** A city chip ticks that city in the `city` filter, so chips, filter bar, saved views and the address are one state. */
    public function toggleCity(int $id): void
    {
        $this->toggleFilterValue('city', (string) $id);
    }

    /** @return list<array{key: string, count: int, active: bool}> people with / without a project, under every other filter */
    private function projectTabs(): array
    {
        $query = $this->filteredQuery('has_projects')->toBase()->reorder()->selectRaw('('.$this->dataset()->field('has_projects')->sql.') as k, COUNT(*) as n')->groupBy('k');
        $counts = CountCache::remember('tabs', $query, fn () => $query->pluck('n', 'k'));
        $chosen = ($this->filters['has_projects']['op'] ?? null) === 'in' ? array_map('strval', (array) $this->filters['has_projects']['values']) : [];

        return array_map(fn (string $key) => ['key' => $key, 'count' => (int) ($counts[$key] ?? 0), 'active' => $chosen === [$key]], ['with', 'without']);
    }

    public function selectProjectTab(string $key): void
    {
        $field = $this->source === 'people' ? $this->dataset()->field('has_projects') : null;
        if ($field === null) {
            return;
        }
        in_array($key, ['with', 'without'], true) ? $this->put($field, 'in', [$key]) : $this->removeFilter('has_projects');
    }

    /** A tile of the application path sets the `state` filter to that stage's states; a second click removes it. */
    public function toggleStage(string $group): void
    {
        $ids = $this->source === 'projects' ? ($this->stageStates()[$group] ?? []) : [];
        if ($ids === []) {
            return;
        }
        $this->activeStage() === $group ? $this->removeFilter('state') : $this->put($this->dataset()->field('state'), 'in', $ids);
    }

    /** @return array<string, list<string>> stage group => ids of its states */
    private function stageStates(): array
    {
        $ids = DB::table('project_states')->pluck('id', 'name_en');

        return array_map(fn (array $names) => array_values(array_map('strval', array_filter(array_map(fn ($name) => $ids[$name] ?? null, $names)))),
            ProjectStatus::groups());
    }

    /** The stage the `state` filter stands for exactly, if any. */
    private function activeStage(): ?string
    {
        $filter = $this->filters['state'] ?? null;
        if (! is_array($filter) || ($filter['op'] ?? null) !== 'in') {
            return null;
        }
        $chosen = array_map('strval', (array) ($filter['values'] ?? []));
        sort($chosen);
        foreach ($this->stageStates() as $group => $ids) {
            sort($ids);
            if ($ids !== [] && $ids === $chosen) {
                return $group;
            }
        }

        return null;
    }

    /** @return list<array{key: string, count: int, active: bool}> projects per stage under the search and every condition but the state */
    private function stageTiles(): array
    {
        if ($this->source !== 'projects') {
            return [];
        }
        $stateQuery = $this->filteredQuery('state')->toBase()->reorder()->select('st.name_en')->selectRaw('COUNT(*) as n')->groupBy('st.name_en');
        $byState = CountCache::remember('states', $stateQuery, fn () => $stateQuery->pluck('n', 'name_en'));
        $active = $this->activeStage();
        $out = [];
        foreach (ProjectStatus::tiles() as $group => $states) {
            $out[] = ['key' => $group, 'count' => (int) collect($states)->sum(fn ($state) => $byState[$state] ?? 0), 'active' => $active === $group];
        }

        return $out;
    }

    // ---------------------------------------------------------------- X6.1: the filters under the column headers

    /**
     * One column's filter, chosen under its header. It is the same filter the side panel edits; an empty value removes it.
     * A value the field cannot take (an unknown option, a number without digits, an unknown date preset) changes nothing.
     */
    public function setColumnFilter(string $field, string $value = ''): void
    {
        $target = $this->offeredField($field);
        if ($target === null) {
            return;
        }
        $value = trim(mb_substr($value, 0, 200));
        if ($value === '') {
            $this->removeFilter($target->key);
        } elseif ($target->hasOptions()) {
            array_key_exists($value, $target->options()) && $this->put($target, 'in', [$value]);
        } elseif ($target->type === 'text') {
            $this->setFilterText($target->key, $value);
        } elseif ($target->type === 'number') {
            $numbers = $this->numbersIn($value);
            $numbers !== [] && $this->put($target, 'in', $numbers);
        } elseif ($target->type === 'date') {
            $this->setFilterPreset($target->key, $value);
        }
    }

    /** @return list<string> the numbers written in a column's box; "DAM-1001" counts as 1001 (the city has its own column) */
    private function numbersIn(string $value): array
    {
        $out = [];
        foreach (SearchTerms::split($value) as $term) {
            if (preg_match('/(\d+)\s*$/', $term, $m) === 1 && strlen($m[1]) <= 15) {
                $out[] = $m[1];
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * What the menu of each shown column offers (<x-list.column-menu>): a box for words and numbers, the values to tick for coded ones,
     * ready periods for dates, and a range. `value` is '' when the column has no filter; `words` / `from` / `to` fill the boxes.
     *
     * @return array<string, array{kind: string, label: string, value: string, options: array<string, string>, selected: list<string>, words: string, from: string, to: string}>
     */
    private function columnFilters(): array
    {
        $offered = $this->offeredFields();
        $active = [...$this->filters, ...$this->textFilters];
        $out = [];
        foreach ($this->visibleColumns() as $key) {
            $field = $offered[$key] ?? null;
            if ($field === null) {
                continue;
            }
            $filter = $active[$key] ?? null;
            $op = (string) ($filter['op'] ?? '');
            $values = array_map('strval', (array) ($filter['values'] ?? []));
            $two = $op === 'between' && count($values) === 2;
            $entry = ['kind' => 'text', 'label' => $field->label(), 'value' => '', 'options' => [], 'selected' => [],
                'words' => in_array($op, ['contains', 'in'], true) ? implode(', ', $values) : '', 'from' => $two ? $values[0] : '', 'to' => $two ? $values[1] : ''];
            if ($field->hasOptions()) {
                $options = $field->options();
                // "Not X" ticks every other value: what is ticked is always what the list shows.
                $selected = $op === 'not_in' ? array_values(array_diff(array_map('strval', array_keys($options)), $values)) : ($op === 'in' ? $values : []);
                $entry = [...$entry, 'kind' => 'multi', 'options' => $options, 'selected' => $selected, 'value' => $filter === null ? '' : $this->summary($field, $filter)];
            } elseif ($field->type === 'text' || $field->type === 'number') {
                $simple = in_array($op, ['contains', 'in'], true);
                $entry['value'] = $filter === null ? '' : ($simple ? implode(', ', $values) : $this->summary($field, $filter));
            } elseif ($field->type === 'date') {
                $preset = $op === 'between' && count($values) === 1;
                $entry = [...$entry, 'kind' => 'date', 'value' => $filter === null ? '' : ($preset ? $values[0] : '__range'),
                    'options' => array_combine(QuerySpec::DATE_PRESETS, array_map(fn ($p) => __('hc.filter_preset_'.$p), QuerySpec::DATE_PRESETS))];
            } else {
                $entry = [...$entry, 'kind' => 'range', 'value' => $filter === null ? '' : $this->summary($field, $filter)];
            }
            $out[$key] = $entry;
        }

        return $out;
    }

    // ---------------------------------------------------------------- X6.1: one box searches and takes questions

    /**
     * The search box read as a question (the local parser of the ask box; nothing leaves the server). What it understood is added to the
     * conditions, or is a grouping or project numbers; when it understood nothing, the words stay as the search they already are.
     */
    public function askSearch(AskService $service): void
    {
        $account = $this->account();
        $question = trim(mb_substr($this->search, 0, AskService::MAX_LENGTH));
        $this->askNote = '';
        if ($question === '' || ! $service->allowed($account, $this->source)) {
            return;
        }
        $this->search = '';
        $this->askWords($question);
        if ($this->askEmpty) {
            $this->askNote = __('ask.nothing_understood');
        }
    }

    /** @return array<int|string, string> the cities of the city list: those the `city` filter offers */
    private function cityChips(): array
    {
        $field = $this->dataset()->filterable()['city'] ?? null;

        return $field !== null && $field->hasOptions() ? $field->options() : [];
    }

    // ---------------------------------------------------------------- saved views (kind `report`, shared with the report builder)

    /** The projects source also holds the views of the former projects list (kind `view`): a list of projects is saved as one. */
    protected function savedViewKind(): string
    {
        return $this->source === 'projects' && $this->show === 'list' ? 'view' : 'report';
    }

    protected function savedViewKinds(): array
    {
        // The summary lists the views that hold a grouping; a plain list of projects (kind `view`) belongs to the data page.
        return $this->source === 'projects' && ! $this->isSummary() ? ['view', 'report'] : ['report'];
    }

    protected function viewHasExtra(string $kind): bool
    {
        return $kind === 'report';
    }

    protected function openedPlainView(array $spec): void
    {
        $this->show = 'list';
        $this->conditions = $this->cleanConditions(ReportItemEditor::treeDraft(is_array($spec['where'] ?? null) ? $spec['where'] : null));
    }

    /** The page draws the ask box itself (it also builds pivots), so the filter bar offers none. */
    protected function askDataset(): ?string
    {
        return null;
    }

    protected function savedViewShareCapability(): string
    {
        return $this->dataset()->viewCapabilities()[0];
    }

    protected function filtersCameFromUrl(): bool
    {
        // The summary always shows a grouping, so only the chart (not the pivot) says the address asked for something.
        $view = $this->isSummary() ? $this->show === 'chart' : $this->show !== 'list';

        return $this->filters !== [] || $this->rows !== '' || $this->columns !== '' || $this->measure !== 'count' || $view
            || $this->tableColumns !== '' || $this->tableSort !== '' || $this->search !== '' || $this->textFilters !== [] || $this->conditions['groups'] !== [];
    }

    protected function savedViewExtra(): array
    {
        if ($this->savedViewKind() === 'view') {
            return ($where = $this->whereTree()) === null ? [] : ['where' => $where];
        }

        return [...array_diff_key($this->specFromState()->toArray(), ['filters' => 1]), 'explore_view' => $this->show];
    }

    protected function restoreViewExtra(array $spec): void
    {
        try {
            $stored = ReportSpec::fromArray($spec);
        } catch (InvalidQuerySpec) {
            $this->error = __('report_builder.view_dropped');

            return;
        }
        $this->rows = $stored->rows;
        $this->rowGrain = $stored->rowGrain ?? '';
        $this->columns = $stored->columns ?? '';
        $this->columnGrain = $stored->columnGrain ?? '';
        $this->measure = $stored->measure;
        $this->measureField = $stored->measureField ?? '';
        $this->conditions = $this->cleanConditions(ReportItemEditor::treeDraft($stored->where));
        $stored = $spec['explore_view'] ?? null;
        $this->show = is_string($stored) && in_array($stored, ExplorePresets::VIEWS, true) ? $stored : $this->show;
        $this->enforce(true);
    }

    // ---------------------------------------------------------------- mount and consistency

    public function mount(): void
    {
        abort_if($this->readable() === [], 403);
        if ($this->openView > 0 && ($view = $this->openableView($this->openView)) !== null) {
            $this->source = $view->dataset;
        }
        $this->normalizeSource();
    }

    /** A saved view of this page the account may open (its own or a shared one, of a source it reads). */
    private function openableView(int $id): ?SavedView
    {
        $account = $this->account();
        $view = SavedView::query()->whereKey($id)->whereIn('kind', SavedView::KINDS)
            ->where(fn ($q) => $q->where('account_id', $account->id)->orWhere('is_shared', true))->first();

        return $view !== null && isset($this->readable()[$view->dataset]) ? $view : null;
    }

    /**
     * Replaces the trait's mount hook (it runs after mount()): the dataset is settled first, so the address's filters are checked
     * against the right one, and the pivot is filled in only after the default view had its chance to apply.
     */
    public function mountHasSmartFilters(): void
    {
        $this->normalizeSource();
        $this->filters = $this->sanitizeFilters($this->filters, false);
        $where = $this->whereParam === '' ? null : json_decode($this->whereParam, true, 8);
        if (is_array($where) && Conditions::errors($this->dataset(), $where) === []) {
            $this->conditions = $this->cleanConditions(ReportItemEditor::treeDraft($where));
        }
        $this->takeHandoff();
        $asked = $this->show;
        $view = $this->openView > 0 ? $this->openableView($this->openView) : null;
        $this->openView = 0;
        if ($view !== null && $view->dataset === $this->source) {
            if (SmartSearch::viewMode($view) !== 'records') {
                $this->redirect(route('analyze', ['locale' => app()->getLocale(), 'view' => $view->id]));

                return;
            }
            $this->traitApplyView($view->id);
            $this->show = 'list';
            $this->enforce(false);

            return;
        }
        if (! $this->filtersCameFromUrl()) {
            $this->applyDefaultView();
        }
        if (! $this->isSummary()) {
            // X6.4: an old address of a pivot or chart (`?v=pivot`) opens the summary with the same state; a default view that
            // stored one only gives its filters here.
            if (in_array($asked, ['pivot', 'chart'], true)) {
                $this->enforce(false);
                $this->redirect($this->handoffUrl('analyze'));

                return;
            }
            $this->show = 'list';
        }
        $this->enforce(false);
    }

    // ---------------------------------------------------------------- X6.4: the handoff between the data page and the summary

    /**
     * The address of the other page with this page's state. Field keys, lookup ids, grains and measure names travel in the address,
     * exactly as each page already keeps them there; the search words and the text filters (names, national numbers, mobiles) are
     * stored in the session under a short random token, and only the token travels.
     */
    private function handoffUrl(string $route): string
    {
        $query = array_filter([
            'ds' => $this->source,
            'v' => $route !== 'explore.index' && $this->show === 'chart' ? 'chart' : null,
            'rows' => $route === 'analyze' && $this->pivotState !== [] ? '' : $this->rows, 'rg' => $this->rowGrain, 'pc' => $this->columns, 'cg' => $this->columnGrain,
            'm' => $this->measure !== 'count' ? $this->measure : null, 'mf' => $this->measureField,
            'chart' => $this->chart !== 'bar' ? $this->chart : null, 'o' => $this->order !== 'default' ? $this->order : null,
            'top' => $this->top !== 0 ? $this->top : null,
            'cols' => $this->tableColumns, 'sort' => $this->tableSort,
            'f' => $this->sanitizeFilters($this->filters, false),
        ], fn ($value) => $value !== null && $value !== '' && $value !== []);
        $private = ['source' => $this->source, 'search' => trim($this->search), 'textFilters' => $this->sanitizeFilters($this->textFilters, true)];
        if ($route === 'analyze' && $this->pivotState !== []) {
            $private['pivot'] = $this->pivotState;
        }
        if ($this->conditions['groups'] !== [] || isset($private['pivot'])) {
            $private['conditions'] = $this->conditions;
        }
        if ($private['search'] !== '' || $private['textFilters'] !== [] || isset($private['pivot']) || isset($private['conditions'])) {
            $query['h'] = $this->putPrivate(Str::random(16), $private);
        }
        if ($route === 'explore.index' && $this->section !== '') {
            $query['s'] = $this->section;
        }

        return route($route, ['locale' => app()->getLocale(), ...$query]);
    }

    private function putPrivate(string $token, array $state): string
    {
        $kept = session(self::HANDOFF_KEY, []);
        $kept = is_array($kept) ? $kept : [];
        unset($kept[$token]);
        $kept[$token] = $state;
        session([self::HANDOFF_KEY => array_slice($kept, -self::HANDOFF_KEEP, null, true)]);

        return $token;
    }

    /** X17.2: what the address says of this list: the conditions in force, and a token for the words that may not be in it. */
    private function keepAddress(): void
    {
        $where = $this->whereTree();
        $this->whereParam = $where === null ? '' : (string) json_encode($where, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $private = ['source' => $this->source, 'search' => trim($this->search), 'textFilters' => $this->sanitizeFilters($this->textFilters, true)];
        if ($private['search'] === '' && $private['textFilters'] === []) {
            $this->handoff = '';

            return;
        }
        if ($this->pivotState !== []) {
            $private['pivot'] = $this->pivotState;
        }
        $token = preg_match('/\A[A-Za-z0-9]{16}\z/', $this->handoff) === 1 ? $this->handoff : Str::random(16);
        if ((session(self::HANDOFF_KEY, [])[$token] ?? null) !== $private) {
            $this->putPrivate($token, $private);
        }
        $this->handoff = $token;
    }

    /** Puts back the search words and text filters a handoff stored for this account's session (a token of another source is ignored). */
    private function takeHandoff(): void
    {
        $token = $this->handoff;
        $this->handoff = '';
        if (preg_match('/\A[A-Za-z0-9]{16}\z/', $token) !== 1) {
            return;
        }
        $state = session(self::HANDOFF_KEY, [])[$token] ?? null;
        if (! is_array($state)) {
            $this->askNote = $this->isSummary() ? '' : __('lists.words_stay'); // a link from another session, or an old one

            return;
        }
        if (($state['source'] ?? null) !== $this->source) {
            return;
        }
        $this->search = mb_substr((string) ($state['search'] ?? ''), 0, 1000);
        $this->textFilters = $this->sanitizeFilters(is_array($state['textFilters'] ?? null) ? $state['textFilters'] : [], true);
        $this->pivotState = is_array($state['pivot'] ?? null) ? $state['pivot'] : [];
        if (isset($state['conditions'])) {
            $this->conditions = $this->cleanConditions($state['conditions']);
        }
    }

    /** «تلخيص» of the switch: the analysis with this list's source, cities, filters, conditions, search and grouping. */
    public function toSummary(): void
    {
        $this->enforce(false);
        $this->onPicked(fn () => $this->redirect($this->handoffUrl('analyze')));
    }

    /** "Edit filters" on the summary: the data page with the same state. */
    public function toData(): void
    {
        $this->redirect($this->handoffUrl('explore.index'));
    }

    /** After an action chose a view: a list belongs to the data page, a pivot or chart to the summary. */
    private function settleShow(): bool
    {
        if ($this->isSummary() && $this->show === 'list') {
            $this->redirect($this->handoffUrl('explore.index'));

            return true;
        }
        if (! $this->isSummary() && $this->show !== 'list') {
            $this->redirect($this->handoffUrl('analyze'));

            return true;
        }

        return false;
    }

    /** A saved view that stored a pivot or chart opens on the summary; a plain list opens on the data page. */
    public function applyView(int $id): void
    {
        // W4: a saved table or chart opens in the workbench by its id (it stays the open view there, for «حفظ» and «مكتبي»).
        $view = $this->isSummary() ? null : $this->visibleViews()->firstWhere('id', $id);
        if ($view !== null && SmartSearch::viewMode($view) !== 'records') {
            $this->redirect(route('analyze', ['locale' => app()->getLocale(), 'view' => $view->id]));

            return;
        }
        $this->traitApplyView($id);
        $this->settleShow();
    }

    private function normalizeSource(): void
    {
        $readable = $this->readable();
        if ($readable === []) {
            abort(403);
        }
        if (! isset($readable[$this->source])) {
            $this->source = array_key_first($readable);
        }
    }

    private function enforce(bool $report): void
    {
        $this->normalizeSource();
        $dataset = $this->dataset();
        $groupable = $dataset->groupable();
        $reset = false;
        if (! in_array($this->show, ExplorePresets::VIEWS, true)) {
            $this->show = 'list';
        }
        if ($this->isSummary() && $this->show === 'list') {
            $this->show = 'pivot'; // the summary always groups; the list is the data page
        }
        if (! isset($groupable[$this->rows])) {
            $reset = $reset || $this->rows !== '';
            $this->rows = isset($groupable['state']) ? 'state' : (string) array_key_first($groupable);
        }
        if ($this->columns !== '' && (! isset($groupable[$this->columns]) || $this->columns === $this->rows)) {
            $reset = true;
            $this->columns = '';
        }
        foreach (['rowGrain' => $this->rows, 'columnGrain' => $this->columns] as $property => $key) {
            $date = $key !== '' && $dataset->field($key)?->type === 'date';
            if (! $date) {
                $reset = $reset || $this->{$property} !== '';
                $this->{$property} = '';
            } elseif (! in_array($this->{$property}, Dataset::GRAINS, true)) {
                $this->{$property} = 'year';
            }
        }
        $measurable = $dataset->measurable();
        if (! in_array($this->measure, $this->measureTypes(), true)) {
            $reset = true;
            $this->measure = 'count';
        }
        if (in_array($this->measure, ReportSpec::FIELD_MEASURES, true)) {
            if (! isset($measurable[$this->measureField])) {
                $reset = $reset || $this->measureField !== '';
                $this->measureField = (string) array_key_first($measurable);
            }
        } else {
            $this->measureField = '';
        }
        if (! in_array($this->chart, self::CHARTS, true)) {
            $this->chart = 'bar';
        }
        if (! in_array($this->order, ReportResult::ORDERS, true)) {
            $this->order = 'default';
        }
        if (! in_array($this->top, ReportResult::TOPS, true)) {
            $this->top = 0;
        }
        if ($report && $reset) {
            $this->error = __('report_builder.invalid');
        }
    }

    /** @return list<string> */
    public function measureTypes(): array
    {
        return $this->dataset()->measurable() === [] ? ['count', 'distinct', 'share'] : ReportSpec::MEASURES;
    }

    /** The dataset changes: the pivot, the columns, the sort and the filters of the old one do not apply. */
    public function updatedSource(): void
    {
        $this->resetForSource();
        $this->enforce(false);
    }

    private function resetForSource(): void
    {
        $this->rows = $this->columns = $this->rowGrain = $this->columnGrain = $this->measureField = '';
        $this->measure = 'count';
        $this->order = 'default';
        $this->top = 0;
        $this->tableColumns = $this->tableSort = '';
        $this->search = '';
        $this->askNote = '';
        $this->conditions = ['join' => 'and', 'groups' => []];
        $this->columnError = null;
        $this->datasetInstance = null;
        $this->clearSmartFilters();
        $this->error = null;
        $this->resetPage();
    }

    public function updated(string $property): void
    {
        if ($property === 'source' || $property === 'perPage') {
            return;
        }
        $this->error = null;
        $this->enforce(true);
        $this->conditions = $this->cleanConditions($this->conditions);
        if ($property === 'search') {
            $this->askNote = '';
            $this->resetPage();
        }
    }

    /** Pivot or chart on the summary; asking the data page for one (or the summary for the list) opens the other page with this state. */
    public function setShow(string $show): void
    {
        if (in_array($show, ExplorePresets::VIEWS, true)) {
            $this->show = $show;
            $this->error = null;
            $this->settleShow() || $this->enforce(false);
        }
    }

    public function setChart(string $chart): void
    {
        $this->chart = in_array($chart, self::CHARTS, true) ? $chart : 'bar';
    }

    public function clearAll(): void
    {
        $this->resetForSource();
        $this->show = $this->isSummary() ? 'pivot' : 'list';
        $this->chart = 'bar';
        $this->enforce(false);
        $this->dispatch('ask-cleared', dataset: $this->source);
    }

    // ---------------------------------------------------------------- W4: the head of «البحث الذكي»

    /** The view switch: «سجلات» is this page; «جدول» and «رسم» open the workbench with this state. */
    public function setMode(string $mode): void
    {
        match ($mode) {
            'table' => $this->setShow('pivot'),
            'chart' => $this->setShow('chart'),
            default => null,
        };
    }

    /**
     * «أريد أن أرى» (X17.2): another source with the same search and every condition it also has; the ones it does not have are named. The old
     * one's columns and sort do not apply. Inside a section the source opens under its own section, so its tabs are the right ones.
     */
    public function setSource(string $key): void
    {
        $target = $this->readable()[$key] ?? null;
        if ($key === $this->source || $target === null) {
            return;
        }
        [$filters, $conditions, $dropped] = $this->carriedTo($target);
        $search = $this->search;
        $this->source = $key;
        $this->pivotState = [];
        $this->updatedSource();
        $this->search = $search;
        $this->filters = $this->sanitizeFilters($filters, false);
        $this->textFilters = $this->sanitizeFilters($filters, true);
        $this->conditions = $this->cleanConditions($conditions);
        $note = $dropped === [] ? '' : __('lists.dropped', ['names' => implode(app()->isLocale('en') ? ', ' : '، ', $dropped)]);
        if ($this->section !== '') {
            $this->section = Sections::sectionForSource($key) ?? '';
            $note !== '' && session()->flash('status', $note);
            $this->redirect($this->handoffUrl('explore.index'));

            return;
        }
        $this->askNote = $note;
    }

    /**
     * What of this list's conditions means the same in another source: the same field (key, type and name) with the same values. A
     * condition inside an "or" cannot leave alone (the rest would mean something else), so its whole group goes.
     *
     * @return array{0: array<string, array>, 1: array, 2: list<string>} the filters, the conditions draft, the names of what was left out
     */
    private function carriedTo(Dataset $target): array
    {
        $from = $this->dataset();
        $fits = function (string $key, string $op, array $values) use ($from, $target): bool {
            [$old, $new] = [$from->field($key), $target->filterable()[$key] ?? null];
            if ($old === null || $new === null || $old->type !== $new->type || $old->label() !== $new->label()) {
                return false;
            }
            if ($old->hasOptions() && array_diff_assoc(array_intersect_key($old->options(), array_flip($values)), $new->options()) !== []) {
                return false;
            }

            return $values === [] || QuerySpec::filterErrors($target, ['field' => $key, 'op' => $op, 'values' => $values]) === [];
        };
        $filters = [];
        $dropped = [];
        foreach ([...$this->sanitizeFilters($this->filters, false), ...$this->sanitizeFilters($this->textFilters, true)] as $key => $filter) {
            if ($key === Dataset::ROW) {
                continue; // picked rows belong to the list they were picked in
            }
            $fits($key, $filter['op'], array_map('strval', $filter['values'])) ? $filters[$key] = $filter : $dropped[] = (string) $from->field($key)?->label();
        }
        $labels = $this->conditions['groups'] === [] ? [] : array_map(fn (array $s) => $s['label'], $this->conditionBuilder()['subjects']);
        $relations = array_intersect_key($this->conditionRelations(), app(ReportItemEditor::class)->relations($this->account(), $target));
        $groups = [];
        $whole = true;
        foreach ($this->conditions['groups'] as $group) {
            $kept = array_values(array_filter($group['items'], fn (array $i) => str_starts_with($i['subject'], '@')
                ? isset($relations[substr($i['subject'], 1)]) : $fits($i['subject'], $i['op'], in_array($i['op'], ['in', 'not_in'], true) ? $i['values'] : [])));
            if (count($kept) < count($group['items'])) {
                $whole = false;
                $kept = $group['join'] === 'or' ? [] : $kept;
                foreach ($group['items'] as $item) {
                    in_array($item, $kept, true) || $dropped[] = $labels[$item['subject']] ?? '';
                }
            }
            $kept !== [] && $groups[] = [...$group, 'items' => $kept];
        }
        if (! $whole && $this->conditions['join'] === 'or') {
            $groups = [];
            array_push($dropped, ...array_values($labels));
        }

        return [$filters, ['join' => $this->conditions['join'], 'groups' => $groups], array_values(array_unique(array_filter($dropped)))];
    }

    // ---------------------------------------------------------------- X17.2: "funded" said plainly, and the states it holds

    /** Whether the list is narrowed to the funded projects (financed, finished, cancelled, closed): the page then says what that means. */
    private function saysFunded(): bool
    {
        return $this->source === 'projects' && ($this->filters['funded'] ?? null) === ['op' => 'in', 'values' => ['funded']];
    }

    /** One press of the "funded" line: only the projects whose state is Financed now, or all the funded ones again. */
    public function fundedStateOnly(bool $only = true): void
    {
        if ($this->saysFunded()) {
            $only ? $this->put($this->dataset()->field('state'), 'in', $this->stageStates()['financed'] ?? []) : $this->removeFilter('state');
        }
    }

    /**
     * The one box: the words read by the ask parser (every source). What it understands is added as chips (filters, project numbers as
     * the search); a grouping it names opens the workbench with it. When it understands nothing, the words are a plain search (a chip).
     */
    public function askWords(string $text = ''): void
    {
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
        $this->activeViewId = null;
        $this->resetPage();
        if ($result->isEmpty()) {
            $this->search = $text;
            $this->askEmpty = true;

            return;
        }
        try {
            $checked = QuerySpec::fromArray(['filters' => $result->filters])->validate($this->dataset());
        } catch (InvalidQuerySpec) {
            $this->error = __('explore.ask_invalid');

            return;
        }
        $this->putFilters($checked->filters);
        $added = array_column($checked->filters, 'field');
        $words = array_filter($this->filterBar()['chips'], fn (array $chip) => in_array($chip['key'], $added, true));
        $this->askRead = implode(app()->isLocale('en') ? ', ' : '، ', array_map(fn (array $chip) => $chip['label'].': '.$chip['summary'], $words));
        $terms = array_filter(SearchTerms::split($result->search), fn ($t) => preg_match('/\d{10,}/', $t) !== 1);
        if ($terms !== []) {
            $this->search = implode(', ', $terms);
        }
        if ($result->unknown !== []) {
            $this->askNote = __('ask.not_understood').' '.implode(app()->isLocale('en') ? ', ' : '، ', $result->unknown);
        }
        if ($result->report !== null) {
            $report = $result->report;
            $part = fn (mixed $v, string $key) => is_array($v) ? (string) ($v[$key] ?? '') : ($key === 'field' ? (string) $v : '');
            $this->rows = $part($report['rows'] ?? '', 'field');
            $this->rowGrain = $part($report['rows'] ?? '', 'grain');
            $this->columns = $part($report['columns'] ?? '', 'field');
            $this->columnGrain = $part($report['columns'] ?? '', 'grain');
            $measure = $report['measure'] ?? 'count';
            [$this->measure, $this->measureField] = is_array($measure) ? [(string) ($measure['type'] ?? 'count'), (string) ($measure['field'] ?? '')]
                : [...explode(':', (string) $measure, 2), ''];
            $this->pivotState = [];
            $this->show = 'pivot';
            $this->settleShow();

            return;
        }
        $this->enforce(true);
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->askNote = '';
        $this->resetPage();
    }

    /** «مسح» of the head: every filter, city and the search words (the columns stay). */
    public function clearFilters(): void
    {
        $this->search = '';
        $this->askNote = '';
        $this->error = null;
        $this->conditions = ['join' => 'and', 'groups' => []];
        $this->clearSmartFilters();
        $this->resetPage();
    }

    // ---------------------------------------------------------------- ready questions, drill-down, ask box

    /** One click: the preset's filters, rows, columns, measure and view replace the current setup (the dataset stays). */
    public function openQuestion(string $key): void
    {
        $preset = ExplorePresets::find($this->source, $key);
        if ($preset === null) {
            return;
        }
        $this->resetForSource();
        $this->show = $preset['view'];
        $this->rows = $preset['rows'];
        $this->rowGrain = $preset['rowGrain'];
        $this->columns = $preset['columns'];
        $this->columnGrain = $preset['columnGrain'];
        $this->measure = $preset['measure'];
        $this->measureField = $preset['measureField'];
        $this->chart = $preset['chart'];
        $this->putFilters($preset['filters']);
        $this->settleShow() || $this->enforce(true);
    }

    /**
     * A pivot cell: the list view with that cell's filters added to the current ones. $row / $col are group keys ('' = not set,
     * null = every row / column), $currency the slice of a money pivot. A key the dataset cannot read is ignored.
     */
    public function drill(?string $row = null, ?string $col = null, ?string $currency = null): void
    {
        if ($row === ReportResult::OTHERS) {
            return; // "the rest" of a largest-N view is not one value
        }
        $dataset = $this->dataset();
        $add = [];
        try {
            if ($row !== null && $this->rows !== '') {
                $add[$this->rows] = ReportDrill::constraint($dataset, $this->rows, $this->rowGrain ?: null, $row);
            }
            if ($col !== null && $this->columns !== '') {
                $add[$this->columns] = ReportDrill::constraint($dataset, $this->columns, $this->columnGrain ?: null, $col);
            }
        } catch (Throwable) {
            return; // a malformed date key from a tampered request
        }
        if ($currency !== null && $dataset->currencyField() !== null) {
            $add[$dataset->currencyField()] = ['op' => 'in', 'values' => [$currency]];
        }
        foreach ($add as $key => $filter) {
            $field = $dataset->field($key);
            if ($field === null || QuerySpec::filterErrors($dataset, ['field' => $key, 'op' => $filter['op'], 'values' => $filter['values']]) !== []) {
                return;
            }
        }
        foreach ($add as $key => $filter) {
            $field = $dataset->field($key);
            if ($field->type === 'text' || $field->sensitive) {
                continue; // groupable fields are never text
            }
            unset($this->textFilters[$key]);
            $this->filters[$key] = ['op' => $filter['op'], 'values' => array_map('strval', $filter['values'])];
        }
        $this->show = 'list';
        $this->activeViewId = null;
        $this->viewNotice = null;
        $this->resetPage();
        $this->settleShow(); // on the summary: the data page lists exactly that cell's rows
    }

    /** The ask box (another task) sends the question it understood: {dataset, spec: QuerySpec array, report?: {rows, columns, measure}}. */
    #[On('ask-applied')]
    public function applyAsk(string $dataset = '', array $spec = [], ?array $report = null): void
    {
        $readable = $this->readable();
        if (! isset($readable[$dataset])) {
            return;
        }
        try {
            $checked = QuerySpec::fromArray($spec)->validate($readable[$dataset]);
        } catch (InvalidQuerySpec) {
            $this->error = __('explore.ask_invalid');

            return;
        }
        $this->source = $dataset;
        $this->resetForSource();
        $this->show = 'list';
        $this->putFilters($checked->filters);
        // Project numbers the question named go to the search box; a long run of digits (a national number) is not kept.
        $terms = array_filter(SearchTerms::split((string) ($spec['search'] ?? '')), fn ($t) => preg_match('/\d{10,}/', $t) !== 1);
        $this->search = implode(', ', $terms);
        $sort = array_map(fn ($s) => ($s['dir'] === 'desc' ? '-' : '').$s['field'], $checked->sort);
        $this->tableSort = implode(',', $sort);
        if ($report !== null) {
            $rows = $report['rows'] ?? '';
            $columns = $report['columns'] ?? '';
            $measure = $report['measure'] ?? 'count';
            $this->rows = is_array($rows) ? (string) ($rows['field'] ?? '') : (string) $rows;
            $this->rowGrain = is_array($rows) ? (string) ($rows['grain'] ?? '') : '';
            $this->columns = is_array($columns) ? (string) ($columns['field'] ?? '') : (string) $columns;
            $this->columnGrain = is_array($columns) ? (string) ($columns['grain'] ?? '') : '';
            $this->measureField = is_array($measure) ? (string) ($measure['field'] ?? '') : '';
            $this->measure = is_array($measure) ? (string) ($measure['type'] ?? 'count') : (string) $measure;
            if (! is_array($measure) && str_contains($this->measure, ':')) {
                [$this->measure, $this->measureField] = explode(':', $this->measure, 2); // the parser writes "sum:amount"
            }
            $this->show = 'pivot';
        }
        // A question that groups ("projects by city") opens the summary with what it understood; one that only filters stays here.
        $this->settleShow() || $this->enforce(true);
    }

    /** @param list<array{field: string, op: string, values: list<mixed>}> $list already valid filters of the dataset */
    private function putFilters(array $list): void
    {
        $dataset = $this->dataset();
        foreach ($list as $filter) {
            $field = $dataset->field($filter['field']);
            if ($field === null || QuerySpec::filterErrors($dataset, $filter) !== []) {
                continue;
            }
            $value = ['op' => $filter['op'], 'values' => array_values($filter['values'])];
            if ($field->type === 'text' || $field->sensitive) {
                $this->textFilters[$field->key] = $value;
            } else {
                $this->filters[$field->key] = $value;
            }
        }
    }

    // ---------------------------------------------------------------- list: header sort and export

    /** X4 W2: the sources whose list export goes through their own export route; the others are streamed by WorkspaceListExport. */
    public const LIST_EXPORTS = ['projects', 'people', 'installments'];

    /** X5.5: the sources whose whole file is one of the full extracts: source => extract. */
    public const FULL_EXTRACTS = ['projects' => 'projects', 'people' => 'people', 'installments' => 'payments', 'family_members' => 'families'];

    /** What the export needs to rebuild this list on the server (the search never travels in an address). */
    protected function exportStateProperties(): array
    {
        return ['source', 'search', 'filters', 'textFilters', 'conditions'];
    }

    /** The search types and the family members have no list page that exports: the workspace streams their list itself. */
    private function exportsThroughWorkspace(): bool
    {
        return $this->dataset() instanceof SearchTypeDataset || $this->source === 'family_members';
    }

    public function canExportTable(): bool
    {
        if ($this->exportsThroughWorkspace()) {
            return app(WorkspaceListExport::class)->allowed($this->account(), $this->dataset());
        }

        return in_array($this->source, self::LIST_EXPORTS, true) && $this->traitCanExportTable();
    }

    protected function exportRoute(): string
    {
        return match ($this->source) {
            'people' => 'people.export',
            'installments' => 'payments.export',
            default => 'projects.export',
        };
    }

    /**
     * Hands the list to the dataset's own export route through ITS single-use token (the route re-checks the export capability per
     * city, audits "<dataset>.exported" and streams exactly the shown columns, filters and sort).
     */
    public function exportTable(string $format): void
    {
        $this->onPicked(fn () => $this->exportList($format)); // X17.2: the picked rows, or the whole list when none is picked
    }

    private function exportList(string $format): void
    {
        abort_unless(in_array($format, TableExport::FORMATS, true), 422);
        $account = $this->account();
        abort_unless($this->canExportTable(), 403);
        if ($this->exportsThroughWorkspace()) {
            // X4 W2b: no list page streams this source; the workspace does (WorkspaceListExport re-checks and audits).
            $token = app(WorkspaceListExport::class)->issue($account, [
                'dataset' => $this->source, 'format' => $format, 'spec' => $this->tableSpec()->toArray(), 'columns' => $this->visibleColumns(),
                'search' => $this->search, 'where' => $this->whereTree(),
            ]);
            $this->redirect(route('data.list-export', ['locale' => app()->getLocale(), 'token' => $token]));

            return;
        }
        // Rebuilt on the server by this same page, so the file holds exactly the listed rows (filters, conditions, search).
        $state = [];
        foreach ($this->exportStateProperties() as $property) {
            $state[$property] = $this->{$property};
        }
        $token = Str::random(40);
        Cache::put('dataset-export:'.$token, [
            'account' => $account->id, 'component' => self::class, 'format' => $format,
            'state' => $state, 'columns' => $this->visibleColumns(), 'sort' => $this->sortList(),
        ], now()->addMinutes(5));
        $this->redirect(route($this->exportRoute(), ['locale' => app()->getLocale(), 'token' => $token]));
    }

    /**
     * X5.5 "download all" for a search type: every row and every column of the source for the permitted cities, whatever the screen
     * narrows. The four main sources post to their full extract instead (FULL_EXTRACTS, DataDownloadController).
     */
    public function exportAll(string $format): void
    {
        abort_unless(in_array($format, TableExport::FORMATS, true), 422);
        $account = $this->account();
        $dataset = $this->dataset();
        abort_if(isset(self::FULL_EXTRACTS[$this->source]), 404);
        abort_unless(app(WorkspaceListExport::class)->allowed($account, $dataset), 403);
        $token = app(WorkspaceListExport::class)->issue($account, [
            'dataset' => $this->source, 'format' => $format, 'spec' => [], 'columns' => array_keys($dataset->columns()), 'search' => '',
        ]);
        $this->redirect(route('data.list-export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    /**
     * X5.5: what the search page offers to download for the source on screen. `seen` follows the screen (list or pivot); `all` is the
     * whole source for the permitted cities (an extract posts, a search type calls exportAll); `forms` are the application forms.
     *
     * @return array{seen: ?string, seen_rows: ?int, all: ?array{extract: ?string, rows: int}, forms: bool}
     */
    private function downloads(?int $listRows): array
    {
        $account = $this->account();
        $extracts = app(FullExtract::class);
        $key = self::FULL_EXTRACTS[$this->source] ?? null;
        $all = null;
        if ($key !== null) {
            if ($extracts->allowed($account, $key)) {
                $all = ['extract' => $key, 'rows' => (int) $extracts->size($account, $key)];
            }
        } elseif (app(WorkspaceListExport::class)->allowed($account, $this->dataset())) {
            $all = ['extract' => null, 'rows' => app(WorkspaceListExport::class)->size($account, $this->dataset())];
        }
        $seen = match (true) {
            $this->show === 'list' => $this->canExportTable() ? 'list' : null,
            default => $this->canExportReport() ? 'report' : null,
        };

        return ['seen' => $seen, 'seen_rows' => $this->show === 'list' ? $listRows : null, 'all' => $all,
            'forms' => $this->source === 'projects' && $extracts->allowed($account, 'applications')];
    }

    // ---------------------------------------------------------------- pivot export (the report builder's token)

    public function canExportReport(): bool
    {
        return app(ReportExport::class)->allowed($this->account(), $this->source);
    }

    private function specFromState(): ReportSpec
    {
        return new ReportSpec(
            $this->rows, $this->rowGrain === '' ? null : $this->rowGrain,
            $this->columns === '' ? null : $this->columns, $this->columnGrain === '' ? null : $this->columnGrain,
            $this->measure, $this->measureField === '' ? null : $this->measureField, $this->querySpec(),
            where: $this->isSummary() ? null : $this->whereTree(), // run() computes no conditions; the retired summary never holds any
        );
    }

    public function exportReport(string $format): void
    {
        abort_unless(in_array($format, TableExport::FORMATS, true), 422);
        $account = $this->account();
        $this->enforce(false);
        abort_unless($this->canExportReport(), 403);
        $spec = $this->specFromState();
        try {
            $spec->validate($this->dataset());
        } catch (InvalidQuerySpec) {
            abort(422);
        }
        $token = Str::random(40);
        Cache::put(ReportExport::TOKEN_PREFIX.$token, ['account' => $account->id, 'format' => $format, 'dataset' => $this->source, 'spec' => $spec->toArray(), 'search' => $this->search], now()->addMinutes(5));
        $this->redirect(route('reports.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    // ---------------------------------------------------------------- render

    /** Audited once per distinct set of fields and view (never values). */
    private function audit(ReportSpec $spec): void
    {
        $signature = implode('|', [$this->source, $this->show, $this->rows, $this->rowGrain, $this->columns, $this->columnGrain, $this->measure, $this->measureField, implode(',', $spec->fieldKeys())]);
        if ($signature === $this->auditedSignature) {
            return;
        }
        $this->auditedSignature = $signature;
        app(AccountAuditTrail::class)->record($this->account()->id, 'reports.statistics', 'succeeded', decision: implode('/', array_filter([
            'explore', 'ds:'.$this->source, 'view:'.$this->show, 'rows:'.$this->rows, $this->columns !== '' ? 'cols:'.$this->columns : null,
            'm:'.$this->measure.($this->measureField !== '' ? '.'.$this->measureField : ''), 'fields:'.implode('.', $spec->fieldKeys()),
        ])));
    }

    /**
     * The public website's two figures (owner, December 2026): funded projects are the financed, finished, cancelled and closed ones;
     * sustainable are the financed and finished ones whose funding is at least nine months old (the website's own rule).
     *
     * @return list<array{label: string, total: float, hint: string}>
     */
    private function fundedTotals(): array
    {
        $states = DB::table('project_state_history as h')->join('project_states as s', 's.id', '=', 'h.project_state_id')
            ->where('h.is_current', true)->whereNull('h.deleted_at')
            ->whereIn('h.project_id', $this->filteredQuery()->toBase()->reorder()->select('projects.id'));
        $funded = (clone $states)->whereIn('s.name_en', ['Financed', 'Finished', 'Canceled', 'Closed'])->count();
        if ($funded === 0) {
            return [];
        }
        $cutoff = now()->subMonths(9)->toDateString();
        $sustainable = (clone $states)->whereIn('s.name_en', ['Financed', 'Finished'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('loans as l')->whereColumn('l.project_id', 'h.project_id')->whereNull('l.deleted_at')->where('l.taken_on', '>', $cutoff))
            ->count();

        return [
            ['label' => __('data.funded_projects'), 'total' => (float) $funded, 'hint' => __('data.funded_projects_hint')],
            ['label' => __('data.sustainable_projects', ['rate' => (int) round($sustainable * 100 / $funded)]), 'total' => (float) $sustainable, 'hint' => __('data.sustainable_projects_hint')],
        ];
    }

    /** @return array{count: int, money: list<array{field: string, label: string, currency: string, total: float}>} */
    private function kpis(?int $count = null): array
    {
        $dataset = $this->dataset();
        $count ??= (int) $this->filteredQuery()->toBase()->reorder()->count();
        $money = [];
        $currency = $dataset->currencyField() === null ? null : $dataset->field($dataset->currencyField());
        if ($currency !== null && $count > 0) {
            foreach ($dataset->measurable() as $field) {
                if ($field->type !== 'money' || ($dataset->kpiMoney() !== null && ! in_array($field->key, $dataset->kpiMoney(), true))) {
                    continue;
                }
                $rows = $this->filteredQuery()->toBase()->reorder()
                    ->select(DB::raw("{$currency->sql} as kpi_cur"))->selectRaw("SUM({$field->sql}) as kpi_sum")
                    ->groupBy('kpi_cur')->orderBy('kpi_cur')->get();
                foreach ($rows as $row) {
                    if ($row->kpi_cur !== null) {
                        $money[] = ['field' => $field->key, 'label' => $field->label(), 'currency' => (string) $row->kpi_cur, 'total' => (float) $row->kpi_sum];
                    }
                }
            }
        }

        return ['count' => $count, 'money' => $money];
    }

    /** @return array{reach: ?array, kpis: array} the numbers of figures(); $count when the page of rows already knows it */
    private function totals(?int $count = null): array
    {
        return ['reach' => $this->source === 'projects' ? app(ReachCounter::class)->count($this->filteredQuery()) : null, 'kpis' => $this->kpis($count)];
    }

    /**
     * The totals of the rows the query holds: for projects the three counting units and the website's two figures, for the other sources
     * the count and the money per currency (never added across currencies). The same figures serve the whole list and the picked rows.
     *
     * @return list<array{key: ?string, label: string, value: string, hint: ?string}>
     */
    private function figures(array $totals): array
    {
        $number = fn (float|int $n) => number_format((float) $n, fmod((float) $n, 1.0) === 0.0 ? 0 : 2);
        $out = [];
        if ($this->source === 'projects') {
            foreach (['projects', 'beneficiaries', 'reached'] as $key) {
                $out[] = ['key' => $key, 'label' => __('hc.reach_'.$key), 'value' => $number($totals['reach'][$key]), 'hint' => __('hc.reach_'.$key.'_def')];
            }
            foreach ($this->fundedTotals() as $total) {
                $out[] = ['key' => null, 'label' => $total['label'], 'value' => $number($total['total']), 'hint' => $total['hint']];
            }

            return $out;
        }
        $kpis = $totals['kpis'];
        $out[] = ['key' => null, 'label' => __('lists.count_label'), 'value' => $number($kpis['count']), 'hint' => null];
        foreach ($kpis['money'] as $money) {
            $out[] = ['key' => null, 'label' => $money['label'], 'value' => $number($money['total']).' '.($money['currency'] === 'SYP' ? __('lists.syp') : $money['currency']), 'hint' => null];
        }

        return $out;
    }

    /** X17.2: the same totals for the rows picked in the browser (no redraw). */
    #[Renderless]
    public function pickedFigures(): array
    {
        return $this->picking() ? ($this->onPicked(fn () => $this->figures($this->totals())) ?? []) : [];
    }

    protected function pickScope(): string
    {
        return (string) json_encode([$this->source, $this->sanitizeFilters($this->filters, false), $this->sanitizeFilters($this->textFilters, true), trim($this->search), $this->whereTree()]);
    }

    /**
     * Every condition in force as a chip (<x-list.conditions>): the search words, the filters, then the AND conditions one by one. Conditions
     * joined by "or" are one chip, because taking one out changes what the others mean.
     *
     * @return array{chips: list<array{key: string, label: string, summary: string, remove: string, edit: ?string}>, conditions: list<array{label: string, summary: string}>|null, count: int}
     */
    private function conditionChips(array $filterChips, array $builder): array
    {
        $chips = [];
        if (trim($this->search) !== '') {
            $chips[] = ['key' => 'search', 'label' => __('lists.search_chip'), 'summary' => $this->search, 'remove' => 'clearSearch', 'edit' => null];
        }
        foreach ($filterChips as $chip) {
            $chips[] = [...$chip, 'remove' => "removeFilter('{$chip['key']}')", 'edit' => $chip['key'] === Dataset::ROW ? null : "\$wire.openFilter('{$chip['key']}')"];
        }
        $groups = $builder['draft']['groups'];
        $items = array_merge(...array_column($groups, 'items'), ...[[]]);
        $or = (count($groups) > 1 && $builder['draft']['join'] === 'or') || array_filter($groups, fn (array $g) => $g['join'] === 'or' && count($g['items']) > 1) !== [];
        if ($or) {
            $names = array_values(array_unique(array_map(fn (array $i) => $builder['subjects'][$i['subject']]['label'] ?? '', $items)));
            $chips[] = ['key' => 'conditions', 'label' => __('lists.joined_or'), 'summary' => implode(app()->isLocale('en') ? ', ' : '، ', $names), 'remove' => 'clearConditions', 'edit' => ''];

            return ['chips' => $chips, 'conditions' => $this->whereTree() === null ? [] : null, 'count' => count($items)];
        }
        $said = [];
        foreach ($groups as $g => $group) {
            foreach ($group['items'] as $i => $item) {
                $subject = $builder['subjects'][$item['subject']] ?? ['label' => '', 'ops' => [], 'options' => [], 'type' => null];
                $complete = $this->conditionApplies($item);
                $words = $this->conditionSummary($item, $subject);
                $chips[] = ['key' => "c{$g}-{$i}", 'label' => $subject['label'], 'summary' => $complete ? $words : __('lists.incomplete'), 'remove' => "removeCondition({$g}, {$i})", 'edit' => ''];
                $complete && $said[] = ['label' => $subject['label'], 'summary' => $words];
            }
        }

        return ['chips' => $chips, 'conditions' => $said, 'count' => count($said)];
    }

    /** Whether one condition of the panel is complete, so it narrows the list. */
    private function conditionApplies(array $item): bool
    {
        $all = $this->conditions;
        $this->conditions = ['join' => 'and', 'groups' => [['join' => 'and', 'items' => [$item]]]];
        $applies = $this->whereTree() !== null;
        $this->conditions = $all;

        return $applies;
    }

    private function conditionSummary(array $item, array $subject): string
    {
        $names = array_map(fn ($v) => $subject['options'][$v] ?? $v, $item['values']);
        $what = count($names) > 2 ? implode('، ', array_slice($names, 0, 2)).' +'.(count($names) - 2) : implode('، ', $names);
        if ($item['from'] !== '' || $item['to'] !== '') {
            $what = trim($item['from'].($item['to'] !== '' ? ' – '.$item['to'] : ''));
        }

        return $item['op'] === 'in' ? $what : trim(($subject['ops'][$item['op']] ?? '').' '.$what);
    }

    /**
     * How a row reads as a phone card: the name, "project • number" under it and the state; the other columns show only when the person
     * chose the columns.
     *
     * @return array{title: string, sub: list<string>, state: ?string, all: bool}
     */
    private function card(): array
    {
        $columns = $this->visibleColumns();
        $first = fn (array $keys) => array_values(array_intersect($keys, $columns))[0] ?? null;
        $title = $first(['beneficiary', 'member', 'person', 'name', 'head']) ?? $columns[0];
        $state = $first(['state', 'status', 'result']);
        $sub = array_slice(array_values(array_diff(array_intersect(['name', 'project', 'head', 'number', 'project_number', 'amount', 'due_on', 'relation', 'family_number', 'visit_date', 'date'], $columns), [$title])), 0, 3);
        if (count($sub) < 2 && $title !== 'city' && in_array('city', $columns, true)) {
            $sub[] = 'city';
        }
        if ($sub === []) {
            $sub = array_slice(array_values(array_diff($columns, array_filter([$title, $state]))), 0, 2);
        }

        return ['title' => $title, 'sub' => $sub, 'state' => $state, 'all' => $this->tableColumns !== ''];
    }

    /** @return list<array{label: string, href: string}> «أريد أن أرى»: the lists that are pages of their own, for who may open them */
    private function ownPages(): array
    {
        $cities = array_map('intval', ($this->filters['city']['op'] ?? null) === 'in' ? $this->filters['city']['values'] : []);
        $pages = ['families.index' => ['families.view_families', ['people.view'], 'city'], 'finance.purchases' => ['hc.nav_purchases', ['applications.view', 'purchasing.view'], 'cities']];
        $out = [];
        foreach ($pages as $route => [$label, $capabilities, $param]) {
            if (app(AccountAccess::class)->citiesWithAll($this->account(), $capabilities)->isNotEmpty()) {
                $out[] = ['label' => __($label), 'href' => route($route, ['locale' => app()->getLocale(), ...($cities === [] ? [] : [$param => $cities])])];
            }
        }

        return $out;
    }

    /**
     * X4 W2 "how is this calculated": the source, the cities covered, every condition in force, the grouping and the measure's formula
     * in plain words, and what is never dropped or mixed. Built from the validated state only (field labels, never values typed as text).
     *
     * @return array{source: string, cities: string, filters: list<string>, view: string, measure: ?string, notes: list<string>}
     */
    private function calculation(ReportSpec $spec, mixed $result, array $chips): array
    {
        $dataset = $this->dataset();
        $en = app()->isLocale('en');
        $cities = DB::table('cities')->whereIn('id', $this->cities())->orderBy('id')->get(['name_ar', 'name_en'])
            ->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->implode($en ? ', ' : '، ');
        $filters = array_map(fn ($chip) => $chip['label'].': '.$chip['summary'], $chips);
        if (trim($this->search) !== '') {
            $filters[] = __('data.calc_search'); // the words themselves are not repeated
        }
        if (($words = $this->conditionWords()) !== []) {
            $filters[] = __('pivot.conditions').': '.implode($en ? ', ' : '، ', $words);
        }
        $notes = [];
        if ($this->show === 'list') {
            $view = __('data.calc_list');
            $measure = null;
        } else {
            $label = fn (string $key, string $grain) => ($dataset->field($key)?->label() ?? $key).($grain !== '' ? ' ('.__('report_builder.grain_'.$grain).')' : '');
            $view = __('data.calc_rows', ['field' => $label($this->rows, $this->rowGrain)])
                .($this->columns !== '' ? ' '.__('data.calc_columns', ['field' => $label($this->columns, $this->columnGrain)]) : '');
            $measure = __('data.measure_def.'.$this->measure, ['field' => $this->measureField !== '' ? ($dataset->field($this->measureField)?->label() ?? '') : '']);
            $notes[] = __('data.calc_not_set');
            if ($result !== null && $result->byCurrency()) {
                $notes[] = __('data.calc_money');
            }
            if ($this->measureField === 'beneficiaries') {
                $notes[] = __('data.beneficiaries_sum_note');
            }
        }
        if ($this->source === 'family_members') {
            $notes[] = __('data.family_members_export_hint');
        }

        return ['source' => $dataset->label(), 'cities' => $cities, 'filters' => $filters, 'view' => $view, 'measure' => $measure, 'notes' => $notes];
    }

    /** @return array<string, array<string, string>> search page group => [source key => label], in the Search page's order */
    private function searchSources(): array
    {
        $out = array_fill_keys(SearchModes::GROUPS, []);
        foreach ($this->readable() as $key => $dataset) {
            // A source a main one covers is listed only while it is open (an old address or saved view), so the switch can show it.
            $shown = (DatasetRegistry::listed($key) && ! in_array($key, DatasetRegistry::MOVED, true)) || $key === $this->source;
            $shown && $dataset->group() !== '' && $out[$dataset->group()][$key] = $dataset->label();
        }

        return array_filter($out);
    }

    // ---------------------------------------------------------------- X6.4: the summary as an item of a report document

    /** The session key of a summary waiting to be added to a report document: token => {item, notes}. */
    public const DOCUMENT_KEY = 'reports.incoming';

    /** The session key of the report the builder sent the person from ("a result from the data page"): {id}. */
    public const TARGET_KEY = 'reports.target';

    /** How many of the person's own reports the "Add to a report" menu lists. */
    public const MENU_REPORTS = 8;

    /**
     * X8.5c: the "Add to a report" menu of both pages: null for an account that may not open the report documents, else the report
     * the builder sent the person from (still the person's own), and the person's own reports, newest first.
     *
     * @return array{target: ?array{id: int, name: string}, reports: list<array{id: int, name: string}>, more: bool}|null
     */
    private function reportMenu(): ?array
    {
        return self::reportMenuFor($this->account());
    }

    /** The "Add to a report" menu for an account (also the analysis workbench's, App\Livewire\PivotWorkbench). */
    public static function reportMenuFor(WebAccount $account): ?array
    {
        if (! app(ReportStore::class)->allowed($account)) {
            return null;
        }
        $own = Report::query()->where('account_id', $account->id)->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(self::MENU_REPORTS + 1)->get(['id', 'name']);
        $targetId = session(self::TARGET_KEY.'.id');
        $target = is_int($targetId) ? Report::query()->where('account_id', $account->id)->find($targetId, ['id', 'name']) : null;

        return [
            'target' => $target === null ? null : ['id' => (int) $target->id, 'name' => (string) $target->name],
            'reports' => $own->take(self::MENU_REPORTS)->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name])->all(),
            'more' => $own->count() > self::MENU_REPORTS,
            'basket' => app(ReportBasket::class)->count($account),
        ];
    }

    /** Kept for the first version of the button: a new report. */
    public function addToDocument(): void
    {
        $this->addToReport(null);
    }

    /**
     * "Add to a report" (X8.5c): this result as one page of a new report (no id) or at the end of one of the person's OWN reports,
     * checked again here and when the Reports page takes it. Data definition only (source, field keys, lookup ids, counts): the
     * search words and name / national number / mobile filters are never carried, and the answer is checked by ReportDefinition.
     * The data page adds the count of its rows with the same filters grouped by a default dimension; the summary adds itself.
     */
    public function addToReport(int|string|null $id = null): void
    {
        $this->onPicked(fn () => $this->addListToReport($id)); // X17.2: the picked rows, or the whole list when none is picked
    }

    private function addListToReport(int|string|null $id): void
    {
        $account = $this->account();
        abort_unless(app(ReportStore::class)->allowed($account), 403);
        $target = null;
        if ($id !== null && $id !== '') {
            abort_unless(is_int($id) || preg_match('/\A\d{1,9}\z/', $id) === 1, 404);
            $target = Report::query()->where('account_id', $account->id)->find((int) $id, ['id']);
            abort_if($target === null, 403);
        }
        $this->enforce(false);
        $dataset = $this->dataset();
        $notes = [];
        $filters = [];
        $carried = [];
        foreach ($this->querySpec()->filters as $filter) {
            $field = $dataset->field($filter['field']);
            if ($field === null || ($field->key !== Dataset::ROW && ($field->key === 'city' || $field->type === 'text' || $field->sensitive || $field->contact))) {
                if ($field?->key === 'city') {
                    // The summary leaves the cities to the report; the data page's cities start a new report.
                    if ($this->isSummary() || $target !== null) {
                        $notes[] = __('reports_page.question_city');
                    }
                    if (! $this->isSummary()) {
                        $carried[] = 'city';
                    }
                } else {
                    $notes[] = __('reports_page.question_dropped');
                }

                continue;
            }
            $filters[] = $filter;
            $carried[] = $field->key;
        }
        if (trim($this->search) !== '') {
            $notes[] = __('reports_page.question_dropped');
        }
        $label = fn (string $key) => $dataset->field($key)?->label() ?? $key;
        $cities = [];
        [$rows, $rowGrain, $columns, $columnGrain, $measure, $measureField] = [$this->rows, $this->rowGrain, $this->columns, $this->columnGrain, $this->measure, $this->measureField];
        if (! $this->isSummary()) {
            // A city filter is the report's own parameter: a new report takes it; an existing one keeps its cities (said in the note).
            $city = $this->sanitizeFilters($this->filters, false)['city'] ?? null;
            $cities = $city !== null && $city['op'] === 'in' ? array_values(array_map('intval', $city['values'])) : [];
            $dimension = $this->defaultDimension($dataset);
            if ($dimension === null) {
                $this->error = __('data.summary_not_addable');

                return;
            }
            [$rows, $rowGrain, $columns, $columnGrain, $measure, $measureField] = [$dimension, '', '', '', 'count', ''];
        }
        $measureLabel = $measure === 'count' ? __('reports_page.count_of', ['source' => $dataset->label()])
            : __('report_builder.measure_'.$measure).($measureField !== '' ? ' · '.$label($measureField) : '');
        $where = $this->isSummary() ? null : $this->whereTree();
        $data = function (array $with) use (&$where, $rows, $rowGrain, $columns, $columnGrain, $measure, $measureField, $measureLabel): array {
            return array_filter([
                'source' => $this->source,
                'rows' => array_filter(['field' => $rows, 'grain' => $rowGrain ?: null]),
                'columns' => $columns === '' ? null : array_filter(['field' => $columns, 'grain' => $columnGrain ?: null]),
                'measures' => [array_filter(['type' => $measure, 'field' => $measureField ?: null,
                    'label' => mb_substr($measureLabel, 0, ReportDefinition::MAX_LABEL)])],
                'filters' => $with === [] ? null : $with,
                'where' => $where,
            ], fn ($v) => $v !== null);
        };
        $title = mb_substr(__('reports_page.question_title', ['measure' => $measureLabel, 'rows' => $label($rows)])
            .($columns !== '' ? ' · '.$label($columns) : ''), 0, ReportDefinition::MAX_TITLE);
        $kind = $this->isSummary() && $this->show === 'chart' ? (in_array($this->chart, ['pie', 'doughnut'], true) ? 'pie' : 'bar') : 'table';
        $make = fn (array $with): array => $kind === 'table'
            ? ['type' => 'table', 'title' => $title, 'data' => $data($with)]
            : ['type' => 'chart', 'chart' => $kind, 'title' => $title, 'data' => $data($with)];
        $definition = app(ReportDefinition::class);
        $valid = function (array $page) use ($definition): bool {
            try {
                $definition->validate([$page]);

                return true;
            } catch (ValidationException) {
                return false;
            }
        };
        $words = function (array $keys): array {
            $out = [];
            foreach ($this->filterBar()['chips'] as $chip) {
                in_array($chip['key'], $keys, true) && $out[] = $chip['label'].': '.$chip['summary'];
            }

            return $out;
        };
        $page = function (array $with, array $keys) use ($make, $words, $dataset, &$where): array {
            $said = $words($keys);
            if ($where !== null) {
                $said[] = __('pivot.conditions').': '.implode(app()->isLocale('en') ? ', ' : '، ', $this->conditionWords());
            }
            $pageTitle = mb_substr($dataset->label().($said === [] ? '' : ' · '.implode(' · ', $said)), 0, ReportDefinition::MAX_TITLE);
            $from = mb_substr(__('reports_page.came_from_data').' · '.$dataset->label().($said === [] ? '' : ' · '.implode(' · ', $said)), 0, ReportDefinition::MAX_TEXT);

            return ['title' => $pageTitle, 'from' => $from, 'item' => $make($with)];
        };
        $built = $page($filters, $carried);
        $try = fn (array $b) => $valid(['type' => 'page', 'title' => $b['title'], 'items' => [$b['item'], ['type' => 'note', 'text' => $b['from']]]]);
        if (! $try($built)) {
            // The words did not pass (a number that looks like a contact one): the title is the source's name, the note is left out.
            $built['title'] = $dataset->label();
            $built['from'] = '';
            if (! $valid(['type' => 'page', 'title' => $built['title'], 'items' => [$built['item']]])) {
                if ($filters === [] && $where === null) {
                    $this->error = __('data.summary_not_addable');

                    return;
                }
                $where = null;
                $built = $page([], []);
                $notes[] = __('reports_page.question_dropped');
                if (! $valid(['type' => 'page', 'title' => 'q', 'items' => [$built['item']]])) {
                    $this->error = __('data.summary_not_addable');

                    return;
                }
            }
        }
        $payload = ['item' => $built['item'], 'notes' => array_values(array_unique($notes)), 'report' => $target?->id];
        if (! $this->isSummary()) {
            $payload += ['page_title' => $built['title'], 'from' => $built['from'], 'cities' => $cities];
        }
        if ($this->toBasket) {
            $this->putInBasket($payload);

            return;
        }
        $token = Str::random(16);
        $kept = session(self::DOCUMENT_KEY, []);
        $kept = is_array($kept) ? $kept : [];
        $kept[$token] = $payload;
        session([self::DOCUMENT_KEY => array_slice($kept, -self::HANDOFF_KEEP, null, true)]);
        session()->forget(self::TARGET_KEY);
        $this->redirect(route('reports.documents', ['locale' => app()->getLocale(), 'add' => $token, ...($target === null ? [] : ['r' => $target->id])]));
    }

    /** The field a count from the data page is grouped by: the city when the person has several, else the status, else the first one. */
    private function defaultDimension(Dataset $dataset): ?string
    {
        $groupable = $dataset->groupable();
        $several = count($this->cities()) > 1;
        foreach ([...($several ? ['city'] : []), 'state', 'status'] as $key) {
            if (isset($groupable[$key]) && $groupable[$key]->type !== 'date') {
                return $key;
            }
        }
        foreach ($groupable as $key => $field) {
            if ($field->type !== 'date') {
                return $key;
            }
        }

        return array_key_first($groupable);
    }

    /**
     * What the list pieces draw (X17.2): the title sentence and the count, the chips, the totals, the "funded" line, the phone cards and
     * the pages «أريد أن أرى» opens. It also settles the picked rows and the address.
     */
    private function listParts(array $filterChips, int $total, array $totals): array
    {
        $this->keepPicked();
        $this->keepAddress();
        $builder = $this->conditionBuilder();
        ['chips' => $chips, 'conditions' => $conditions, 'count' => $count] = $this->conditionChips($filterChips, $builder);
        $dataset = $this->dataset();
        $filters = array_map(fn (array $f) => ['op' => $f['op'], 'values' => $f['values']], array_column($this->querySpec()->filters, null, 'field'));

        return [
            'title' => ListTitle::make($dataset, $filters, $filterChips, $this->search, $conditions, $count),
            'count' => ListTitle::count($dataset, $total),
            'chips' => $chips,
            'builder' => $builder,
            'figures' => $this->figures($totals),
            'funded' => $this->saysFunded() ? ($this->activeStage() === 'financed' ? 'state' : 'all') : null,
            'card' => $this->card(),
            'currency' => $dataset->currencyField() === null ? null : 'row_currency', // selected on every row (render())
            'read' => $this->askRead,
            'pages' => $this->ownPages(),
        ];
    }

    public function render(): View
    {
        $account = $this->account();
        $dataset = $this->dataset();
        $spec = $this->specFromState();
        $result = null;
        $errors = $spec->errors($dataset);
        if ($errors === [] && $this->show !== 'list') {
            $result = app(ReportQuery::class)->run($account, $dataset, $spec, [], $this->search)->ordered($this->order, $this->top);
        }
        if ($errors === []) {
            $this->audit($spec);
        }
        $rows = null;
        if ($this->show === 'list') {
            $query = $this->tableQuery();
            if ($dataset->currencyField() !== null) {
                $query->addSelect(DB::raw($dataset->field($dataset->currencyField())->sql.' as row_currency')); // whatever the columns: it heads the amounts
            }
            $rows = $query->toBase()->paginate($this->perPage());
        }
        $filterBar = $this->filterBar();
        $totals = $this->isSummary() ? ['reach' => null, 'kpis' => $this->kpis()] : $this->totals($rows?->total());
        $list = $this->isSummary() ? null : $this->listParts($filterBar['chips'], (int) $rows?->total(), $totals);
        $downloads = $this->isSummary() ? null : $this->downloads($rows?->total());
        $cityChips = $this->cityChips();
        $chosenCities = ($this->filters['city']['op'] ?? null) === 'in' ? array_map('strval', $this->filters['city']['values']) : [];
        $chips = array_values(array_filter($filterBar['chips'], fn ($c) => $c['key'] !== 'city' || count($cityChips) < 2)); // the city menu shows them

        return view($this->isSummary() ? 'livewire.report-summary' : 'livewire.explore-page', [
            'downloads' => $downloads,
            'list' => $list,
            // W4: the head of «البحث الذكي» (the same partial as the workbench's).
            'head' => $this->isSummary() ? null : [
                'mode' => 'records', 'source' => $this->source, 'summary' => false,
                'sources' => ['datasets' => array_map(fn (Dataset $d) => $d->label(), array_filter($this->readable(), fn (Dataset $d) => $d->group() === '')), 'searchSources' => $this->searchSources()],
                'coveredBy' => ($main = DatasetRegistry::UNLISTED[$this->source] ?? null) !== null && isset($this->readable()[$main]) ? $main : null,
                'chips' => $chips, 'search' => $this->search, 'askNote' => $this->askNote,
                'placeholder' => $this->source === 'projects' ? __('data.search_projects_ask') : __('data.search_any_ask'),
                'cities' => $cityChips, 'chosen' => $chosenCities, 'total' => (int) ($rows?->total() ?? 0), 'showTotal' => false, // the figures and the pages count them
                'filterBar' => $filterBar, 'views' => $filterBar['views'], 'saved' => SmartSearch::saved($account),
                'export' => ($downloads['seen'] ?? null) || ($downloads['all'] ?? null) || ($downloads['forms'] ?? false) ? 'dialog' : null,
            ],
            // The projects source is also the requests list: it opens a new application for who may write one.
            'canAddRequest' => $this->source === 'projects' && ! $this->isSummary() && app(ApplicationService::class)->cities($account) !== [],
            'canAddPerson' => $this->source === 'people' && ! $this->isSummary() && app(PeopleService::class)->cityIds($account, 'people.manage') !== [],
            // X16: the people list keeps its two tabs, with and without projects.
            'projectTabs' => $this->source === 'people' && ! $this->isSummary() ? $this->projectTabs() : [],
            'calc' => $this->calculation($spec, $result, $filterBar['chips']),
            'datasets' => array_map(fn (Dataset $d) => $d->label(), array_filter($this->readable(), fn (Dataset $d) => $d->group() === '')),
            // X4 W2b part 2: the search types, grouped as on the Search page.
            'searchSources' => $this->searchSources(),
            // An unlisted source opened by key: the main source that holds the same data, when the account reads it.
            'coveredBy' => ($main = DatasetRegistry::UNLISTED[$this->source] ?? null) !== null && isset($this->readable()[$main]) ? $main : null,
            'inSearch' => $dataset->group() !== '',
            'groupable' => array_map(fn ($f) => ['label' => $f->label(), 'date' => $f->type === 'date'], $dataset->groupable()),
            'measurable' => array_map(fn ($f) => $f->label().($f->type === 'money' ? ' ('.__('report_builder.per_currency').')' : ''), $dataset->measurable()),
            'measureTypes' => $this->measureTypes(),
            // X6.4: the ready summaries are the summary's; a ready question that only filters a list belongs to the data page's filters.
            'questions' => $this->isSummary() ? array_values(array_filter(ExplorePresets::for($this->source), fn (array $q) => $q['view'] !== 'list')) : [],
            'axes' => $this->isSummary() ? ExplorePresets::axes($this->source) : [],
            'canExport' => $this->isSummary() && $this->canExportReport(),
            // X4: projects, beneficiaries and people reached for exactly the filtered projects; the count and money per currency for the others.
            ...$totals,
            'rowsPage' => $rows,
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
            'result' => $result,
            'pivots' => $result === null ? [] : array_map(fn ($i) => $result->pivot($i), array_keys($result->slices)),
            'charts' => $result === null ? [] : array_map(fn ($i) => $result->chart($i, $this->chart), array_keys($result->slices)),
            'canDrill' => true,
            'spec' => $spec,
            'dataset' => $dataset,
            'filterBar' => $filterBar,
            'stageTiles' => $this->isSummary() ? [] : $this->stageTiles(),
            // The "all" tab: the same conditions without the state.
            'stageTotal' => $this->source === 'projects' && ! $this->isSummary() ? (function () {
                $q = $this->filteredQuery('state')->toBase()->reorder();

                return (int) CountCache::remember('total', $q, fn () => $q->count());
            })() : 0,
            'columnFilters' => $this->show === 'list' ? $this->columnFilters() : [],
            'reportMenu' => $this->reportMenu(),
            'builder' => $list['builder'] ?? null,
            'conditionWords' => $this->conditionWords(),
            'canAsk' => app(AskService::class)->allowed($account, $this->source),
            'cityChips' => $cityChips,
            'chosenCities' => $chosenCities,
        ]);
    }
}
