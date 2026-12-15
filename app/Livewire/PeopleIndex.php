<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasDatasetColumns;
use App\Livewire\Concerns\HasListBar;
use App\Livewire\Concerns\HasSmartFilters;
use App\Services\People\PeopleService;
use App\Support\CountCache;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\PeopleDataset;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * People of the permitted cities (M4.3): instant search by name, national number, mobile or family book number (several terms
 * separated by a comma or a new line), the smart filter bar (PeopleDataset fields, multi-select with counts, ranges, saved views)
 * and city chips. X7 T10a: drawn with the one-row list bar (<x-hc.list-bar>), tabs All / with projects / without projects. Search text may be a name or national number, so it stays out of the URL (UX plan F3); the URL keeps only
 * filter ids, codes, numbers and dates.
 */
class PeopleIndex extends Component
{
    use HasDatasetColumns;
    use HasListBar;
    use HasSmartFilters {
        savableViewFilters as smartSavableViewFilters;
        loadViewFilters as smartLoadViewFilters;
    }
    use WithPagination;

    /** Not kept in the URL: it may be a national number or a name (docs/planning/ux-borrowed-features-2026-11.md, F3 security). */
    public string $search = '';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    private ?PeopleDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new PeopleDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city chips below the bar
    }

    protected function savedViewShareCapability(): string
    {
        return 'people.view';
    }

    /** Saved views: the city chips are stored as a `city` filter (ids only); the search box is not stored. */
    protected function filtersCameFromUrl(): bool
    {
        return $this->filters !== [] || $this->cities !== [] || $this->tableColumns !== '' || $this->tableSort !== '';
    }

    protected function savableViewFilters(): array
    {
        $filters = $this->smartSavableViewFilters();
        $chosen = array_values(array_intersect(array_map('intval', $this->cities), app(PeopleService::class)->cityIds(auth()->user())));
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

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $id): void
    {
        $this->cities = in_array($id, $this->cities, true) ? array_values(array_diff($this->cities, [$id])) : [...$this->cities, $id];
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'cities', 'askNote');
        $this->clearSmartFilters();
    }

    // ---------------------------------------------------------------- the list bar (X7 T10a)

    protected function listTabsField(): ?string
    {
        return 'has_projects';
    }

    /** The tabs after "all": people with a project / people without one (the `has_projects` filter), counted under every other filter. */
    protected function listTabs(): array
    {
        $field = $this->dataset()->field('has_projects');
        $countQuery = $this->filteredQuery('has_projects')->toBase()->reorder()->selectRaw('('.$field->sql.') as k, COUNT(*) as n')->groupBy('k');
        $counts = CountCache::remember('tabs', $countQuery, fn () => $countQuery->pluck('n', 'k'));
        $active = $this->activeProjectsTab();

        return array_map(fn (string $key) => ['key' => $key, 'label' => __('people.'.$key.'_projects'), 'count' => (int) ($counts[$key] ?? 0), 'active' => $active === $key, 'tone' => null], ['with', 'without']);
    }

    private function activeProjectsTab(): ?string
    {
        $filter = $this->filters['has_projects'] ?? null;
        $values = is_array($filter) && ($filter['op'] ?? null) === 'in' ? array_map('strval', (array) $filter['values']) : [];

        return count($values) === 1 && in_array($values[0], ['with', 'without'], true) ? $values[0] : null;
    }

    public function selectTab(string $key): void
    {
        $field = $this->dataset()->field('has_projects');
        if (! in_array($key, ['with', 'without'], true) || $field === null || $this->activeProjectsTab() === $key) {
            $this->removeFilter('has_projects');

            return;
        }
        $this->put($field, 'in', [$key]);
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return app(PeopleService::class)->cities(auth()->user())->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('people.search_placeholder');
    }

    /** The list query with the search, the city chips and the smart filters; no columns or order. */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $dataset = $this->dataset();
        $query = app(PeopleService::class)->listQuery(auth()->user(), $dataset, $this->cities);
        $dataset->search($query, $this->search);

        return $this->applySmartFilters($query, $exceptField);
    }

    protected function exportRoute(): string
    {
        return 'people.export';
    }

    protected function exportStateProperties(): array
    {
        return ['search', 'cities', 'filters', 'textFilters'];
    }

    public function render(PeopleService $people): View
    {
        $account = auth()->user();

        $query = $this->tableQuery()->toBase();
        $total = CountCache::remember('list', $query->cloneWithout(['orders'])->cloneWithoutBindings(['order']), fn () => $query->getCountForPagination());
        $rows = $query->paginate($this->perPage(), ['*'], 'page', null, $total);

        return view('livewire.people-index', [
            'people' => $rows,
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
            'canCreate' => $people->cityIds($account, 'people.manage') !== [],
            'listBar' => $this->listBar($rows->total()),
        ]);
    }
}
