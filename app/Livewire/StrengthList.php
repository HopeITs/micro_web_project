<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasPlainListBar;
use App\Models\WebAccount;
use App\Services\Strength\StrengthListQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * X9.5: the list of all project strength assessments of the cities where the account holds projects.view, one row per assessment, built like
 * the executive files list (its rows are worked out in PHP, see StrengthListQuery): the shared one-row list bar with tabs by status (excellent,
 * good, fair, weak, risk) and counts, search by project number or owner name, cities, multi-choice filters, sortable columns and one Excel export
 * of everything the search, tab, cities and filters match. The search may hold a name, so it stays out of the URL. National number and mobile
 * are never read. Each project number opens that project's assessment page.
 */
class StrengthList extends Component
{
    use HasPlainListBar;
    use WithPagination;

    public string $search = '';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    /** The tab: '' (all) or one of StrengthListQuery::STATUSES. */
    #[Url(except: '')]
    public string $tab = '';

    /** @var list<string> */
    public array $trade = [];

    /** @var list<string> */
    public array $neighbourhood = [];

    /** @var list<string> */
    public array $currency = [];

    #[Url(except: 'number')]
    public string $sort = 'number';

    #[Url(except: '')]
    public string $dir = '';

    public int $perPage = 20;

    public function mount(): void
    {
        $this->tab = in_array($this->tab, StrengthListQuery::STATUSES, true) ? $this->tab : '';
        // Refuses (403) an account that may see projects in no city.
        app(StrengthListQuery::class)->cityIds(auth()->user());
    }

    public function updated(string $property): void
    {
        $property === 'sort' && $this->dir = '';
        if ($property === 'perPage' && ! in_array($this->perPage, StrengthListQuery::PER_PAGE, true)) {
            $this->perPage = StrengthListQuery::PER_PAGE[0];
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
        $this->tab = $key !== $this->tab && in_array($key, StrengthListQuery::STATUSES, true) ? $key : '';
        $this->resetPage();
    }

    public function sortBy(string $key): void
    {
        if (! isset(StrengthListQuery::SORTS[$key])) {
            return;
        }
        $current = $this->dir ?: StrengthListQuery::SORTS[$this->sort];
        $this->dir = $this->sort === $key ? ($current === 'asc' ? 'desc' : 'asc') : '';
        $this->sort = $key;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'cities', 'tab', 'trade', 'neighbourhood', 'currency', 'askNote');
        $this->resetPage();
    }

    // ---------------------------------------------------------------- the drawer filters (HasPlainListBar)

    private ?array $filterMemo = null;

    protected function plainFilters(): array
    {
        if ($this->filterMemo !== null) {
            return $this->filterMemo;
        }
        $service = app(StrengthListQuery::class);
        $rows = $service->all($service->cityIds(auth()->user(), $this->cities), $this->search);

        return $this->filterMemo = [
            'trade' => ['label' => __('strength.list.trade'), 'options' => $service->options($rows, 'trade')],
            'neighbourhood' => ['label' => __('strength.list.neighbourhood'), 'options' => $service->options($rows, 'neighbourhood')],
            'currency' => ['label' => __('strength.list.currency'), 'options' => $service->options($rows, 'currency')],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_map('strval', $this->{$key});
    }

    protected function plainSet(string $key, array $values): void
    {
        $this->{$key} = $values;
    }

    // ---------------------------------------------------------------- export (one Excel button: every assessment the filters match)

    public function canExportTable(): bool
    {
        $account = auth()->user();
        $service = app(StrengthListQuery::class);

        return $account instanceof WebAccount && $service->exportCities($account, $service->cityIds($account, $this->cities)) !== [];
    }

    /** Hands the list state (search, cities, tab, filters, sort) to the export route through a single-use token kept server-side for five minutes. */
    public function exportTable(string $format): void
    {
        $account = auth()->user();
        abort_unless($format === 'xlsx' && $account instanceof WebAccount && $this->canExportTable(), 403);
        $token = Str::random(40);
        Cache::put('strength-export:'.$token, ['account' => $account->id, 'state' => [
            'search' => $this->search, 'cities' => $this->cities, 'tab' => $this->tab, 'trade' => $this->trade, 'neighbourhood' => $this->neighbourhood,
            'currency' => $this->currency, 'sort' => $this->sort, 'dir' => $this->dir,
        ]], now()->addMinutes(5));
        $this->redirect(route('strength.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    public function render(StrengthListQuery $list): View
    {
        $account = auth()->user();
        $ids = $list->cityIds($account, $this->cities);
        $matching = $list->narrow($list->all($ids, $this->search), ['trade' => $this->trade, 'neighbourhood' => $this->neighbourhood, 'currency' => $this->currency]);
        $counts = $matching->countBy('status');
        $rows = $list->sorted($this->tab === '' ? $matching : $matching->where('status', $this->tab), $this->sort, $this->dir);

        $page = max(1, $this->getPage());
        $per = in_array($this->perPage, StrengthListQuery::PER_PAGE, true) ? $this->perPage : StrengthListQuery::PER_PAGE[0];
        $paged = new LengthAwarePaginator($rows->forPage($page, $per)->values(), $rows->count(), $per, $page);

        $en = app()->isLocale('en');
        $tab = fn (string $key, int $count, ?string $tone) => ['key' => $key, 'label' => $key === 'all' ? __('hc.list_bar.all') : __('strength.status.'.$key), 'count' => $count,
            'active' => ($key === 'all' ? '' : $key) === $this->tab, 'tone' => $tone];
        $tabs = [$tab('all', $matching->count(), null), $tab('excellent', (int) $counts->get('excellent', 0), 'ok'), $tab('good', (int) $counts->get('good', 0), 'info'),
            $tab('fair', (int) $counts->get('fair', 0), 'warn'), $tab('weak', (int) $counts->get('weak', 0), 'warn'), $tab('rejected', (int) $counts->get('rejected', 0), 'danger')];
        $cityMenu = $list->cities($account)->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
        $bar = $this->plainBar($tabs, $rows->count(), $this->search, __('strength.list.search'), $cityMenu, $this->cities, $this->canExportTable());

        return view('livewire.strength-list', [
            'rows' => $paged,
            'listBar' => $bar,
            'direction' => $this->dir ?: StrengthListQuery::SORTS[$this->sort],
            'perPageChoices' => StrengthListQuery::PER_PAGE,
        ]);
    }
}
