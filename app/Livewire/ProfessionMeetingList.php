<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasListBar;
use App\Livewire\Concerns\HasSmartFilters;
use App\Livewire\Concerns\PicksForExcel;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Field\ProfessionMeetingService;
use App\Services\Reports\TableExport;
use App\Support\CityContext;
use App\Support\Datasets\Dataset;
use App\Support\Datasets\MeetingsSearchDataset;
use App\Support\TableTools\TableSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The profession meetings list (X7 T7b) on the standard layout: search box, the shared filter bar over MeetingsSearchDataset, city chips,
 * the count and Clear, then the table. Which cities an account sees stays the service's rule (`profession_meetings.view` per city).
 * X17.3.3: drawn in the new list look (<x-list.plain>); the query, the filters, the saved views and the rights are unchanged.
 */
class ProfessionMeetingList extends Component
{
    use HasListBar;
    use HasSmartFilters {
        savableViewFilters as smartSavableViewFilters;
        loadViewFilters as smartLoadViewFilters;
    }
    use PicksForExcel;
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

    /** The address asked for a new meeting (?new=1): the menu of its cities is open when the page opens. */
    public bool $openNew = false;

    private ?MeetingsSearchDataset $datasetInstance = null;

    protected function dataset(): Dataset
    {
        return $this->datasetInstance ??= new MeetingsSearchDataset;
    }

    protected function smartFilterHidden(): array
    {
        return ['city']; // the city chips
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
        $this->openNew = request()->boolean('new');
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

    /** The order chosen in a column's menu or on a phone: "key", "-key" (descending) or "" (the usual order). */
    public function sortTo(string $choice): void
    {
        $key = ltrim($choice, '-');
        $known = in_array($key, ProfessionMeetingService::SORT_KEYS, true);
        $this->sort = $known ? $key : '';
        $this->dir = $known && str_starts_with($choice, '-') ? 'desc' : 'asc';
        $this->resetPage();
    }

    /** The tabs: "all", draft and final, counted under every other filter. */
    protected function listTabs(): array
    {
        $counts = $this->filteredQuery('record_state')->toBase()->reorder()->select('profession_meetings.record_state as st')->selectRaw('COUNT(*) as n')->groupBy('profession_meetings.record_state')->pluck('n', 'st');
        $filter = $this->filters['record_state'] ?? null;
        $active = is_array($filter) && ($filter['op'] ?? null) === 'in' && count((array) $filter['values']) === 1 ? (string) array_values((array) $filter['values'])[0] : null;

        return array_map(fn ($key) => ['key' => $key, 'label' => __('field.meeting.state_'.$key), 'count' => (int) ($counts[$key] ?? 0), 'active' => $active === $key, 'tone' => null], ['draft', 'final']);
    }

    protected function listTabsField(): ?string
    {
        return 'record_state';
    }

    /** "all" removes the status filter; a status sets it, a second click on the same one removes it. */
    public function selectTab(string $key): void
    {
        $field = $this->dataset()->field('record_state');
        $filter = $this->filters['record_state'] ?? null;
        $already = is_array($filter) && ($filter['values'] ?? []) === [$key];
        if ($key === 'all' || $field === null || $already || ! in_array($key, ['draft', 'final'], true)) {
            $this->removeFilter('record_state');

            return;
        }
        $this->put($field, 'in', [$key]);
    }

    protected function listBarCities(): array
    {
        $en = app()->isLocale('en');

        return $this->access()['cities']->mapWithKeys(fn ($c) => [(int) $c->id => $en ? $c->name_en : $c->name_ar])->all();
    }

    protected function listBarPlaceholder(): string
    {
        return __('tables.meetings_placeholder');
    }

    public function clearFilters(): void
    {
        $this->reset(['cities', 'search', 'askNote']);
        $this->clearSmartFilters();
        $this->resetPage();
    }

    // ---------------------------------------------------------------- export (X7 T9a)

    /** The columns of the table, as MeetingsSearchDataset fields; the file holds every meeting the filters match, not only the page. */
    private const EXPORT_COLUMNS = ['meeting_date', 'career', 'city', 'place', 'invited', 'attended', 'absent', 'record_state'];

    /** The table's header keys and the dataset field each one sorts on in the file. */
    private const EXPORT_SORT = ['date' => 'meeting_date', 'career' => 'career', 'city' => 'city', 'place' => 'place', 'invited' => 'invited',
        'attendance' => 'attended', 'absent' => 'absent', 'state' => 'record_state'];

    public function canExportTable(): bool
    {
        $account = auth()->user();
        if (! $account instanceof WebAccount) {
            return false;
        }
        $allowed = app(AccountAccess::class)->cities($account, $this->dataset()->exportCapability())->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_intersect($allowed, app(CityContext::class)->cityIds()) !== [];
    }

    /** Hands the list (search, cities, filters, sort) to the export route through a single-use token kept server-side for five minutes. */
    public function exportTable(string $format): void
    {
        abort_unless(in_array($format, TableExport::FORMATS, true), 422);
        $account = auth()->user();
        abort_unless($account instanceof WebAccount && $this->canExportTable(), 403);
        // The ticked rows travel as the hidden row filter among the text filters; a pick that cannot be read stops here.
        $state = $this->onPicked(fn () => $this->exportFilters());
        if ($state === null) {
            return;
        }
        [$key, $dir] = TableSort::clean($this->sort, $this->dir, ProfessionMeetingService::SORT_KEYS);
        $token = Str::random(40);
        Cache::put('dataset-export:'.$token, ['account' => $account->id, 'component' => static::class, 'format' => $format, 'state' => $state,
            'columns' => self::EXPORT_COLUMNS, 'sort' => $key === null ? [] : [['field' => self::EXPORT_SORT[$key], 'dir' => $dir]]], now()->addMinutes(5));
        $this->redirect(route('meetings.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    /** Export side: puts the list state from a token back on a fresh component. */
    public function restoreExportState(array $state): void
    {
        foreach (['search', 'cities', 'filters', 'textFilters', 'sort', 'dir'] as $property) {
            if (array_key_exists($property, $state)) {
                $this->{$property} = $state[$property];
            }
        }
    }

    public function exportQuery(): Builder
    {
        return $this->filteredQuery();
    }

    public function exportDataset(): Dataset
    {
        return $this->dataset();
    }

    protected function exportFilters(): array
    {
        return ['search' => $this->search, 'cities' => $this->cities, 'filters' => $this->filters, 'textFilters' => $this->textFilters, 'sort' => $this->sort, 'dir' => $this->dir];
    }

    public function render(ProfessionMeetingService $meetings): View
    {
        [$sort, $dir] = TableSort::clean($this->sort, $this->dir, ProfessionMeetingService::SORT_KEYS);

        $rows = $meetings->list($this->filteredQuery(), $sort, $dir);

        return view('livewire.profession-meeting-list', [
            'rows' => $rows, 'sort' => $sort, 'dir' => $dir,
            'listBar' => $this->listBar($rows->total()),
            'creatable' => $this->access()['creatable'],
            'menus' => $this->columnMenusFor(self::EXPORT_SORT),
        ]);
    }
}
