<?php

namespace App\Livewire;

use App\Livewire\Concerns\EasesSearching;
use App\Livewire\Concerns\HasPlainListBar;
use App\Livewire\Concerns\OnOneFile;
use App\Livewire\Concerns\PicksForExcel;
use App\Models\WebAccount;
use App\Services\Strength\StrengthListQuery;
use App\Support\FileOrder;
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
 * are never read. Each project number opens that project's assessment page. X17.3: drawn with <x-list.plain>; every column has its order and its
 * filter in its name.
 */
class StrengthList extends Component
{
    use EasesSearching;
    use HasPlainListBar;
    use OnOneFile;
    use PicksForExcel;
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

    /** X9.12: the shown columns in their order, comma separated ('' = every column in the default order). */
    #[Url(as: 'cols', except: '')]
    public string $tableColumns = '';

    public ?string $columnError = null;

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

    /** The menus of the column names and the phone's order list: `score` ascending, `-score` descending, '' the usual order. */
    public function sortTo(string $value): void
    {
        $key = ltrim($value, '-');
        if ($value !== '' && ! isset(StrengthListQuery::SORTS[$key])) {
            return;
        }
        $this->sort = $value === '' ? 'number' : $key;
        $this->dir = $value === '' ? '' : (str_starts_with($value, '-') ? 'desc' : 'asc');
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'file', 'cities', 'tab', 'trade', 'neighbourhood', 'currency', 'askNote');
        $this->resetPage();
    }

    // ---------------------------------------------------------------- the drawer filters (HasPlainListBar)

    private ?array $filterMemo = null;

    protected function lastProperties(): array
    {
        return ['search', 'cities', 'tab', 'trade', 'neighbourhood', 'currency'];
    }

    protected function countMatching(): int
    {
        $list = app(StrengthListQuery::class);
        $rows = $list->narrow($list->all($list->cityIds(auth()->user(), $this->cities), $this->search), ['trade' => $this->trade, 'neighbourhood' => $this->neighbourhood, 'currency' => $this->currency]);

        return $this->tab === '' ? $rows->count() : $rows->where('status', $this->tab)->count();
    }

    protected function forgetWorkedOut(): void
    {
        $this->filterMemo = null;
    }

    /** The status is a tab here, and its column shows it. */
    public function pickCellValue(string $field, string $value, string $how = 'only'): void
    {
        $how === 'not' || $this->setColumnFilter($field, $how === 'all' ? '' : $value);
    }

    protected function plainFilters(): array
    {
        if ($this->filterMemo !== null) {
            return $this->filterMemo;
        }
        $service = app(StrengthListQuery::class);
        $rows = $service->all($service->cityIds(auth()->user(), $this->cities), $this->search, $this->file);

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

    // ---------------------------------------------------------------- X9.12: columns, header filters (the list standard of 4 Dec 2026)

    /** @return list<string> the shown columns, in order (every column by default) */
    public function visibleColumns(): array
    {
        $keys = array_values(array_intersect(array_unique(array_filter(explode(',', $this->tableColumns))), StrengthListQuery::COLUMNS));

        return $keys === [] ? StrengthListQuery::COLUMNS : $keys;
    }

    /** The column picker (x-hc.column-picker): ticked columns in their order; an unknown key refuses the whole change. */
    public function setColumns(array $keys): void
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        if ($keys === [] || array_diff($keys, StrengthListQuery::COLUMNS) !== []) {
            $this->columnError = __('hc.columns_invalid');

            return;
        }
        $this->columnError = null;
        $this->tableColumns = $keys === StrengthListQuery::COLUMNS ? '' : implode(',', $keys);
    }

    public function resetColumns(): void
    {
        $this->columnError = null;
        $this->tableColumns = '';
    }

    /** @return array{items: list<array{key: string, label: string, visible: bool, sensitive: bool}>, is_default: bool, error: ?string, can_export: bool} */
    public function columnPicker(): array
    {
        $visible = $this->visibleColumns();
        $labels = StrengthListQuery::columnLabels();
        $items = [];
        foreach ([...$visible, ...array_diff(StrengthListQuery::COLUMNS, $visible)] as $key) {
            $items[] = ['key' => $key, 'label' => $labels[$key], 'visible' => in_array($key, $visible, true), 'sensitive' => false];
        }

        return ['items' => $items, 'is_default' => $visible === StrengthListQuery::COLUMNS, 'error' => $this->columnError, 'can_export' => $this->canExportTable()];
    }

    /** @return array<int, string> city id => menu label, the cities this account may list */
    private function cityMenu(): array
    {
        $en = app()->isLocale('en');

        return app(StrengthListQuery::class)->cities(auth()->user())->mapWithKeys(fn ($c) => [(int) $c->id => ($en ? $c->name_en : $c->name_ar).' · '.$c->code])->all();
    }

    /**
     * The filters in the column names (x-list.column-menu): several values for the trade, the neighbourhood, the currency and the city
     * (the same choices as the conditions panel), one status (the tab). Number and owner are what the search box searches.
     *
     * @return array<string, array<string, mixed>>
     */
    public function columnFilters(): array
    {
        $out = [];
        foreach ($this->plainFilters() as $key => $filter) {
            $chosen = $this->plainGet($key);
            $out[$key] = ['field' => $key, 'kind' => 'multi', 'label' => $filter['label'], 'options' => array_map('strval', $filter['options']), 'selected' => $chosen,
                'value' => $chosen === [] ? '' : (count($chosen) === 1 ? $chosen[0] : '__multi'), 'summary' => count($chosen) > 1 ? implode(app()->isLocale('en') ? ', ' : '، ', $chosen) : ''];
        }
        $cities = $this->cityMenu();
        if (count($cities) > 1) {
            $chosen = array_values(array_intersect(array_map('strval', $this->cities), array_map('strval', array_keys($cities))));
            $out['city'] = ['field' => 'city', 'kind' => 'multi', 'label' => __('hc.city'), 'options' => array_map('strval', $cities), 'selected' => $chosen,
                'value' => $chosen === [] ? '' : (count($chosen) === 1 ? $chosen[0] : '__multi'), 'summary' => count($chosen) > 1 ? __('hc.list_bar.cities_count', ['count' => count($chosen)]) : ''];
        }
        $out['status'] = ['field' => 'status', 'kind' => 'date', 'label' => __('strength.list.status'), 'value' => $this->tab, // drawn as one choice of a list: the tab
            'options' => array_combine(StrengthListQuery::STATUSES, array_map(fn ($s) => __('strength.status.'.$s), StrengthListQuery::STATUSES))];

        return $out;
    }

    public function setColumnFilter(string $field, string $value = ''): void
    {
        $value = trim(mb_substr($value, 0, 200));
        if ($field === 'status') {
            $this->tab = in_array($value, StrengthListQuery::STATUSES, true) ? $value : '';
        } elseif ($field === 'city') {
            if ($value === '' || array_key_exists((int) $value, $this->cityMenu())) {
                $this->cities = $value === '' ? [] : [(int) $value];
            }
        } elseif (isset($this->plainFilters()[$field])) {
            if ($value === '') {
                $this->plainSet($field, []);
            } elseif (array_key_exists($value, $this->plainFilters()[$field]['options'])) {
                $this->plainSet($field, [$value]);
            }
        }
        $this->resetPage();
    }

    /** One choice in the menu of a column name: the status, as its tab. */
    public function setFilterPreset(string $field, string $value): void
    {
        $field === 'status' && $this->setColumnFilter('status', $value);
    }

    public function toggleColumnValue(string $field, string $value): void
    {
        if ($field === 'city') {
            array_key_exists((int) $value, $this->cityMenu()) && $this->toggleCity((int) $value);

            return;
        }
        $this->togglePick($field, $value);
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
        Cache::put('strength-export:'.$token, ['account' => $account->id, 'state' => $this->pickedForFile() + $this->exportFilters()], now()->addMinutes(5));
        $this->redirect(route('strength.export', ['locale' => app()->getLocale(), 'token' => $token]));
    }

    protected function exportFilters(): array
    {
        return ['search' => $this->search, 'file' => $this->file, 'cities' => $this->cities, 'tab' => $this->tab, 'trade' => $this->trade, 'neighbourhood' => $this->neighbourhood,
            'currency' => $this->currency, 'sort' => $this->sort, 'dir' => $this->dir, 'columns' => $this->visibleColumns()];
    }

    public function render(StrengthListQuery $list): View
    {
        $account = auth()->user();
        $ids = $list->cityIds($account, $this->cities);
        $matching = $list->narrow($list->all($ids, $this->search, $this->file), ['trade' => $this->trade, 'neighbourhood' => $this->neighbourhood, 'currency' => $this->currency]);
        $counts = $matching->countBy('status');
        $rows = $list->sorted($this->tab === '' ? $matching : $matching->where('status', $this->tab), $this->sort, $this->dir);

        $page = max(1, $this->getPage());
        $per = in_array($this->perPage, StrengthListQuery::PER_PAGE, true) ? $this->perPage : StrengthListQuery::PER_PAGE[0];
        $paged = new LengthAwarePaginator($rows->forPage($page, $per)->values(), $rows->count(), $per, $page);

        $tab = fn (string $key, int $count, ?string $tone) => ['key' => $key, 'label' => $key === 'all' ? __('hc.list_bar.all') : __('strength.status.'.$key), 'count' => $count,
            'active' => ($key === 'all' ? '' : $key) === $this->tab, 'tone' => $tone];
        $tabs = [$tab('all', $matching->count(), null), $tab('excellent', (int) $counts->get('excellent', 0), 'ok'), $tab('good', (int) $counts->get('good', 0), 'info'),
            $tab('fair', (int) $counts->get('fair', 0), 'warn'), $tab('weak', (int) $counts->get('weak', 0), 'warn'), $tab('rejected', (int) $counts->get('rejected', 0), 'danger')];
        $bar = $this->plainBar($tabs, $rows->count(), $this->search, __('strength.list.search'), $this->cityMenu(), $this->cities, $this->canExportTable());

        return view('livewire.strength-list', [
            'rows' => $paged,
            'fileOrder' => app(FileOrder::class)->ofIds($rows->pluck('project_id')),
            'listBar' => $bar,
            'shown' => $this->visibleColumns(),
            'labels' => StrengthListQuery::columnLabels(),
            'numeric' => StrengthListQuery::NUMERIC,
            'direction' => $this->dir ?: StrengthListQuery::SORTS[$this->sort],
            'perPageChoices' => StrengthListQuery::PER_PAGE,
        ]);
    }
}
