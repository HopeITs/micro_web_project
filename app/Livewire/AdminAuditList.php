<?php

namespace App\Livewire;

use App\Livewire\Concerns\ExportsPrivately;
use App\Livewire\Concerns\FiltersInColumns;
use App\Livewire\Concerns\HasAuditRange;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\HasTableSort;
use App\Livewire\Concerns\PicksForExcel;
use App\Services\Staff\AuditLogService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T10d (owner, 4 Dec 2026): the website audit log on the shared list bar: tabs by kind (change / view / security / denied) with counts,
 * search (account), cities, multi-choice kind and area, a date range and one Excel export. Read only; AuditLogService rechecks
 * `accounts.manage` per city on every round trip and shows a national number only as "changed".
 */
class AdminAuditList extends Component
{
    use ExportsPrivately;
    use FiltersInColumns;
    use HasAuditRange;
    use HasPlainListBar {
        plainChips as protected basePlainChips;
        removeFilter as protected baseRemoveFilter;
    }
    use HasTableSort;
    use PicksForExcel;
    use WithPagination;

    private const KINDS = ['change', 'view', 'security', 'denied'];

    /** The account name typed in the search box. */
    #[Url(as: 'actor', except: '')]
    public string $search = '';

    /** @var list<string> */
    #[Url]
    public array $cities = [];

    /** @var list<string> */
    #[Url]
    public array $kinds = [];

    /** @var list<string> */
    #[Url]
    public array $areas = [];

    /** Old addresses (?city=, ?kind=, ?area=) become the equivalent choices once, when the page opens. */
    public function mount(): void
    {
        $query = request()->query();
        foreach (['cities' => 'city', 'kinds' => 'kind', 'areas' => 'area'] as $property => $old) {
            if (isset($query[$old]) && is_scalar($query[$old]) && (string) $query[$old] !== '') {
                $this->{$property} = [(string) $query[$old]];
            }
            $this->{$property} = array_values(array_unique(array_map('strval', array_filter((array) $this->{$property}, 'is_scalar'))));
        }
    }

    protected function sortableKeys(): array
    {
        return AuditLogService::WEB_SORT_KEYS;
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

    public function selectTab(string $key): void
    {
        $this->kinds = in_array($key, self::KINDS, true) && $this->kinds !== [$key] ? [$key] : [];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'cities', 'kinds', 'areas', 'from', 'to']);
        $this->resetPage();
    }

    private const PROPS = ['kind' => 'kinds', 'area' => 'areas'];

    protected function plainFilters(): array
    {
        return [
            'kind' => ['label' => __('audit.kind'), 'options' => array_map(fn ($k) => __('audit.kinds.'.$k), array_combine(self::KINDS, self::KINDS))],
            'area' => ['label' => __('audit.area'), 'options' => collect(array_keys(AuditLogService::AREAS))->mapWithKeys(fn ($a) => [$a => __('audit.areas.'.$a)])->all()],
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

    protected function plainChips(): array
    {
        return [...$this->basePlainChips(), ...$this->rangeChips()];
    }

    public function removeFilter(string $key): void
    {
        $this->removeRange($key) || $this->baseRemoveFilter($key);
    }

    /** @return array<string, mixed> the filters as AuditLogService reads them */
    private function filters(): array
    {
        return ['city' => array_map('intval', $this->cities), 'kind' => $this->kinds, 'area' => $this->areas, 'actor' => trim($this->search)] + $this->rangeFilters() + $this->sortFilters();
    }

    protected function exportTarget(): array
    {
        return ['audit-web', 'admin.audit.export'];
    }

    protected function exportFilters(): array
    {
        return $this->filters();
    }

    public function exportTable(string $format): void
    {
        $this->exportList('xlsx');
    }

    public function render(AuditLogService $log): View
    {
        $account = auth()->user();
        $filters = $this->filters();
        // The listing is recorded once, when the page opens; later round trips (typing, ticking) still recheck the access.
        $data = $log->web($account, $filters, ! request()->routeIs('*livewire.update'));
        $counts = $log->webKindCounts($account, $filters);
        $tabs = [['key' => 'all', 'label' => __('hc.list_bar.all'), 'count' => array_sum($counts), 'active' => $this->kinds === [], 'tone' => null]];
        foreach (self::KINDS as $kind) {
            $tabs[] = ['key' => $kind, 'label' => __('audit.kinds.'.$kind), 'count' => $counts[$kind], 'active' => $this->kinds === [$kind], 'tone' => null];
        }
        $en = app()->isLocale('en');
        $cityOptions = $data['cities']->mapWithKeys(fn ($c) => [(string) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $chosenCities = array_values(array_intersect(array_keys($cityOptions), array_map('strval', $this->cities)));

        return view('livewire.admin-audit-list', [
            'rows' => $data['rows'], 'sort' => $this->sortKey, 'dir' => $this->sortDir,
            'listBar' => $this->plainBar($tabs, $data['rows']->total(), $this->search, __('audit.actor'), $cityOptions, $chosenCities, true),
        ]);
    }
}
