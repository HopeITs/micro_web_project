<?php

namespace App\Livewire\Concerns;

use App\Models\WebAccount;
use App\Services\Ask\AskService;
use App\Support\CountCache;
use App\Support\Datasets\QuerySpec;
use App\Support\Datasets\SearchTerms;
use App\Support\ProjectStatus;
use Illuminate\Support\Facades\DB;

/**
 * X7 T8a (owner, 4 Dec 2026): the one-row list bar of the data page for every list, drawn by <x-hc.list-bar :bar="$this->listBar($total)">.
 * For a Livewire list that already uses HasSmartFilters (and optionally HasDatasetColumns) and has a public `$search`.
 * The list keeps its own `public array $cities` + toggleCity() (their addresses and saved views keep working); the bar only shows them.
 *
 * Hooks a list may override: listBarCities() [id => label], listTabs() (a row of tabs with counts; projectStageTabs() gives the
 * application path), selectTab($key), listBarPlaceholder(). askSearch() reads the search box as a question with the local parser.
 */
trait HasListBar
{
    use PicksCellValues;

    /** What the last question was not understood as (shown under the bar); cleared when the search changes. */
    public string $askNote = '';

    public function updatedHasListBar(string $property): void
    {
        if ($property === 'search') {
            $this->askNote = '';
        }
    }

    /**
     * The search box read as a question (the ask box's local parser; nothing leaves the server). What it understood replaces the
     * filters; the list's own cities stay. A city the question named moves to the list's city menu (never past the account's cities).
     */
    public function askSearch(AskService $service): void
    {
        $account = auth()->user();
        $key = $this->askDataset();
        $question = trim(mb_substr((string) $this->search, 0, AskService::MAX_LENGTH));
        $this->askNote = '';
        if ($key === null || $question === '' || ! $account instanceof WebAccount || ! $service->allowed($account, $key)) {
            return;
        }
        $result = $service->ask($account, $key, $question);
        if ($result === null) {
            return;
        }
        if ($result->isEmpty()) {
            $this->askNote = __('ask.nothing_understood');

            return;
        }
        $this->applyAsk($key, $result->spec());
        $this->moveCityFilterToList();
        if ($result->unknown !== []) {
            $this->askNote = __('ask.not_understood').' '.implode(app()->isLocale('en') ? ', ' : '، ', $result->unknown);
        }
    }

    /** A tab of listTabs() was clicked ('all' is the first tab). Lists with tabs override it. */
    public function selectTab(string $key): void {}

    /** @return list<array{key: string, label: string, count: int, active: bool, tone?: ?string}> tabs after "all"; none by default */
    protected function listTabs(): array
    {
        return [];
    }

    /** @return array<int|string, string> the cities of the city menu (only shown with two or more) */
    protected function listBarCities(): array
    {
        return [];
    }

    protected function listBarPlaceholder(): string
    {
        return __('hc.list_bar.search');
    }

    /** Everything <x-hc.list-bar> draws; $total is the number of rows the list shows (for "N results" and the drawer's button). */
    public function listBar(int $total): array
    {
        $account = auth()->user();
        $key = $this->askDataset();
        $filterBar = $this->filterBar();
        $tabs = $this->listTabs();
        if ($tabs !== []) {
            $active = collect($tabs)->contains(fn ($t) => $t['active']);
            $tabs = [['key' => 'all', 'label' => __('hc.list_bar.all'), 'count' => $this->listTabsTotal(), 'active' => ! $active, 'tone' => null], ...$tabs];
        }

        return [
            'id' => 'lb-'.$this->getId(),
            'search' => (string) $this->search,
            'placeholder' => $this->listBarPlaceholder(),
            'can_ask' => $key !== null && $account instanceof WebAccount && app(AskService::class)->allowed($account, $key),
            'ask_key' => $key,
            'ask_note' => $this->askNote,
            'filter_bar' => [...$filterBar, 'ask' => null],
            'chips' => $filterBar['chips'],
            'cities' => $this->listBarCities(),
            'chosen_cities' => property_exists($this, 'cities') ? array_map('strval', $this->cities) : [],
            'tabs' => $tabs,
            'total' => $total,
            'can_export' => method_exists($this, 'canExportTable') && $this->canExportTable(),
        ];
    }

    /** The count of the "all" tab: every filter but the one the tabs set. */
    protected function listTabsTotal(): int
    {
        $q = $this->filteredQuery($this->listTabsField())->toBase()->reorder();

        return (int) CountCache::remember('total', $q, fn () => $this->dataset()->countRows($q));
    }

    /** The filter field the tabs set (its own filter is left out of their counts). */
    protected function listTabsField(): ?string
    {
        return 'state';
    }

    // ---------------------------------------------------------------- the application path as tabs (lists whose dataset has `state`)

