<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasListScreen;
use App\Services\Assessments\ChecklistListService;
use App\Support\Datasets\ChecklistsSearchDataset;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\ListTitle;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T8c: the general checklist page as a live list (tabs by the application path, search and ask, cities, filters, columns). It shows the checklists of the cities where the account holds assessments.view (ChecklistListService, which the
 * controller already checked); each project number opens the checklist. The old address (q, state, cities, sort + dir) is mapped on opening.
 * X17.3: drawn as a list screen (<x-list.screen>), without tick boxes. A checklist has no amounts, so no currency either.
 */
class ChecklistList extends Component
{
    use HasListScreen;
    use WithPagination;

    /** The old sort names of the page and the dataset column each one sorts on now. */
    private const OLD_SORT = ['number' => 'number', 'project' => 'number', 'state' => 'state', 'city' => 'city', 'home_visit' => 'home_visit_date',
        'project_visit' => 'project_visit_date', 'team' => 'team_date', 'committee' => 'committee_date'];

    /** Project numbers / names (several separated by a comma or a new line); can hold a name, so it stays out of the URL. */
    public string $search = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    private ?ChecklistsSearchDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new ChecklistsSearchDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city menu of the page
    }

    protected function savedViewShareCapability(): string
    {
        return 'assessments.view';
    }

    /** X7 T9a: every checklist the list matches (search, tab, cities, filters), with the shown columns, from the single-use token. */
    protected function exportRoute(): string
    {
        return 'checklists.export';
    }

    protected function exportStateProperties(): array
    {
        return ['search', 'cities', 'filters', 'textFilters', 'tableSort'];
    }

    /**
     * @param  array{q?: ?string, cities?: list<int>, state?: ?int, sort?: ?string, dir?: ?string}  $initial  the old address, checked by the controller
     */
    public function mount(array $initial = []): void
    {
        $q = trim((string) ($initial['q'] ?? ''));
        if ($q !== '') {
            $this->search = $q;
        }
        if (! empty($initial['state']) && ($field = $this->dataset()->field('state')) !== null) {
            $this->put($field, 'in', [(string) (int) $initial['state']]);
        }
        $this->cities = array_values(array_unique(array_merge(array_map('intval', $this->cities), array_map('intval', $initial['cities'] ?? []))));
        $sort = (string) ($initial['sort'] ?? '');
        if ($sort !== '' && isset(self::OLD_SORT[$sort])) {
            $this->tableSort = (($initial['dir'] ?? 'asc') === 'desc' ? '-' : '').self::OLD_SORT[$sort];
        }
    }

    protected function filtersCameFromUrl(): bool
    {
        return $this->filters !== [] || $this->cities !== [];
    }

    /** The list query with every filter but `$exceptField`'s (facet counts), limited to the account's checklist cities. */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $dataset = $this->dataset();
        $permitted = app(ChecklistListService::class)->cities(auth()->user())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $chosen = array_values(array_intersect(array_map('intval', $this->cities), $permitted));
        $ids = $chosen !== [] ? $chosen : $permitted;
        $query = $dataset->query()->whereIn('pr.city_id', $ids === [] ? [0] : $ids);
        if ($this->search !== '') {
            $dataset->search($query, $this->search);
        }

        return $this->applySmartFilters($query, $exceptField);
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

    /** The tabs: "all" and the application path of the checklist's project. */
    protected function listTabs(): array
    {
        return $this->projectStageTabs();
    }

    public function selectTab(string $key): void
    {
        $this->selectProjectStage($key);
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return app(ChecklistListService::class)->cities(auth()->user())->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('checklists.list.q_placeholder');
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    protected function phoneCard(): array
    {
        return ['title' => 'beneficiary', 'sub' => ['number', 'career', 'city'], 'state' => 'state'];
    }

    protected function figureFields(): array
    {
        return [];
    }

    protected function withCurrency(Builder $query): Builder
    {
        return $query->selectRaw("'' as row_currency");
    }

    protected function sums(Builder $query): Collection
    {
        return collect([(object) ['figure_currency' => '', 'figure_rows' => $query->toBase()->getCountForPagination()]]);
    }

    public function render(): View
    {
        $sums = $this->sums($this->exportQuery());
        $rows = $this->dataset()->page($this->withCurrency($this->tableQuery()), $this->perPage(), (int) $sums->sum('figure_rows'));
        $bar = $this->listBar($rows->total());
        $cities = array_map(fn ($name) => explode(' · ', $name)[0], array_values(array_intersect_key($bar['cities'], array_flip($bar['chosen_cities']))));

        return view('livewire.checklist-list', [
            'rows' => $rows,
            'fileOrder' => app(FileOrder::class)->ofDataset($this->dataset(), $this->tableQuery()),
            'listBar' => $bar,
            'screen' => [...$this->listScreen($rows, $bar, $sums),
                'title' => ListTitle::plain(__('checklists.list.all_title'), __('checklists.list.noun'), $cities, array_map(fn ($c) => $c['label'].': '.$c['summary'], $bar['chips']), $this->search),
                'count' => trans_choice('checklists.list.count', $rows->total(), ['count' => number_format($rows->total())])],
            'add' => $this->addButton('checklists.show', 'assessments.manage', [], __('checklists.list.add')),
            'table' => $this->dataTable(),
            'columnPicker' => $this->columnPicker(),
        ]);
    }
}
