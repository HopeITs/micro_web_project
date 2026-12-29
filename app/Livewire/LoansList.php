<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasListScreen;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\LoansSearchDataset;
use App\Support\FileOrder;
use App\Support\SmartSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T7c: the list of all loans and funding (one row per loan) of the cities where the account reads finance (applications.view + finance.view,
 * as the source `search_loans`; paid, left and late columns only where it manages finance, see MoneyAccess), built like the payment schedule: search by project number or beneficiary, smart filters, city chips,
 * chosen columns, header sort, paging and the export of what is shown (finance.export). Each project number opens its finance page.
 * X17.2.4: drawn as a list screen (<x-list.screen>): the application path as tabs, the conditions, the column menus, picked rows for Excel.
 */
class LoansList extends Component
{
    use HasListScreen;
    use WithPagination;

    /** Project numbers / names (several separated by a comma or a new line); can hold a name, so it stays out of the URL. */
    public string $search = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    private ?LoansSearchDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new LoansSearchDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city chips of the page
    }

    protected function savedViewShareCapability(): string
    {
        return 'finance.view';
    }

    protected function exportRoute(): string
    {
        return 'loans.export';
    }

    /** Everything the list query depends on travels to the export through the server-side token, never in an address. */
    protected function exportStateProperties(): array
    {
        return ['search', 'cities', 'filters', 'textFilters', 'tableSort'];
    }

    /** The list query with every filter but `$exceptField`'s (facet counts), limited to the account's finance cities. */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $dataset = $this->dataset();
        $allowed = $this->financeCities()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_intersect(array_map('intval', $this->cities), $allowed)) ?: $allowed;
        $query = $dataset->query()->whereIn('loans.city_id', $ids === [] ? [0] : $ids);
        if ($this->search !== '') {
            $dataset->search($query, $this->search);
        }

        return $this->applySmartFilters($query, $exceptField);
    }

    /** @return Collection the cities whose loans the account may read */
    private function financeCities(): Collection
    {
        return app(AccountAccess::class)->citiesWithAll(auth()->user(), $this->dataset()->viewCapabilities());
    }

    public function mount(): void
    {
        // The page visit is audited once (and refused without finance in any city); later round trips only filter.
        $allowed = $this->financeCities()->isNotEmpty();
        app(AccountAuditTrail::class)->record(auth()->id(), $allowed ? 'finance.list' : 'access.denied', $allowed ? 'succeeded' : 'denied');
        abort_unless($allowed, 403);
    }

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    /** The tabs: "all" and the application path of the loan's project; a stage without a loan is left out, the chosen one never. */
    protected function listTabs(): array
    {
        return array_values(array_filter($this->projectStageTabs(), fn (array $tab) => $tab['count'] > 0 || $tab['active']));
    }

    public function selectTab(string $key): void
    {
        $this->selectProjectStage($key);
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return $this->financeCities()->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('hc.list_bar.search_loans');
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    protected function phoneCard(): array
    {
        return ['title' => 'beneficiary', 'sub' => ['number', 'amount'], 'state' => 'state'];
    }

    protected function figureFields(): array
    {
        return ['amount', 'paid', 'remaining'];
    }

    public function render(): View
    {
        $sums = $this->sums($this->exportQuery());
        $rows = $this->dataset()->page($this->withCurrency($this->tableQuery()), $this->perPage(), (int) $sums->sum('figure_rows'));

        $add = $this->addButton('finance.show', 'finance.manage', ['finance.view', 'applications.view'], __('hc.nav_add_loan'));
        $analyze = $add === null ? null : SmartSearch::analyzeUrl(auth()->user(), 'search_loans');
        $bar = $this->listBar($rows->total());

        return view('livewire.loans-list', [
            'rows' => $rows,
            'fileOrder' => app(FileOrder::class)->ofDataset($this->dataset(), $this->tableQuery()),
            'listBar' => $bar,
            'screen' => $this->listScreen($rows, $bar, $sums),
            'add' => $add,
            'analyze' => $analyze === null ? null : ['url' => $analyze, 'source' => 'search_loans'],
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
        ]);
    }
}
