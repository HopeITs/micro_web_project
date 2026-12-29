<?php

namespace App\Livewire;

use App\Livewire\Concerns\HasPlainListBar;
use App\Models\WebAccount;
use App\Services\AccountAccess;
use App\Services\People\FamilyService;
use App\Services\People\PeopleService;
use App\Support\Datasets\ListTitle;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The families list: one row per household (beneficiary) of the permitted cities with live counts, searched on the server by any
 * member's name, national number or mobile and by the book number, filtered, sorted and paginated. The search text may be a name or a
 * national number, so it stays out of the URL (as on the people list); the URL keeps only city ids and filter codes.
 * X7 T10a: drawn with the shared list bar (<x-hc.list-bar>); no registered dataset has one row per household, so the list keeps its own query
 * and describes its multi-choice filters (HasPlainListBar). Tabs: all / need attention / shared book / nobody working, with counts.
 * X17.2: drawn in the new list look (<x-list.frame>): the title is a sentence of the conditions, one row of removable chips, one conditions
 * panel, the order from the column name. The query and the numbers are unchanged.
 */
class FamiliesIndex extends Component
{
    use HasPlainListBar;
    use WithPagination;

    /** Never kept in the URL: it may be a national number or a name. */
    public string $search = '';

    /** @var list<int> */
    #[Url(as: 'city', except: [])]
    public array $cities = [];

    /** The tab: '' (all), attention, shared or noworker. An old link may still carry children / projects / noprojects: mount() moves them to `extras`. */
    #[Url(except: '')]
    public string $quick = '';

    /** Household sizes (keys of FamilyService::SIZES); an old link carried one key as a string. */
    #[Url(except: [])]
    public array|string $size = [];

    /** Extra drawer filters (FamilyService::EXTRAS). */
    #[Url(except: [])]
    public array $extras = [];

    #[Url(except: 'head')]
    public string $sort = 'head';

    #[Url(except: '')]
    public string $dir = '';

    public int $perPage = 20;

    public function mount(): void
    {
        $this->size = array_values(array_filter((array) $this->size, fn ($k) => isset(FamilyService::SIZES[$k])));
        $this->extras = array_values(array_intersect(array_map('strval', $this->extras), FamilyService::EXTRAS));
        if (in_array($this->quick, FamilyService::EXTRAS, true)) {
            $this->extras = array_values(array_unique([...$this->extras, $this->quick]));
            $this->quick = '';
        } elseif (! in_array($this->quick, self::TABS, true)) {
            $this->quick = '';
        }
    }

    private const TABS = ['attention', 'shared', 'noworker'];

    public function updated(string $property): void
    {
        // Another column starts in its own direction.
        $property === 'sort' && $this->dir = '';
        $this->resetPage();
    }

    public function toggleCity(int $id): void
    {
        $this->cities = in_array($id, array_map('intval', $this->cities), true) ? array_values(array_diff(array_map('intval', $this->cities), [$id])) : [...array_map('intval', $this->cities), $id];
        $this->resetPage();
    }

    /** A quick filter is a switch: pressing the active one shows everything again. A project / children choice is a drawer filter. */
    public function setQuick(string $quick): void
    {
        if (in_array($quick, FamilyService::EXTRAS, true)) {
            $this->extras = in_array($quick, $this->extras, true) ? array_values(array_diff($this->extras, [$quick])) : [...$this->extras, $quick];
        } else {
            $this->quick = $quick !== $this->quick && in_array($quick, self::TABS, true) ? $quick : '';
        }
        $this->resetPage();
    }

    public function selectTab(string $key): void
    {
        $this->setQuick($key === 'all' ? '' : $key);
    }

    public function sortBy(string $key): void
    {
        if (! isset(FamilyService::SORTS[$key])) {
            return;
        }
        $current = $this->dir ?: (FamilyService::SORTS[$this->sort] ?? 'asc');
        $this->dir = $this->sort === $key ? ($current === 'asc' ? 'desc' : 'asc') : '';
        $this->sort = $key;
        $this->resetPage();
    }

