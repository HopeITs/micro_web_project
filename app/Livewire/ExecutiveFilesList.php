<?php

namespace App\Livewire;

use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\FiltersInColumns;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\OnOneFile;
use App\Livewire\Concerns\PicksForExcel;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\Finance\ExecutiveFilesList as ExecutiveFilesQuery;
use App\Support\FileOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X7 T12c: the list of all executive files of the cities where the account holds applications.view + executive_files.view, one row per
 * file, on the shared one-row list bar: tabs by the state of the file (expired, expiring within 30 days, valid, incomplete) with counts,
 * search by project number / beneficiary / file number, cities, multi-choice filters, sortable columns and one Excel export of everything
 * the search, tab, cities and filters match. The search may hold a name, so it stays out of the URL. National number and mobile are never read.
 * X17.3.2: drawn in the new list look (<x-list.plain>). A file that ended or ends soon has one button, for who may write executive files there.
 * No registered dataset has an executive file as its row, so the list keeps its own query (HasPlainListBar).
 */
class ExecutiveFilesList extends Component
{
    use EasesSearching;
    use FiltersInColumns;
    use HasPlainListBar;
    use OnOneFile;
    use PicksForExcel;
    use WithPagination;

    public string $search = '';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    /** The tab: '' (all) or one of ExecutiveFilesQuery::STATUSES. */
    #[Url(except: '')]
    public string $tab = '';

    /** @var list<string> */
    public array $impound = [];

    /** @var list<string> */
    public array $year = [];

    #[Url(except: 'number')]
    public string $sort = 'number';

    #[Url(except: '')]
    public string $dir = '';

    public int $perPage = 20;

    public function mount(): void
    {
        $this->tab = in_array($this->tab, ExecutiveFilesQuery::STATUSES, true) ? $this->tab : '';
        // Refuses (403) an account that may read no executive file in any city.
        app(ExecutiveFilesQuery::class)->cityIds(auth()->user());
    }

    public function updated(string $property): void
    {
        $property === 'sort' && $this->dir = '';
        if ($property === 'perPage' && ! in_array($this->perPage, ExecutiveFilesQuery::PER_PAGE, true)) {
            $this->perPage = ExecutiveFilesQuery::PER_PAGE[0];
        }
        $this->resetPage();
    }

    public function toggleCity(int $city): void
    {
        $chosen = array_map('intval', $this->cities);
        $this->cities = in_array($city, $chosen, true) ? array_values(array_diff($chosen, [$city])) : [...$chosen, $city];
        $this->resetPage();
    }

    public function selectTab(string $key): void
    {
        $this->tab = $key !== $this->tab && in_array($key, ExecutiveFilesQuery::STATUSES, true) ? $key : '';
        $this->resetPage();
    }

    public function sortBy(string $key): void
    {
        if (! isset(ExecutiveFilesQuery::SORTS[$key])) {
            return;
        }
        $current = $this->dir ?: ExecutiveFilesQuery::SORTS[$this->sort];
        $this->dir = $this->sort === $key ? ($current === 'asc' ? 'desc' : 'asc') : '';
        $this->sort = $key;
        $this->resetPage();
    }

