<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasListScreen;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\AccountAuditTrail;
use App\Support\CityContext;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\PurchasesListDataset;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T12a: the list of all purchased items (one row per item) of the projects in the cities where the account reads purchasing
 * (applications.view + purchasing.view, as the project's purchasing page), built like the loans list (<x-list.screen>, X17.2.4: tabs by purchasing
 * category with counts, search by project number or beneficiary, cities, filters, chosen columns, column menus), paging and the
 * Excel export of what is shown (reports.export). Each project number opens that project's purchasing page.
 */
class PurchasesList extends Component
{
    use HasListScreen;
    use WithPagination;

    /** Project numbers / names; can hold a name, so it stays out of the URL. */
    public string $search = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    private ?PurchasesListDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new PurchasesListDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city'];
    }

    protected function savedViewShareCapability(): string
    {
        return 'purchasing.view';
    }

    protected function exportRoute(): string
    {
        return 'purchases.export';
    }

    protected function exportStateProperties(): array
    {
        return ['search', 'cities', 'filters', 'textFilters', 'tableSort'];
    }

    /** The cities where the account reads purchasing, as the project's page does. */
    private function permittedCities(): Collection
    {
        return app(AccountAccess::class)->citiesWithAll(auth()->user(), ['applications.view', 'purchasing.view']);
    }

    /** The list query with every filter but `$exceptField`'s (tab counts), limited to the permitted cities (and the city menu's choice). */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $dataset = $this->dataset();
        $ids = $this->permittedCities()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_intersect($ids, app(CityContext::class)->cityIds()));
        $chosen = array_map('intval', $this->cities);
        if ($chosen !== []) {
            $ids = array_values(array_intersect($ids, $chosen));
        }
        $query = $dataset->query()->whereIn('pr.city_id', $ids === [] ? [0] : $ids);
        if ($this->search !== '') {
            $dataset->search($query, $this->search);
        }

        return $this->applySmartFilters($query, $exceptField);
    }

    public function mount(): void
    {
        if ($this->permittedCities()->isEmpty()) {
            $account = auth()->user();
            $account instanceof WebAccount && app(AccountAuditTrail::class)->record($account->id, 'access.denied', 'denied');
            abort(403);
        }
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

    protected function listTabsField(): ?string
    {
        return 'category';
    }

    /** The tabs: one per purchasing category that has items under the other filters (items without a category: their own tab). */
    protected function listTabs(): array
    {
        $counts = $this->filteredQuery('category')->toBase()->reorder()->select('purchases.purchasing_category_id as cid')->selectRaw('COUNT(*) as n')
            ->groupBy('purchases.purchasing_category_id')->pluck('n', 'cid');
        $en = app()->isLocale('en');
        $names = DB::table('purchasing_categories')->orderBy('sort_order')->orderBy('id')->get(['id', 'name_ar', 'name_en'])
            ->mapWithKeys(fn ($c) => [(string) $c->id => $en && (string) $c->name_en !== '' ? $c->name_en : $c->name_ar]);
        $active = $this->activeCategory();
        $tabs = [];
        foreach ($names as $id => $name) {
            if (($counts[$id] ?? 0) > 0 || $active === (string) $id) {
                $tabs[] = ['key' => (string) $id, 'label' => $name, 'count' => (int) ($counts[$id] ?? 0), 'active' => $active === (string) $id, 'tone' => null];
            }
        }

        return $tabs;
    }

    /** The category a single-choice tab filter stands for, or null. */
    private function activeCategory(): ?string
    {
        $filter = $this->filters['category'] ?? null;
        $values = is_array($filter) && ($filter['op'] ?? null) === 'in' ? array_map('strval', (array) ($filter['values'] ?? [])) : [];

        return count($values) === 1 ? $values[0] : null;
    }

    public function selectTab(string $key): void
    {
        $field = $this->dataset()->field('category');
        if ($key === 'all' || $field === null || ! array_key_exists($key, $field->options()) || $this->activeCategory() === $key) {
            $this->removeFilter('category');
        } else {
            $this->put($field, 'in', [$key]);
        }
        $this->resetPage();
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return $this->permittedCities()->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('purchases_list.search');
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    protected function phoneCard(): array
    {
        return ['title' => 'item', 'sub' => ['beneficiary', 'number', 'total'], 'state' => null];
    }

    protected function figureFields(): array
    {
        return ['total'];
    }

    public function render(): View
    {
        $sums = $this->sums($this->exportQuery());
        $rows = $this->dataset()->page($this->withCurrency($this->tableQuery()), $this->perPage(), (int) $sums->sum('figure_rows'));

        $bar = $this->listBar($rows->total());

        return view('livewire.purchases-list', [
            'rows' => $rows,
            'fileOrder' => app(FileOrder::class)->ofDataset($this->dataset(), $this->tableQuery()),
            'listBar' => $bar,
            'screen' => $this->listScreen($rows, $bar, $sums),
            'add' => $this->addButton('purchasing.show', 'purchasing.manage', ['purchasing.view', 'applications.view'], __('purchases_list.add')),
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
        ]);
    }
}
