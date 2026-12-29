<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasCalendar;
use App\Livewire\Concerns\HasListScreen;
use App\Services\Finance\FinanceService;
use App\Services\Finance\PaymentScheduleService;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\InstallmentsDataset;
use App\Support\Datasets\ListTitle;
use App\Support\Datasets\QuerySpec;
use App\Support\FileOrder;
use App\Support\SmartSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The payment schedule page (M4.9, owner decision 4). X17.2.4: drawn as a list screen (<x-list.screen>), the views as tabs with counts, totals per currency. X17.3.6: the same list on a calendar by due date (HasCalendar). */
class PaymentSchedule extends Component
{
    use HasCalendar;
    use HasListScreen {
        savableViewFilters as smartSavableViewFilters;
        loadViewFilters as smartLoadViewFilters;
    }
    use WithPagination;

    /** Project numbers / names (several separated by a comma or a new line); can hold a name, so it stays out of the URL. */
    public string $search = '';

    private ?InstallmentsDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new InstallmentsDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city menu of the page (group and currency are filters of the drawer; their old addresses are mapped)
    }

    protected function savedViewShareCapability(): string
    {
        return 'finance.manage';
    }

    /** The city chips are saved as a `city` filter (ids only); the search box and the tab are not saved. */
    protected function filtersCameFromUrl(): bool
    {
        return $this->filters !== [] || $this->cities !== [] || $this->group !== '' || $this->currency !== '' || $this->year !== '' || $this->month !== '';
    }

    protected function savableViewFilters(): array
    {
        $filters = $this->smartSavableViewFilters();
        $allowed = app(PaymentScheduleService::class)->cities(auth()->user())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosen = array_values(array_intersect(array_map('intval', $this->cities), $allowed));
        if ($chosen !== []) {
            $filters[] = ['field' => 'city', 'op' => 'in', 'values' => array_map('strval', $chosen)];
        }

        return $filters;
    }

    protected function loadViewFilters(array $filters): void
    {
        $city = $filters['city'] ?? null;
        unset($filters['city']);
        $this->cities = $city !== null && $city['op'] === 'in' ? array_map('intval', $city['values']) : [];
        $this->smartLoadViewFilters($filters);
    }

    protected function resetForView(): void
    {
        $this->search = '';
    }

    /** The list query with every filter but `$exceptField`'s (facet counts); the account's finance cities come first. */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $schedule = app(PaymentScheduleService::class);
        $filters = $this->filters();
        $ids = $schedule->cityIdsFor(auth()->user(), $filters);

        return $schedule->builder($ids, $filters + ['spec' => $this->querySpec(), 'search' => $this->search], $exceptField);
    }

    #[Url(as: 'view')]
    public string $tab = 'due';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    #[Url]
    public string $year = '';

    #[Url]
    public string $month = '';

    #[Url]
    public string $group = '';

    #[Url]
    public string $currency = '';

    protected function exportRoute(): string
    {
        return 'payments.export';
    }

    /** Everything the list query depends on travels to the export through the server-side token, never in an address. */
    protected function exportStateProperties(): array
    {
        return ['search', 'tab', 'cities', 'year', 'month', 'group', 'currency', 'filters', 'textFilters', 'tableSort'];
    }

    /**
     * The page's list query for the export: view, year, month and filters applied, in schedule order unless the user sorted. Picked rows are
     * applied after the view: as one more filter they would open the "due" view to every instalment (PaymentScheduleService::narrowed()).
     */
    public function exportQuery(): Builder
    {
        [$picked, $filters] = collect($this->querySpec()->filters)->partition(fn (array $f) => $f['field'] === Dataset::ROW)->map(fn ($part) => new QuerySpec($part->values()->all()))->all();
        [$query, $dateColumn] = app(PaymentScheduleService::class)->exportList(auth()->user(), ['spec' => $filters] + $this->scheduleFilters());
        $picked->apply($query, $this->dataset(), [], false);

        return $this->sortList() === [] ? $query->orderBy($dateColumn) : $query;
    }

    /** @return array<string, mixed> the page's filters with the bar's spec and the search */
    private function scheduleFilters(): array
    {
        return $this->filters() + ['spec' => $this->querySpec(), 'search' => $this->search];
    }

    public function mount(): void
    {
        // The page visit is audited once (and refused without finance in any city); later round trips only filter.
        app(PaymentScheduleService::class)->opened(auth()->user());
        // Old addresses (?group=, ?currency=) become filters of the drawer.
        $this->updatedGroup($this->group);
        $this->updatedCurrency($this->currency);
        // X7 T9a: the year and the month are multi-select filters of the drawer; a link with ?year= / ?month= moves there too.
        $this->updatedYear($this->year);
        $this->updatedMonth($this->month);
    }

    public function updatedYear(string $value): void
    {
        $year = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $this->moveToFilter('due_year', $year === false ? null : (string) $year);
        $this->year = '';
    }

    public function updatedMonth(string $value): void
    {
        $month = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
        $this->moveToFilter('due_month', $month === false ? null : (string) $month);
        $this->month = '';
    }

    /** The group and the currency are filters of the drawer now; a value set the old way (address, link) moves there. */
    public function updatedGroup(string $value): void
    {
        $this->moveToFilter('group', filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false ? null : $value);
        $this->group = '';
    }

    public function updatedCurrency(string $value): void
    {
        $this->moveToFilter('currency', in_array($value, FinanceService::CURRENCIES, true) ? $value : null);
        $this->currency = '';
    }

    private function moveToFilter(string $key, ?string $value): void
    {
        $field = $this->dataset()->field($key);
        if ($value !== null && $field !== null) {
            $this->put($field, 'in', [$value]);
        }
    }

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function show(string $view): void
    {
        $this->tab = in_array($view, PaymentScheduleService::VIEWS, true) ? $view : 'due';
        $this->resetPage();
    }

    public function selectTab(string $key): void
    {
        $this->show($key);
    }

    /** @var array<string, int>|null the counts of the tabs, made once per render */
    private ?array $viewCounts = null;

    private int $rowsTotal = 0;

    private function viewCounts(): array
    {
        $schedule = app(PaymentScheduleService::class);
        $filters = $this->scheduleFilters();

        return $this->viewCounts ??= $schedule->viewCounts($schedule->cityIdsFor(auth()->user(), $filters), $filters);
    }

    protected function forgetWorkedOut(): void
    {
        $this->viewCounts = null;
    }

    protected function tabCondition(): ?string
    {
        return null; // the views are not a filter
    }

    protected function lastWords(): array
    {
        return [...($this->tab === 'due' ? [] : [$this->tab === 'all' ? __('hc.list_bar.all') : __('finance.payments.views.'.$this->tab)]), ...$this->filterWords()];
    }

    /** The views as tabs ("all" is added by the bar); the two unpaid/paid views of old links show a tab only while chosen. */
    protected function listTabs(): array
    {
        $counts = $this->viewCounts();
        $tabs = [];
        foreach (['due' => 'finance.payments.views.due', 'overdue' => 'finance.payments.tiles.overdue', 'month' => 'finance.payments.tiles.month', 'paid_month' => 'finance.payments.tiles.paid_month'] as $key => $label) {
            $tabs[] = ['key' => $key, 'label' => __($label), 'count' => $counts[$key], 'active' => $this->tab === $key, 'tone' => ['overdue' => 'danger', 'month' => 'warn', 'paid_month' => 'ok'][$key] ?? null];
        }
        if (in_array($this->tab, ['unpaid', 'paid'], true)) {
            $tabs[] = ['key' => $this->tab, 'label' => __('finance.payments.views.'.$this->tab), 'count' => $this->rowsTotal, 'active' => true, 'tone' => null];
        }

        return $tabs;
    }

    protected function listTabsTotal(): int
    {
        return $this->viewCounts()['all'];
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return app(PaymentScheduleService::class)->cities(auth()->user())->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['tab', 'cities', 'year', 'month', 'group', 'currency', 'search', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    /** @return array<string, mixed> the filters, cleaned */
    public function filters(): array
    {
        $year = filter_var($this->year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $month = filter_var($this->month, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
        $group = filter_var($this->group, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return [
            'view' => in_array($this->tab, PaymentScheduleService::VIEWS, true) ? $this->tab : 'due',
            'cities' => array_values(array_filter(array_map('intval', $this->cities))),
            'year' => $year === false ? null : $year, 'month' => $month === false ? null : $month, 'group' => $group === false ? null : $group,
            'currency' => in_array($this->currency, FinanceService::CURRENCIES, true) ? $this->currency : null,
        ];
    }

    protected function phoneCard(): array
    {
        return ['title' => 'beneficiary', 'sub' => ['amount', 'due_on'], 'state' => 'status'];
    }

    protected function figureFields(): array
    {
        return ['amount'];
    }

    protected function figureLabel(string $key, object $line): string
    {
        return $this->dataset()->field($key)->label().' · '.ListTitle::count($this->dataset(), (int) $line->figure_rows);
    }

    /** @param  Collection<int, object>  $days  dueByDay() */
    private function dueDays(Collection $days): array
    {
        $today = now()->toDateString();
        $words = ['overdue' => ['finance.installments.overdue', 'is-late'], 'open' => ['finance.installments.not_paid', ''], 'paid' => ['finance.installments.paid', 'is-done']];

        return $days->mapWithKeys(function (object $day) use ($today, $words) {
            $unpaid = $day->installments - $day->paid;
            $parts = array_filter(['overdue' => $day->date < $today ? $unpaid : 0, 'open' => $day->date < $today ? 0 : $unpaid, 'paid' => $day->paid]);

            return [$day->date => ['count' => $day->installments, 'chips' => array_values(array_map(fn (string $k, int $n) => ['text' => __($words[$k][0]).': '.number_format($n), 'class' => $words[$k][1]], array_keys($parts), $parts))]];
        })->all();
    }

    public function render(PaymentScheduleService $schedule): View
    {
        $filters = $this->filters();
        $smart = $this->scheduleFilters();
        $overview = $schedule->overview(auth()->user(), $smart, audit: false);
        $query = $overview['query'];
        if ($this->sortList() === []) {
            $query->orderBy($overview['dateColumn']);
        }

        $this->rowsTotal = (int) $overview['totals']->sum('installments');
        $calendar = $this->onCalendar() ? $this->calendar($this->dueDays($schedule->dueByDay($query, $this->calendarMonth()))) : null;
        // On the calendar the table holds the instalments due on the chosen day.
        $listed = $calendar === null ? $query : $schedule->dueOn($query, $calendar['day']);
        $rows = $this->dataset()->page($this->withCurrency($this->tableQuery($listed)), $this->perPage(), $calendar === null ? $this->rowsTotal : ($calendar['days'][$calendar['day']]['count'] ?? 0));

        $bar = $this->listBar($this->rowsTotal);
        $relaxed = $filters['view'] === 'due' && PaymentScheduleService::narrowed($smart);
        $sums = $calendar !== null ? $this->sums(clone $listed) : $overview['totals']->map(fn (object $t) => (object) ['figure_currency' => $t->currency, 'figure_rows' => $t->installments, 'sum_amount' => $t->total]);
        $said = $relaxed || $filters['view'] === 'all' ? [] : [['label' => Str::lcfirst(__('finance.payments.views.'.$filters['view'])), 'summary' => '']];
        $add = $this->addButton('finance.show', 'finance.manage', ['finance.view', 'applications.view'], __('hc.nav_add_loan'));
        $analyze = $add === null ? null : SmartSearch::analyzeUrl(auth()->user(), 'installments');

        // The title and its number are the list's, whatever day is open.
        $screen = ['count' => ListTitle::count($this->dataset(), $this->rowsTotal)] + $this->listScreen($rows, $bar, $sums, $said);

        return view('livewire.payment-schedule', [
            'rows' => $rows, 'calendar' => $calendar, 'found' => $this->rowsTotal,
            'fileOrder' => app(FileOrder::class)->ofDataset($this->dataset(), $query), // ordered by tableQuery() above
            'listBar' => $bar,
            'screen' => $screen,
            'add' => $add,
            'analyze' => $analyze === null ? null : ['url' => $analyze, 'source' => 'installments'],
            'totals' => $overview['totals'], 'cityOptions' => $overview['cityOptions'], 'groups' => $overview['groups'],
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== []),
            'relaxed' => $relaxed,
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
        ]);
    }
}