    /** The order of the phone's list and of the column menus: `members` ascending, `-members` descending, '' the usual order. */
    public function sortTo(string $value): void
    {
        $key = ltrim($value, '-');
        if ($value !== '' && ! isset(FamilyService::SORTS[$key])) {
            return;
        }
        $this->sort = $value === '' ? 'head' : $key;
        $this->dir = $value === '' ? '' : (str_starts_with($value, '-') ? 'desc' : 'asc');
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'cities', 'quick', 'size', 'extras');
        $this->resetPage();
    }

    // ---------------------------------------------------------------- the drawer filters (HasPlainListBar)

    protected function plainFilters(): array
    {
        return [
            'size' => ['label' => __('families.size'), 'options' => array_combine(array_keys(FamilyService::SIZES), array_map(fn ($k) => __('families.sizes.'.$k), array_keys(FamilyService::SIZES)))],
            'extras' => ['label' => __('families.quick'), 'options' => array_combine(FamilyService::EXTRAS, array_map(fn ($k) => __('families.quicks.'.$k), FamilyService::EXTRAS))],
        ];
    }

    protected function plainGet(string $key): array
    {
        return array_map('strval', $key === 'size' ? (array) $this->size : $this->extras);
    }

    protected function plainSet(string $key, array $values): void
    {
        $key === 'size' ? $this->size = $values : $this->extras = $values;
    }

    // ---------------------------------------------------------------- export (one Excel button: every household the filters match)

    /** The cities of the list's scope where the account may export (reports.export, as the other lists). */
    private function exportCities(array $ids): array
    {
        $account = auth()->user();
        if (! $account instanceof WebAccount) {
            return [];
        }
        $allowed = app(AccountAccess::class)->cities($account, 'reports.export')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_intersect($ids, $allowed));
    }

    public function canExportTable(): bool
    {
        $account = auth()->user();

        return $account instanceof WebAccount && $this->exportCities(app(FamilyService::class)->cityIds($account)) !== [];
    }

    /** Hands the list state (search, cities, tab, filters, sort) to the export route through a single-use token kept server-side for five minutes. */
    public function exportTable(string $format): void
    {
        $account = auth()->user();
        abort_unless($format === 'xlsx' && $account instanceof WebAccount && $this->canExportTable(), 403);
        $token = Str::random(40);
        Cache::put('families-export:'.$token, ['account' => $account->id, 'state' => [
            'search' => $this->search, 'cities' => $this->cities, 'quick' => $this->quick, 'size' => (array) $this->size, 'extras' => $this->extras, 'sort' => $this->sort, 'dir' => $this->dir,
        ]], now()->addMinutes(5));
        $this->redirect(route('families.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    /**
     * The title as a sentence of the conditions: the city has words of its own, up to two other conditions follow, more than that are
     * only counted (the chips say the rest).
     *
     * @param  list<string>  $cityNames  the chosen cities
     * @param  list<string>  $tails  the other conditions in words
     */
    private function title(array $cityNames, array $tails): string
    {
        $count = count($tails) + ($cityNames === [] ? 0 : 1);
        if ($count === 0) {
            return __('families.all_title');
        }
        $comma = app()->isLocale('en') ? ', ' : '، ';
        if (count($tails) > ListTitle::MAX_TAILS) {
            return __('lists.title_count', ['source' => __('families.title'), 'conditions' => trans_choice('lists.conditions_count', $count, ['count' => $count])]);
        }
        $where = match (true) {
            $cityNames === [] => '',
            count($cityNames) > 3 => ' '.__('lists.in_cities', ['count' => count($cityNames)]),
            default => ' '.__('lists.in_city', ['city' => implode(__('lists.and'), $cityNames)]),
        };

        return __('families.title').$where.implode('', array_map(fn ($t) => $comma.$t, $tails));
    }

    private function filters(): array
    {
        return ['search' => $this->search, 'quick' => $this->quick, 'size' => (array) $this->size, 'extras' => $this->extras, 'sort' => $this->sort, 'dir' => $this->dir];
    }

    public function render(FamilyService $families): View
    {
        $account = auth()->user();
        $ids = $families->cityIds($account, $this->cities);
        $filters = $this->filters();

        $totals = $families->totals($ids, $this->search);
        $households = $families->page($ids, $filters, $this->perPage, $totals);
        $counts = $families->tabCounts($ids, $filters, $totals);
        $en = app()->isLocale('en');
        $cityOptions = DB::table('cities')->whereIn('id', $families->cityIds($account))->orderBy('id')->get(['id', 'code', 'name_ar', 'name_en']);
        $tab = fn (string $key, int $count, ?string $tone) => ['key' => $key, 'label' => $key === 'all' ? __('hc.list_bar.all') : __('families.tiles.'.$key), 'count' => $count,
            'active' => ($key === 'all' ? '' : $key) === $this->quick, 'tone' => $tone];
        $tabs = [$tab('all', $counts['households'], null), $tab('attention', $counts['attention'], 'warn'), $tab('shared', $counts['shared'], 'info'), $tab('noworker', $counts['noworker'], null)];
        $bar = $this->plainBar($tabs, $households->total(), $this->search, __('families.search_placeholder'),
            $cityOptions->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all(), $this->cities, $this->canExportTable());

        // One chip per condition: the search, the cities, then the drawer filters. The tab is shown by the tabs themselves.
        $chosenCities = $cityOptions->filter(fn ($c) => in_array((int) $c->id, array_map('intval', $this->cities), true));
        $cityNames = $chosenCities->map(fn ($c) => $en ? $c->name_en : $c->name_ar)->values()->all();
        $search = trim($this->search);
        $chips = [];
        if ($search !== '') {
            $chips[] = ['key' => 'search', 'label' => __('lists.search_chip'), 'summary' => $search, 'remove' => "\$set('search', '')", 'edit' => ''];
        }
        if ($cityNames !== []) {
            $chips[] = ['key' => 'city', 'label' => __('hc.city'), 'summary' => implode($en ? ', ' : '، ', $cityNames), 'remove' => "\$set('cities', [])", 'edit' => ''];
        }
        foreach ($bar['chips'] as $chip) {
            $chips[] = [...$chip, 'remove' => "removeFilter('{$chip['key']}')", 'edit' => ''];
        }
        $tails = $this->quick === '' ? [] : [__('families.tiles.'.$this->quick)];
        foreach ($bar['chips'] as $chip) {
            $tails[] = $chip['label'].': '.$chip['summary'];
        }
        if ($search !== '') {
            $tails[] = __('lists.with_words', ['text' => mb_strimwidth($search, 0, 40, '…')]);
        }
        $people = app(PeopleService::class);

        return view('livewire.families-index', [
            'households' => $households,
            'totals' => $totals,
            'listBar' => $bar,
            'chips' => $chips,
            'title' => $this->title($cityNames, $tails),
            'canAdd' => $people->cityIds($account, 'people.manage') !== [],
            'direction' => $this->dir ?: (FamilyService::SORTS[$this->sort] ?? 'asc'),
        ]);
    }
}
