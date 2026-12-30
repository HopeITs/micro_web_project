<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\FiltersInColumns;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\AccessRoles;
use App\Services\Staff\AccountAdminService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T10d (owner, 4 Dec 2026): the staff accounts list on the shared list bar: tabs (all / active / disabled) with counts, search, cities,
 * multi-choice filters (roles, status), one Excel export of what the list shows. Every round trip goes through AccountAdminService, which
 * rechecks `accounts.manage` per city; passwords, hashes and tokens are never read here.
 */
class AdminAccountsList extends Component
{
    use ExportsPrivately;
    use FiltersInColumns;
    use HasPlainListBar;
    use HasTableSort;
    use PicksForExcel;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<int|string> */
    #[Url]
    public array $cities = [];

    /** @var list<string> */
    #[Url]
    public array $roles = [];

    /** @var list<string> */
    #[Url]
    public array $statuses = [];

    /** Old addresses (?city=, ?role=, ?status=) become the equivalent choices once, when the page opens. */
    public function mount(): void
    {
        $query = request()->query();
        foreach (['cities' => 'city', 'roles' => 'role', 'statuses' => 'status'] as $property => $old) {
            if (isset($query[$old]) && is_scalar($query[$old]) && (string) $query[$old] !== '') {
                $this->{$property} = [(string) $query[$old]];
            }
            $this->{$property} = array_values(array_unique(array_map('strval', array_filter((array) $this->{$property}, 'is_scalar'))));
        }
    }

    protected function sortableKeys(): array
    {
        return AccountAdminService::SORT_KEYS;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('strval', $this->cities);
        $this->cities = in_array((string) $city, $chosen, true) ? array_values(array_diff($chosen, [(string) $city])) : [...$chosen, (string) $city];
        $this->resetPage();
    }

    /** The tab sets the status filter (a second click, or "all", removes it). */
    public function selectTab(string $key): void
    {
        $this->statuses = in_array($key, ['active', 'disabled'], true) && $this->statuses !== [$key] ? [$key] : [];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'cities', 'roles', 'statuses']);
        $this->resetPage();
    }

    private const PROPS = ['cities' => 'cities', 'role' => 'roles', 'status' => 'statuses'];

    /** @return array<string, string> city id => name; the choices are the cities the account administers */
    private function cityOptions(Collection $cities): array
    {
        $en = app()->isLocale('en');

        return $cities->mapWithKeys(fn ($c) => [(string) $c->id => $en ? $c->name_en : $c->name_ar])->all();
    }

    protected function plainFilters(): array
    {
        return [
            'role' => ['label' => __('admin.role'), 'options' => collect(array_keys(AccessRoles::ROLES))->mapWithKeys(fn ($r) => [$r => __('admin.bundles.'.$r)])->all()],
            'status' => ['label' => __('admin.status'), 'options' => ['active' => __('admin.active'), 'disabled' => __('admin.disabled')]],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_map('strval', $this->{self::PROPS[$key]});
    }

    protected function plainSet(string $key, array $values): void
    {
        $this->{self::PROPS[$key]} = $values;
    }

    /** @return array<string, mixed> the filters as AccountAdminService reads them */
    private function filters(): array
    {
        return ['q' => $this->search, 'city' => array_map('intval', $this->cities), 'role' => $this->roles, 'status' => $this->statuses] + $this->sortFilters();
    }

    protected function exportTarget(): array
    {
        return ['admin-accounts', 'admin.accounts.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function exportTable(string $format): void
    {
        $this->exportList('xlsx');
    }

    public function render(AccountAdminService $service): View
    {
        $admin = auth()->user();
        $filters = $this->filters();
        // The listing is recorded once, when the page opens; later round trips (typing, ticking) still recheck the access.
        $data = $service->index($admin, $filters, ! request()->routeIs('*livewire.update'));
        $counts = $service->statusCounts($admin, $filters);
        $cityOptions = $this->cityOptions($data['cities']);
        $tabs = [
            ['key' => 'all', 'label' => __('hc.list_bar.all'), 'count' => $counts['active'] + $counts['disabled'], 'active' => $this->statuses === [], 'tone' => null],
            ['key' => 'active', 'label' => __('admin.active'), 'count' => $counts['active'], 'active' => $this->statuses === ['active'], 'tone' => null],
            ['key' => 'disabled', 'label' => __('admin.disabled'), 'count' => $counts['disabled'], 'active' => $this->statuses === ['disabled'], 'tone' => null],
        ];
        $chosenCities = array_values(array_intersect(array_keys($cityOptions), array_map('strval', $this->cities)));

        return view('livewire.admin-accounts-list', [
            'rows' => $data['rows'], 'cityList' => $data['cities'], 'sort' => $this->sortKey, 'dir' => $this->sortDir,
            'listBar' => $this->plainBar($tabs, $data['rows']->total(), $this->search, __('admin.search_placeholder'), $cityOptions, $chosenCities, true),
        ]);
    }
}
