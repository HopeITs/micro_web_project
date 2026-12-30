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
 * X7 T10d (owner, 4 Dec 2026): the desktop program's history (about 680,000 rows) on the shared list bar: search (text in the description),
 * cities, multi-choice desktop screens, a desktop user, a date range and one Excel export. No tabs: the history has no natural grouping, and
 * counting every group on each keystroke would scan the whole table. Read only; AuditLogService rechecks `accounts.manage` per city.
 */
class AdminAuditDesktopList extends Component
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

    /** Text in the description. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $user = '';

    /** @var list<string> */
    #[Url]
    public array $cities = [];

    /** @var list<string> desktop screens / tables; "-" is the rows without one */
    #[Url]
    public array $tables = [];

    /** Old addresses (?city=, ?table=) become the equivalent choices once, when the page opens. */
    public function mount(): void
    {
        $query = request()->query();
        foreach (['cities' => 'city', 'tables' => 'table'] as $property => $old) {
            if (isset($query[$old]) && is_scalar($query[$old]) && (string) $query[$old] !== '') {
                $this->{$property} = [(string) $query[$old]];
            }
            $this->{$property} = array_values(array_unique(array_map('strval', array_filter((array) $this->{$property}, 'is_scalar'))));
        }
    }

    protected function sortableKeys(): array
    {
        return AuditLogService::DESKTOP_SORT_KEYS;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedUser(): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('strval', $this->cities);
        $this->cities = in_array((string) $city, $chosen, true) ? array_values(array_diff($chosen, [(string) $city])) : [...$chosen, (string) $city];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'user', 'cities', 'tables', 'from', 'to']);
        $this->resetPage();
    }

    protected function plainFilters(): array
    {
        $options = [];
        foreach (app(AuditLogService::class)->tables() as $table) {
            $options[(string) $table] = (string) $table;
        }

        return ['table' => ['label' => __('audit.table'), 'options' => $options + ['-' => __('audit.no_table')]]];
    }

    protected function plainGet(string $key): array
    {
        return array_map('strval', $this->tables);
    }

    protected function plainSet(string $key, array $values): void
    {
        $this->tables = $values;
    }

    protected function plainChips(): array
    {
        $user = trim($this->user);

        return [...$this->basePlainChips(), ...($user !== '' ? [['key' => 'user', 'label' => __('audit.user'), 'summary' => mb_substr($user, 0, 100)]] : []), ...$this->rangeChips()];
    }

    public function removeFilter(string $key): void
    {
        if ($key === 'user') {
            $this->user = '';
            $this->resetPage();

            return;
        }
        $this->removeRange($key) || $this->baseRemoveFilter($key);
    }

    /** @return array<string, mixed> the filters as AuditLogService reads them */
    private function filters(): array
    {
        return ['city' => array_map('intval', $this->cities), 'table' => $this->tables, 'user' => trim($this->user), 'q' => trim($this->search)] + $this->rangeFilters() + $this->sortFilters();
    }

    protected function exportTarget(): array
    {
        return ['audit-desktop', 'admin.audit.desktop.export'];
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
        $filters = $this->filters();
        // The listing is recorded once, when the page opens; later round trips (typing, ticking) still recheck the access.
        $data = $log->desktop(auth()->user(), $filters, ! request()->routeIs('*livewire.update'));
        $en = app()->isLocale('en');
        $cityOptions = $data['cities']->mapWithKeys(fn ($c) => [(string) $c->id => $en ? $c->name_en : $c->name_ar])->all();
        $chosenCities = array_values(array_intersect(array_keys($cityOptions), array_map('strval', $this->cities)));

        return view('livewire.admin-audit-desktop-list', [
            'rows' => $data['rows'], 'sort' => $this->sortKey, 'dir' => $this->sortDir,
            'listBar' => $this->plainBar([], $data['rows']->total(), $this->search, __('audit.q'), $cityOptions, $chosenCities, true),
        ]);
    }
}
