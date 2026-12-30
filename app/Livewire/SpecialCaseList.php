<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\HasListBar;
use App\Livewire\Concerns\HasSmartFilters;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\AccountAccess;
use App\Services\Field\SpecialCaseListService;
use App\Services\Finance\Fields;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\SpecialCasesSearchDataset;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The list of all special cases across the permitted cities (M4.13, owner decision 5), on the standard search and filter layout (X7 T7a):
 * the search box, the shared filter bar over SpecialCasesSearchDataset (date, type, state, recorder, ...), the city chips, header sorting
 * and the Excel/CSV export. The search may hold a name, so it stays out of the address.
 * X17.3.3: drawn in the new list look (<x-list.plain>); the query, the filters, the saved views and the rights are unchanged.
 */
class SpecialCaseList extends Component
{
    use ExportsPrivately;
    use HasListBar;
    use HasSmartFilters {
        savableViewFilters as smartSavableViewFilters;
        loadViewFilters as smartLoadViewFilters;
    }
    use HasTableSort;
    use PicksForExcel;
    use WithPagination;

    /**
     * The earlier address parameters (`from`, `to`, `type`, `recorder`, `state`): a link that still carries one is turned into the
     * matching filter of the bar the first time the page draws, and the parameter is dropped.
     */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $type = '';

    #[Url]
    public string $recorder = '';

    #[Url]
    public string $state = '';

