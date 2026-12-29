<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasListScreen;
use App\Models\WebAccount;
use App\Services\ProjectNumberAllocator;
use App\Services\RestoredItems\RestoredItemsService;
use App\Support\CityContext;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\RestoredItemsDataset;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X14: the restored items, one row per recovery lot. X17.3.2: drawn as a list screen (<x-list.screen>): the tabs are where the quantity is, the
 * picked rows are for Excel and, for who may manage them, for the page that sells, delivers or destroys several items at once.
 * An amount never takes a currency here: the valuation and the purchase have a currency column each, empty when it is unknown.
 */
class RestoredItemsList extends Component
{
    use HasListScreen {
        pickScope as private listPickScope;
    }
    use WithPagination;

    public string $search = '';

    #[Url]
    public array $cities = [];

    #[Url]
    public string $status = '';

    #[Url]
    public ?int $project = null;

    private ?RestoredItemsDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new RestoredItemsDataset;
    }

    protected function askDataset(): ?string
    {
        // The shared filter bar remains available; this source is not registered in the question parser yet.
        return null;
    }

    protected function smartFilterHidden(): array
    {
        return ['city'];
    }

    protected function savedViewShareCapability(): string
    {
        return 'restored.view';
    }

    protected function exportRoute(): string
    {
        return 'restored.export';
    }

    protected function exportStateProperties(): array
    {
        return ['search', 'cities', 'status', 'project', 'filters', 'textFilters', 'tableSort'];
    }

    private function permittedCities(): Collection
    {
        $account = auth()->user();
        abort_unless($account instanceof WebAccount, 403);

        return app(RestoredItemsService::class)->cities($account);
    }

    public function mount(): void
    {
        $this->authorizeRead();
    }

    public function hydrate(): void
    {
        $this->authorizeRead();
    }

    private function authorizeRead(): void
    {
        abort_if($this->permittedCities()->isEmpty(), 403);
    }

    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $permitted = $this->permittedCities();
        abort_if($permitted->isEmpty(), 403);
        $ids = $permitted->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_intersect($ids, app(CityContext::class)->cityIds()));
        $chosen = array_map('intval', $this->cities);
        if ($chosen !== []) {
            $ids = array_values(array_intersect($ids, $chosen));
        }
        $query = $this->dataset()->query()->whereIn('restored_items.city_id', $ids ?: [0]);
        if ($this->search !== '') {
            $this->dataset()->search($query, $this->search);
        }
        if ($this->project !== null) {
            $visible = DB::table('projects')->where('id', $this->project)->whereIn('city_id', $this->dataset()->permittedCityIds() ?: [0])->whereNull('deleted_at')->exists();
            if (! $visible) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function (Builder $q) {
                    $q->where('restored_items.source_project_id', $this->project)
                        ->orWhereExists(fn ($target) => $target->selectRaw('1')->from('restored_dispositions as project_disposition')
                            ->whereColumn('project_disposition.restored_item_id', 'restored_items.id')->where('project_disposition.target_project_id', $this->project)->whereNull('project_disposition.deleted_at'));
                });
            }
        }
        if ($exceptField !== 'status' && in_array($this->status, RestoredItemsDataset::STATES, true)) {
            $query->whereRaw(RestoredItemsDataset::quantitySql($this->status).' > 0');
        }

        return $this->applySmartFilters($query, $exceptField);
    }

    public function updated(string $property): void
    {
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        if (! $this->permittedCities()->contains('id', $city)) {
            return;
        }
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    protected function listTabsField(): ?string
    {
        return 'status';
    }

    /** The materials of one project are opened from its file; they are not a condition to come back to. */
    protected function worthRemembering(): bool
    {
        return $this->project === null;
    }

    protected function lastWords(): array
    {
        return [...($this->status === '' ? [] : [__('restored.states.'.$this->status)]), ...$this->filterWords()];
    }

    protected function listTabs(): array
    {
        $sql = array_map(fn ($state) => 'COALESCE(SUM(CASE WHEN '.RestoredItemsDataset::quantitySql($state).' > 0 THEN 1 ELSE 0 END), 0) as '.$state.'_count', RestoredItemsDataset::STATES);
        $counts = $this->filteredQuery('status')->toBase()->reorder()->selectRaw(implode(', ', $sql))->first();

        return array_map(fn ($state) => ['key' => $state, 'label' => __('restored.states.'.$state), 'count' => (int) ($counts->{$state.'_count'} ?? 0),
            'active' => $this->status === $state, 'tone' => null], RestoredItemsDataset::STATES);
    }

    public function selectTab(string $key): void
    {
        $this->status = $key !== $this->status && in_array($key, RestoredItemsDataset::STATES, true) ? $key : '';
        $this->resetPage();
    }

    protected function listBarCities(): array
    {
        return $this->permittedCities()->mapWithKeys(fn ($city) => [(int) $city->id => (app()->isLocale('en') ? $city->name_en : $city->name_ar).' · '.$city->code])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('restored.search');
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search', 'status', 'project', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    protected function phoneCard(): array
    {
        return ['title' => 'item', 'sub' => ['number', 'category'], 'state' => null];
    }

    protected function figureFields(): array
    {
        return [];
    }

    protected function pickScope(): string
    {
        return $this->listPickScope().$this->status.'|'.$this->project;
    }

    /** The picked rows, in the order of the list, go to the page that disposes of several items; at most 100 of them. */
    public function disposePicked(): void
    {
        $this->error = null;
        $ids = $this->picking() ? $this->onPicked(fn () => $this->tableQuery()->toBase()->limit(101)->get()->pluck('id')->all()) : [];
        if ($ids === null || $ids === []) {
            return;
        }
        if (count($ids) > 100) {
            $this->error = __('restored.too_many');

            return;
        }
        $this->openBatch($ids);
    }

    /** The browser sends selected visible ids; the server checks every id and its write permission again. */
    public function openBatch(array $items): void
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => is_scalar($id) && ctype_digit((string) $id) ? (int) $id : 0, $items))));
        abort_unless(count($ids) > 0 && count($ids) <= 100, 422);
        $lots = $this->filteredQuery()->whereIn('restored_items.id', $ids)->get(['restored_items.id', 'restored_items.city_id']);
        abort_unless($lots->count() === count($ids), 403);
        $service = app(RestoredItemsService::class);
        foreach ($lots as $lot) {
            abort_unless($service->canManage(auth()->user(), (int) $lot->city_id), 403);
        }
        $this->redirect(route('restored.batch', ['locale' => app()->getLocale(), 'items' => $ids]));
    }

    /** The list screen with the two conditions the filters do not hold: the tab (in the title) and the project (in the title and as a chip). */
    private function screen(LengthAwarePaginator $rows, array $bar): array
    {
        $said = in_array($this->status, RestoredItemsDataset::STATES, true) ? [['label' => __('restored.states.'.$this->status), 'summary' => '']] : [];
        $chips = [];
        if ($this->project !== null) {
            $project = DB::table('projects as p')->join('cities as c', 'c.id', '=', 'p.city_id')->where('p.id', $this->project)->whereIn('p.city_id', $this->dataset()->permittedCityIds() ?: [0])
                ->whereNull('p.deleted_at')->first(['c.code', 'p.project_number']);
            $said[] = $scope = ['label' => __('restored.project'), 'summary' => $project === null ? '' : ProjectNumberAllocator::display((string) $project->code, (int) $project->project_number)];
            $chips[] = ['key' => 'project', ...$scope, 'remove' => "\$set('project', null)", 'edit' => null];
        }
        $screen = $this->listScreen($rows, $bar, null, $said);
        unset($screen['card']['units']);

        return [...$screen, 'count' => trans_choice('restored.count', $rows->total(), ['count' => number_format($rows->total())]), 'chips' => $chips = [...$chips, ...$screen['chips']],
            'without' => $rows->total() === 0 ? $this->withoutOne($chips, $bar['tabs']) : [], 'currency' => null];
    }

    public function render(): View
    {
        $this->authorizeRead();
        $rows = $this->withCurrency($this->tableQuery())->toBase()->paginate($this->perPage());
        $bar = $this->listBar($rows->total());

        return view('livewire.restored-items-list', [
            'rows' => $rows, 'listBar' => $bar, 'table' => $this->dataTable(), 'columnPicker' => $this->columnPicker(), 'screen' => $this->screen($rows, $bar),
            'canAdd' => app(RestoredItemsService::class)->cities(auth()->user(), true)->isNotEmpty(),
            'canManage' => $this->permittedCities()->contains(fn ($city) => app(RestoredItemsService::class)->canManage(auth()->user(), (int) $city->id)),
        ]);
    }
}