    /** The order of the phone's list and of the column menus: `expiry` ascending, `-expiry` descending, '' the usual order. */
    public function sortTo(string $choice): void
    {
        $key = ltrim($choice, '-');
        $known = isset(ExecutiveFilesQuery::SORTS[$key]);
        $this->sort = $known ? $key : 'number';
        $this->dir = $known ? (str_starts_with($choice, '-') ? 'desc' : 'asc') : '';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'file', 'cities', 'tab', 'impound', 'year', 'askNote');
        $this->resetPage();
    }

    // ---------------------------------------------------------------- the drawer filters (HasPlainListBar)

    private ?array $filterMemo = null;

    protected function lastProperties(): array
    {
        return ['search', 'cities', 'tab', 'impound', 'year'];
    }

    protected function countMatching(): int
    {
        $files = app(ExecutiveFilesQuery::class);
        $rows = $files->narrow($files->all($files->cityIds(auth()->user(), $this->cities), $this->search), ['impound' => $this->impound, 'year' => $this->year]);

        return $this->tab === '' ? $rows->count() : $rows->where('status', $this->tab)->count();
    }

    protected function forgetWorkedOut(): void
    {
        $this->filterMemo = null;
    }

    protected function plainFilters(): array
    {
        if ($this->filterMemo !== null) {
            return $this->filterMemo;
        }
        $service = app(ExecutiveFilesQuery::class);
        $cities = $service->cityIds(auth()->user(), $this->cities);

        return $this->filterMemo = [
            'impound' => ['label' => __('executive_list.impound'), 'options' => $service->impoundOptions($cities)],
            'year' => ['label' => __('executive_list.expiry_year'), 'options' => $service->yearOptions($service->all($cities, $this->search, $this->file))],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_map('strval', $key === 'impound' ? $this->impound : $this->year);
    }

    protected function plainSet(string $key, array $values): void
    {
        $key === 'impound' ? $this->impound = $values : $this->year = $values;
    }

    // ---------------------------------------------------------------- export (one Excel button: every file the filters match)

    public function canExportTable(): bool
    {
        $account = auth()->user();

        return $account instanceof WebAccount && app(ExecutiveFilesQuery::class)->exportCities($account, app(ExecutiveFilesQuery::class)->cityIds($account, $this->cities)) !== [];
    }

    /** Hands the list state (search, cities, tab, filters, sort) to the export route through a single-use token kept server-side for five minutes. */
    public function exportTable(string $format): void
    {
        $account = auth()->user();
        abort_unless($format === 'xlsx' && $account instanceof WebAccount && $this->canExportTable(), 403);
        $token = Str::random(40);
        Cache::put('executive-files-export:'.$token, ['account' => $account->id, 'state' => $this->pickedForFile() + $this->exportFilters()], now()->addMinutes(5));
        $this->redirect(route('executive.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    protected function exportFilters(): array
    {
        return ['search' => $this->search, 'file' => $this->file, 'cities' => $this->cities, 'tab' => $this->tab, 'impound' => $this->impound, 'year' => $this->year, 'sort' => $this->sort, 'dir' => $this->dir];
    }

    public function render(ExecutiveFilesQuery $files): View
    {
        $account = auth()->user();
        $ids = $files->cityIds($account, $this->cities);
        $matching = $files->narrow($files->all($ids, $this->search, $this->file), ['impound' => $this->impound, 'year' => $this->year]);
        $counts = $matching->countBy('status');
        $rows = $files->sorted($this->tab === '' ? $matching : $matching->where('status', $this->tab), $this->sort, $this->dir);

        $page = max(1, $this->getPage());
        $per = in_array($this->perPage, ExecutiveFilesQuery::PER_PAGE, true) ? $this->perPage : ExecutiveFilesQuery::PER_PAGE[0];
        $paged = new LengthAwarePaginator($rows->forPage($page, $per)->values(), $rows->count(), $per, $page);

        $en = app()->isLocale('en');
        $tab = fn (string $key, int $count, ?string $tone) => ['key' => $key, 'label' => $key === 'all' ? __('hc.list_bar.all') : __('executive_list.tabs.'.$key), 'count' => $count,
            'active' => ($key === 'all' ? '' : $key) === $this->tab, 'tone' => $tone];
        $tabs = [$tab('all', $matching->count(), null), $tab('expired', (int) $counts->get('expired', 0), 'danger'), $tab('soon', (int) $counts->get('soon', 0), 'warn'),
            $tab('valid', (int) $counts->get('valid', 0), 'ok'), $tab('incomplete', (int) $counts->get('incomplete', 0), null)];
        $cityMenu = $files->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
        $bar = $this->plainBar($tabs, $rows->count(), $this->search, __('executive_list.search'), $cityMenu, $this->cities, $this->canExportTable());

        return view('livewire.executive-files-list', [
            'rows' => $paged,
            'fileOrder' => app(FileOrder::class)->ofIds($rows->pluck('project_id')),
            'listBar' => $bar,
            'picks' => ['impound' => $this->columnPick('impound'), 'expiry' => $this->columnPick('year')],
            'manages' => app(AccountAccess::class)->citiesWithAll($account, ['executive_files.manage', 'executive_files.view', 'applications.view'])->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'direction' => $this->dir ?: ExecutiveFilesQuery::SORTS[$this->sort],
            'perPageChoices' => ExecutiveFilesQuery::PER_PAGE,
        ]);
    }
}