    /** @return list<array{key: string, label: string, count: int, active: bool, tone: ?string}> rows per stage under every other filter */
    protected function projectStageTabs(): array
    {
        $byState = $this->filteredQuery('state')->toBase()->reorder()->select('st.name_en')->selectRaw('COUNT(*) as n')->groupBy('st.name_en')->pluck('n', 'name_en');
        $active = $this->activeProjectStage();
        $out = [];
        foreach (ProjectStatus::tiles() as $group => $states) {
            $out[] = ['key' => $group, 'label' => __('hc.path_group_'.$group), 'count' => (int) collect($states)->sum(fn ($s) => $byState[$s] ?? 0),
                'active' => $active === $group, 'tone' => ProjectStatus::groupTone($group)];
        }

        return $out;
    }

    /** "all" removes the `state` filter; a stage sets it to that stage's states, a second click removes it. */
    protected function selectProjectStage(string $group): void
    {
        $ids = $this->projectStageStates()[$group] ?? [];
        $field = $this->dataset()->field('state');
        if ($group === 'all' || $ids === [] || $field === null || $this->activeProjectStage() === $group) {
            $this->removeFilter('state');

            return;
        }
        $this->put($field, 'in', $ids);
    }

    /** @return array<string, list<string>> stage => ids of its states */
    private function projectStageStates(): array
    {
        $ids = DB::table('project_states')->pluck('id', 'name_en');

        return array_map(fn (array $names) => array_values(array_map('strval', array_filter(array_map(fn ($n) => $ids[$n] ?? null, $names)))), ProjectStatus::groups());
    }

