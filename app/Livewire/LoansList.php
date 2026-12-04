<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasDatasetColumns;
use App\Livewire\Concerns\HasSmartFilters;
use App\Services\Finance\PaymentScheduleService;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\LoansSearchDataset;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T7c: the list of all loans and funding (one row per loan) of the cities where the account reads finance (applications.view + finance.view,
 * as the payment schedule), built like the payment schedule: search by project number or beneficiary, smart filters, city chips,
 * chosen columns, header sort, paging and the export of what is shown (finance.export). Each project number opens its finance page.
 */
class LoansList extends Component
{
    use HasDatasetColumns;
    use HasSmartFilters;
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
        $ids = app(PaymentScheduleService::class)->cityIdsFor(auth()->user(), ['cities' => $this->cities]);
        $query = $dataset->query()->whereIn('loans.city_id', $ids === [] ? [0] : $ids);
        if ($this->search !== '') {
            $dataset->search($query, $this->search);
        }

        return $this->applySmartFilters($query, $exceptField);
    }

    public function mount(): void
    {
        // The page visit is audited once (and refused without finance in any city); later round trips only filter.
        app(PaymentScheduleService::class)->opened(auth()->user());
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

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    public function render(PaymentScheduleService $schedule): View
    {
        $query = $this->tableQuery();

        return view('livewire.loans-list', [
            'rows' => $query->toBase()->paginate($this->perPage()),
            'cityOptions' => $schedule->cities(auth()->user()),
            'filterBar' => $this->filterBar(),
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
        ]);
    }
}
