<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasSmartFilters;
use App\Services\Field\ProfessionMeetingService;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\MeetingsSearchDataset;
use App\Support\TableTools\TableSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The profession meetings list (X7 T7b) on the standard layout: search box, the shared filter bar over MeetingsSearchDataset, city chips,
 * the count and Clear, then the table. Which cities an account sees stays the service's rule (`profession_meetings.view` per city).
 */
class ProfessionMeetingList extends Component
{
    use HasSmartFilters {
        savableViewFilters as smartSavableViewFilters;
        loadViewFilters as smartLoadViewFilters;
    }
    use WithPagination;

    /** Place or profession names; can hold an attendee's name, so it stays out of the URL. */
    public string $search = '';

    /** @var list<int> */
    #[Url]
    public array $cities = [];

    #[Url]
    public string $sort = '';

    #[Url]
    public string $dir = 'asc';

    private ?MeetingsSearchDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new MeetingsSearchDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city chips
    }

    protected function askDataset(): ?string
    {
        return null;
    }

    protected function savedViewShareCapability(): string
    {
        return 'profession_meetings.view';
    }

    /** Old addresses (?year=, ?career=, ?state=, ?cities[]=) become the equivalent filters once, when the page opens. */
    public function mount(): void
    {
        $query = request()->query();
        $year = filter_var($query['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
        $career = filter_var($query['career'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $state = $query['state'] ?? null;
        if ($year !== false) {
            $this->filters['meeting_date'] = ['op' => 'between', 'values' => [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)]];
        }
        if ($career !== false) {
            $this->filters['career'] = ['op' => 'in', 'values' => [(string) $career]];
        }
        if (in_array($state, ['draft', 'final'], true)) {
            $this->filters['record_state'] = ['op' => 'in', 'values' => [$state]];
        }
        $this->cities = array_values(array_filter(array_map('intval', (array) ($query['cities'] ?? $this->cities))));
    }

    protected function filtersCameFromUrl(): bool
    {
        return $this->filters !== [] || $this->cities !== [] || request()->query('year') !== null || request()->query('career') !== null || request()->query('state') !== null;
    }

    /** The city chips are saved as a `city` filter (ids only); the search box is not saved. */
    protected function savableViewFilters(): array
    {
        $filters = $this->smartSavableViewFilters();
        $allowed = $this->access()['cities']->pluck('id')->map(fn ($id) => (int) $id)->all();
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

    /** @return array{cities: Collection, creatable: Collection} refused without the capability in any city, on every round trip */
    private function access(): array
    {
        return app(ProfessionMeetingService::class)->listAccess(auth()->user(), false);
    }

    /** The list query with every filter but `$exceptField`'s (facet counts), on the cities the account may read (narrowed by the chips). */
    protected function filteredQuery(?string $exceptField = null): Builder
    {
        $all = $this->access()['cities']->pluck('id')->map(fn ($id) => (int) $id)->all();
        $selected = array_values(array_intersect(array_map('intval', $this->cities), $all));
        $dataset = $this->dataset();
        $query = $dataset->query()->whereIn($dataset->cityColumn(), $selected !== [] ? $selected : $all)->whereNull('profession_meetings.deleted_at');

        // The career filter also sees a meeting's extra careers, so the plain field filter is skipped and replaced.
        $spec = $this->querySpec();
        $spec->apply($query, $dataset, array_filter([$exceptField, 'career']), false);
        if ($exceptField !== 'career') {
            foreach ($spec->filters as $filter) {
                $filter['field'] === 'career' && MeetingsSearchDataset::applyCareerFilter($query, $filter['op'], $filter['values']);
            }
        }
        trim($this->search) !== '' && ProfessionMeetingService::applySearch($query->getQuery(), $this->search);

        return $query;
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

    /** Header click: default order, then ascending, then descending, then default again. */
    public function sortBy(string $key): void
    {
        [$current, $dir] = TableSort::clean($this->sort, $this->dir, ProfessionMeetingService::SORT_KEYS);
        if (in_array($key, ProfessionMeetingService::SORT_KEYS, true)) {
            [$next, $nextDir] = TableSort::next($current, $dir, $key);
            [$this->sort, $this->dir] = [(string) $next, $nextDir];
        }
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    public function render(ProfessionMeetingService $meetings): View
    {
        $access = $this->access();
        [$sort, $dir] = TableSort::clean($this->sort, $this->dir, ProfessionMeetingService::SORT_KEYS);

        return view('livewire.profession-meeting-list', [
            'rows' => $meetings->list($this->filteredQuery(), $sort, $dir),
            'cityOptions' => $access['cities'], 'sort' => $sort, 'dir' => $dir,
            'filterBar' => $this->filterBar(),
        ]);
    }
}