    private function activeProjectStage(): ?string
    {
        $filter = $this->filters['state'] ?? null;
        if (! is_array($filter) || ($filter['op'] ?? null) !== 'in') {
            return null;
        }
        $chosen = array_map('strval', (array) ($filter['values'] ?? []));
        sort($chosen);
        foreach ($this->projectStageStates() as $group => $ids) {
            sort($ids);
            if ($ids !== [] && $ids === $chosen) {
                return $group;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- X7 T11a: the filters under the column headers
    // The same filters the drawer edits (one state: a header filter shows as a chip and the other way round). The `city` column of a list
    // whose cities have their own menu edits that menu (`$cities` + toggleCity()), so it never reaches a city the menu does not offer.
    // Follow-up: ExplorePage still holds its own copy of setColumnFilter()/columnFilters() (single-choice header lists).

    /**
     * One column's filter, chosen under its header; an empty value removes it. A value the field cannot take (an unknown option, a number
     * without digits, an unknown date preset) changes nothing. Option fields set exactly that value; toggleColumnValue() adds and removes.
     */
    public function setColumnFilter(string $field, string $value = ''): void
    {
        $value = trim(mb_substr($value, 0, 200));
        if ($this->isListCityColumn($field)) {
            if ($value === '') {
                $this->cities = [];
                method_exists($this, 'resetPage') && $this->resetPage();
            } elseif (array_key_exists((int) $value, $this->listBarCities())) {
                $this->cities = [(int) $value];
                method_exists($this, 'resetPage') && $this->resetPage();
            }

            return;
        }
        $target = $this->offeredField($field);
        if ($target === null) {
            return;
        }
        if ($value === '') {
            $this->removeFilter($target->key);
        } elseif ($target->hasOptions()) {
            array_key_exists($value, $target->options()) && $this->put($target, 'in', [$value]);
        } elseif ($target->type === 'text') {
            $this->setFilterText($target->key, $value);
        } elseif ($target->type === 'number') {
            $numbers = $this->columnNumbers($value);
            $numbers !== [] && $this->put($target, 'in', $numbers);
        } elseif ($target->type === 'date') {
            $this->setFilterPreset($target->key, $value);
        }
    }

    /** A value ticked or unticked in a header's multi-choice list (the drawer's toggleFilterValue(); the city column edits the city menu). */
    public function toggleColumnValue(string $field, string $value): void
    {
        if ($this->isListCityColumn($field)) {
            array_key_exists((int) $value, $this->listBarCities()) && $this->toggleCity((int) $value);

            return;
        }
        $this->toggleFilterValue($field, $value);
    }

    /** Whether the table should stay (with its header filters) when no row matches. */
    public function columnFiltered(): bool
    {
        return $this->hasSmartFilters() || (property_exists($this, 'cities') && $this->cities !== []);
    }

    /**
     * What each column offers under its header: a box for words and numbers, a multi-choice list for coded values (and the cities),
     * ready periods for dates and a button to the drawer for amounts. `__multi` / `__range` stand for a filter the header cannot show as one
     * choice. $keys: the shown dataset columns (default), or [header key => dataset field] for a list that draws its own table.
     *
     * @return array<string, array{field: string, kind: string, label: string, value: string, options: array<string, string>, selected?: list<string>, summary?: string}>
     */
    public function columnFilters(?array $keys = null): array
    {
        $keys ??= method_exists($this, 'visibleColumns') ? $this->visibleColumns() : [];
        $offered = $this->offeredFields();
        $active = [...$this->sanitizeFilters($this->filters, false), ...$this->sanitizeFilters($this->textFilters, true)];
        $out = [];
        foreach ($keys as $column => $key) {
            $column = is_int($column) ? $key : $column;
            if ($this->isListCityColumn($key)) {
                $cities = array_map('strval', array_keys($this->listBarCities()));
                if (count($cities) > 1) {
                    $chosen = array_values(array_intersect(array_map('strval', $this->cities), $cities));
                    $out[$column] = ['field' => $key, 'kind' => 'multi', 'label' => $this->dataset()->field('city')?->label() ?? __('hc.cities'), 'options' => array_map('strval', $this->listBarCities()),
                        'selected' => $chosen, 'value' => $chosen === [] ? '' : (count($chosen) === 1 ? $chosen[0] : '__multi'),
                        'summary' => count($chosen) > 1 ? __('hc.list_bar.cities_count', ['count' => count($chosen)]) : ''];
                }

                continue;
            }
            $field = $offered[$key] ?? null;
            if ($field === null) {
                continue;
            }
            $filter = $active[$key] ?? null;
            $op = (string) ($filter['op'] ?? '');
            $values = array_map('strval', (array) ($filter['values'] ?? []));
            $entry = ['field' => $key, 'kind' => 'text', 'label' => $field->label(), 'value' => '', 'options' => []];
            if ($field->hasOptions()) {
                $selected = $op === 'in' ? $values : [];
                $entry = [...$entry, 'kind' => 'multi', 'options' => array_map('strval', $field->options()), 'selected' => $selected,
                    'value' => $filter === null ? '' : (count($selected) === 1 ? $selected[0] : '__multi'),
                    'summary' => $filter === null ? '' : $this->summary($field, $filter), 'hide' => $this->canHideValues($filter)];
            } elseif ($field->type === 'text' || $field->type === 'number') {
                $simple = in_array($op, ['contains', 'in'], true);
                $entry['value'] = $filter === null ? '' : ($simple ? implode(', ', $values) : $this->summary($field, $filter));
            } elseif ($field->type === 'date') {
                $preset = $op === 'between' && count($values) === 1;
                $entry = [...$entry, 'kind' => 'date', 'value' => $filter === null ? '' : ($preset ? $values[0] : '__range'),
                    'options' => array_combine(QuerySpec::DATE_PRESETS, array_map(fn ($p) => __('hc.filter_preset_'.$p), QuerySpec::DATE_PRESETS))];
            } else {
                $entry = [...$entry, 'kind' => 'range', 'value' => $filter === null ? '' : $this->summary($field, $filter)];
            }
            $out[$column] = $entry;
        }

        return $out;
    }

    /**
     * columnFilters() as <x-list.column-menu> draws them: also the words, numbers or range now in force, ready to be edited.
     *
     * "Not X" ticks every other value: what is ticked is what the list shows.
     *
     * @param  ?array<string, string>  $keys  column key => filter field
     */
    protected function columnMenusFor(?array $keys = null): array
    {
        $active = [...$this->sanitizeFilters($this->filters, false), ...$this->sanitizeFilters($this->textFilters, true)];

        return array_map(function (array $menu) use ($active) {
            $op = (string) ($active[$menu['field']]['op'] ?? '');
            $values = array_map('strval', (array) ($active[$menu['field']]['values'] ?? []));
            $two = $op === 'between' && count($values) === 2;
            if ($op === 'not_in' && $menu['kind'] === 'multi') {
                $menu['selected'] = array_values(array_diff(array_map('strval', array_keys($menu['options'])), $values));
            }

            return [...$menu, 'words' => in_array($op, ['contains', 'in'], true) ? implode(', ', $values) : '', 'from' => $two ? $values[0] : '', 'to' => $two ? $values[1] : ''];
        }, $this->columnFilters($keys));
    }

    /** The `city` column of a list whose cities have their own menu (the field is hidden from the drawer). */
    private function isListCityColumn(string $key): bool
    {
        return $key === 'city' && property_exists($this, 'cities') && in_array('city', $this->smartFilterHidden(), true);
    }

    /** @return list<string> the numbers written in a column's box; "DAM-1001" counts as 1001 (the city has its own column) */
    private function columnNumbers(string $value): array
    {
        $out = [];
        foreach (SearchTerms::split($value) as $term) {
            if (preg_match('/(\d+)\s*$/', $term, $m) === 1 && strlen($m[1]) <= 15) {
                $out[] = $m[1];
            }
        }

        return array_values(array_unique($out));
    }

    /** A `city` filter the question set goes to the list's own city menu, kept to the cities the menu offers. */
    private function moveCityFilterToList(): void
    {
        $filter = $this->filters['city'] ?? null;
        if ($filter === null || ! property_exists($this, 'cities') || ! in_array('city', $this->smartFilterHidden(), true)) {
            return;
        }
        unset($this->filters['city']);
        if (($filter['op'] ?? null) === 'in') {
            $offered = array_map('intval', array_keys($this->listBarCities()));
            $this->cities = array_values(array_intersect(array_map('intval', (array) $filter['values']), $offered));
        }
    }
}