    /** Not kept in the address: it may be a person's name. */
    public string $search = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    private ?SpecialCasesSearchDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new SpecialCasesSearchDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city chips
    }

    protected function savedViewShareCapability(): string
    {
        return 'special_cases.view';
    }

    protected function filtersCameFromUrl(): bool
    {
        return $this->filters !== [] || $this->cities !== [] || $this->hasOldAddress();
    }

    /** The city chips are saved as a `city` filter (ids only); the search box is not saved. */
    protected function savableViewFilters(): array
    {
        $filters = $this->smartSavableViewFilters();
        $allowed = app(SpecialCaseListService::class)->cities(auth()->user())->pluck('id')->map(fn ($id) => (int) $id)->all();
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

    /** The list query with every bar filter but `$exceptField`'s (facet counts); the account's permitted cities come first. */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $this->adoptOldAddress();

        return app(SpecialCaseListService::class)->facetQuery(auth()->user(), $this->listFilters(), $exceptField);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    /** The tabs: "all" and one per case type, counted under every other filter and the account's cities. */
    protected function listTabs(): array
    {
        $counts = $this->filteredQuery('case_type')->toBase()->reorder()->select('special_cases.special_case_type_id as type_id')->selectRaw('COUNT(*) as n')->groupBy('special_cases.special_case_type_id')->pluck('n', 'type_id');
        $active = $this->activeCaseType();
        $en = app()->isLocale('en');

        return DB::table('special_case_types')->orderBy('id')->get()->map(fn ($t) => ['key' => (string) $t->id,
            'label' => $en && ($t->name_en ?? '') !== '' ? $t->name_en : $t->name_ar, 'count' => (int) ($counts[$t->id] ?? 0), 'active' => $active === (string) $t->id, 'tone' => null])->all();
    }

    protected function listTabsField(): ?string
    {
        return 'case_type';
    }

    /** "all" removes the type filter; a type sets it, a second click on the same type removes it. */
    public function selectTab(string $key): void
    {
        $field = $this->dataset()->field('case_type');
        if ($key === 'all' || $field === null || $this->activeCaseType() === $key || ! DB::table('special_case_types')->where('id', (int) $key)->exists()) {
            $this->removeFilter('case_type');

            return;
        }
        $this->put($field, 'in', [(string) (int) $key]);
    }

    private function activeCaseType(): ?string
    {
        $filter = $this->filters['case_type'] ?? null;

        return is_array($filter) && ($filter['op'] ?? null) === 'in' && count((array) $filter['values']) === 1 ? (string) array_values((array) $filter['values'])[0] : null;
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return app(SpecialCaseListService::class)->cities(auth()->user())->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('special_cases.list.q_placeholder');
    }

    public function clearFilters(): void
    {
        $this->reset(['from', 'to', 'type', 'recorder', 'state', 'search', 'cities', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    protected function sortableKeys(): array
    {
        return SpecialCaseListService::SORT_KEYS;
    }

    protected function exportTarget(): array
    {
        return ['special-cases', 'special-cases.export'];
    }

    private function hasOldAddress(): bool
    {
        return $this->from !== '' || $this->to !== '' || $this->type !== '' || $this->recorder !== '' || $this->state !== '';
    }

    private function adoptOldAddress(): void
    {
        if (! $this->hasOldAddress()) {
            return;
        }
        $id = fn (string $v) => ($i = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false ? null : (string) $i;
        $from = Fields::isDate($this->from) ? $this->from : null;
        $to = Fields::isDate($this->to) ? $this->to : null;
        if ($from !== null || $to !== null) {
            // A bound given alone keeps the other bound the bar already holds.
            $held = $this->filters['case_date'] ?? null;
            $held = $held !== null && $held['op'] === 'between' && count($held['values']) === 2 ? $held['values'] : [null, null];
            $this->filters['case_date'] = ['op' => 'between', 'values' => [$from ?? $held[0], $to ?? $held[1]]];
        }
        foreach (['case_type' => $this->type, 'state' => $this->state] as $key => $value) {
            if ($id($value) !== null) {
                $this->filters[$key] = ['op' => 'in', 'values' => [$id($value)]];
            }
        }
        if ($id($this->recorder) !== null && ($name = DB::table('web_accounts')->where('id', (int) $this->recorder)->value('username')) !== null) {
            $this->textFilters['recorder'] = ['op' => 'in', 'values' => [(string) $name]];
        }
        $this->reset(['from', 'to', 'type', 'recorder', 'state']);
        $this->resetPage();
    }

    /** @return array<string, mixed> what the screen filters and sorts by, the bar's filters included */
    private function listFilters(): array
    {
        return SpecialCaseListService::clean(['q' => $this->search, 'cities' => $this->cities, 'spec' => $this->querySpec()->filters] + $this->sortFilters());
    }

    /** X7 T9a: the bar's one Excel button; the file holds every case the search, tab, cities and filters match (always through the single-use token). */
    public function exportTable(string $format): void
    {
        $this->exportList($format);
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();
        if ($account === null) {
            return false;
        }
        $date = collect($this->listFilters()['spec'])->firstWhere('field', 'case_date');
        $range = $date !== null && $date['op'] === 'between' && count($date['values']) === 2 ? $date['values'] : [null, null];
        if ($range[0] && $range[1] && $range[0] > $range[1]) {
            return false; // a start after the end shows nothing and is not exported
        }

        return collect(array_keys($this->listBarCities()))->contains(fn ($id) => app(AccountAccess::class)->check($account, (int) $id, 'reports.export'));
    }

    protected function exportFilters(): array
    {
        $this->adoptOldAddress();

        return $this->listFilters();
    }

    public function render(SpecialCaseListService $list): View
    {
        $this->adoptOldAddress();
        $this->resetErrorBag();
        $filters = $this->listFilters();
        $date = collect($filters['spec'])->firstWhere('field', 'case_date');
        $range = $date !== null && $date['op'] === 'between' && count($date['values']) === 2 ? $date['values'] : [null, null];
        if ($range[0] && $range[1] && $range[0] > $range[1]) {
            // A start after the end shows nothing until it is corrected.
            $this->addError('from', __('special_cases.errors.range'));
            $filters['invalid'] = true;
        }
        $private = $filters['q'] !== '' || $filters['spec'] !== [];

        $report = $list->report(auth()->user(), $filters);

        return view('livewire.special-case-list', $report + ['fileOrder' => app(FileOrder::class)->ofQuery($report['order']), 'filters' => $filters, 'private' => $private,
            'query' => array_filter(array_diff_key($filters, ['spec' => 1]), fn ($v) => $v !== null && $v !== [] && $v !== ''),
            'menus' => $this->columnMenusFor(['date' => 'case_date', 'type' => 'case_type'] + array_combine(SpecialCaseListService::SORT_KEYS, SpecialCaseListService::SORT_KEYS)),
            'listBar' => $this->listBar($report['rows']->total())]);
    }
}
