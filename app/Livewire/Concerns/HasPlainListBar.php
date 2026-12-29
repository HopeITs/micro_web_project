<?php

namespace App\Livewire\Concerns;

/**
 * X7 T10b (owner, 4 Dec 2026): the shared list bar for a list that has no registered Dataset (task board, attachments, notifications).
 * The list keeps its own query and describes its multi-choice filters; <x-hc.list-bar :bar="$listBar"> draws the bar and
 * <x-hc.plain-filters :filters="$this->plainFilterSections()"/> goes into its `drawer` slot. «اسأل» reads the search box with PlainAsk (AsksInWords).
 */
trait HasPlainListBar
{
    use AsksInWords;

    /** @return array<string, array{label: string, options: array<int|string, string>, group?: ?string}> filter key => its choices (value => label) */
    abstract protected function plainFilters(): array;

    /** @return list<string> what is chosen for a filter (strings) */
    abstract protected function plainGet(string $key): array;

    /** @param  list<string>  $values */
    abstract protected function plainSet(string $key, array $values): void;

    protected function askFilters(): array
    {
        return $this->plainFilters();
    }

    protected function askSetFilter(string $key, array $values): void
    {
        $options = $this->plainFilters()[$key]['options'] ?? null;
        if ($options !== null) {
            $this->plainSet($key, array_values(array_filter($values, fn ($v) => array_key_exists($v, $options))));
        }
    }

    /** Ticks or unticks one choice of a filter; a value that is not one of the filter's choices is ignored. */
    public function togglePick(string $key, string $value): void
    {
        $options = $this->plainFilters()[$key]['options'] ?? null;
        if ($options === null || ! array_key_exists($value, $options)) {
            return;
        }
        $chosen = $this->plainGet($key);
        $this->plainSet($key, in_array($value, $chosen, true) ? array_values(array_diff($chosen, [$value])) : [...$chosen, $value]);
        $this->plainReset();
    }

    /**
     * X17.3.6: a value in a cell is a condition of its column (<x-list.value>): 'only' this value, 'all' takes the column's condition off. These
     * lists have no "not", so nothing else is offered.
     */
    public function pickCellValue(string $key, string $value, string $how = 'only'): void
    {
        if ($key === 'city' && isset($this->askMenu['cities'][$value])) {
            $this->cities = [];
            $how === 'only' && $this->toggleCity((int) $value);
        } elseif (array_key_exists($value, $this->plainFilters()[$key]['options'] ?? [])) {
            $how === 'only' && $this->plainSet($key, [$value]);
            $how === 'all' && $this->plainSet($key, []);
        }
        $this->plainReset();
    }

    // What EasesSearching needs from a list that uses it.

    protected function cleanLast(): void
    {
        foreach ($this->plainFilters() as $key => $filter) {
            $this->plainSet($key, array_values(array_filter($this->plainGet($key), fn ($v) => array_key_exists($v, $filter['options']))));
        }
    }

    /** The city menu as last drawn; plainBar() keeps it. */
    protected function lastCities(): array
    {
        return $this->askMenu['cities'];
    }

    protected function lastWords(): array
    {
        $open = property_exists($this, 'tab') ? ($this->askMenu['tabs'][$this->tab]['label'] ?? null) : null;

        return [...($open === null ? [] : [$open]), ...$this->plainWords()];
    }

    /** @return list<string> the search, the cities and the filters as they are now, in words */
    protected function plainWords(): array
    {
        $comma = app()->isLocale('en') ? ', ' : '، ';
        $words = trim($this->{$this->askSearchProperty()});
        $cities = array_map(fn ($name) => explode(' · ', $name)[0], array_intersect_key($this->askMenu['cities'], array_flip($this->cities)));

        return [...($words === '' ? [] : [__('lists.search_chip').': '.$words]),
            ...($cities === [] ? [] : [__('hc.city').': '.implode($comma, $cities)]),
            ...array_map(fn (array $c) => $c['label'].': '.$c['summary'], $this->plainChips())];
    }

    public function removeFilter(string $key): void
    {
        if ($key === 'file' && property_exists($this, 'file')) { // OnOneFile
            $this->file = null;
            $this->plainReset();
        }
        if (isset($this->plainFilters()[$key])) {
            $this->plainSet($key, []);
            $this->plainReset();
        }
    }

    /** The chip of the bar was clicked: the drawer opens in the browser, nothing to do here. */
    public function openFilter(string $key): void {}

    protected function plainReset(): void
    {
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    /** @return list<array{key: string, label: string, summary: string}> */
    protected function plainChips(): array
    {
        $chips = [];
        foreach ($this->plainFilters() as $key => $filter) {
            $chosen = $this->plainGet($key);
            if ($chosen === []) {
                continue;
            }
            $labels = array_map(fn ($v) => (string) ($filter['options'][$v] ?? $v), $chosen);
            $chips[] = ['key' => $key, 'label' => $filter['label'], 'summary' => implode(app()->isLocale('en') ? ', ' : '، ', $labels)];
        }

        return $chips;
    }

    /** @return list<array{key: string, label: string, group: ?string, options: list<array{value: string, label: string, selected: bool}>}> for <x-hc.plain-filters> */
    public function plainFilterSections(): array
    {
        $out = [];
        foreach ($this->plainFilters() as $key => $filter) {
            $chosen = $this->plainGet($key);
            $out[] = ['key' => $key, 'label' => $filter['label'], 'group' => $filter['group'] ?? null,
                'options' => array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => (string) $label, 'selected' => in_array((string) $value, $chosen, true)], array_keys($filter['options']), array_values($filter['options']))];
        }

        return $out;
    }

    /**
     * What <x-hc.list-bar> draws.
     *
     * @param  list<array{key: string, label: string, count: int, active: bool, tone?: ?string}>  $tabs  the complete row of tabs (including "all" if wanted)
     * @param  array<int|string, string>  $cities  the city menu (only shown with two or more)
     * @param  list<int|string>  $chosenCities
     */
    protected function plainBar(array $tabs, int $total, string $search, string $placeholder, array $cities, array $chosenCities, bool $canExport): array
    {
        return $this->askBar($tabs, $cities, true, $this->plainFilters() !== []) + [
            'id' => 'lb-'.$this->getId(), 'search' => $search, 'placeholder' => $placeholder,
            'chips' => [...(method_exists($this, 'fileChips') ? $this->fileChips() : []), ...$this->plainChips()], 'cities' => $cities, 'chosen_cities' => array_map('strval', $chosenCities), 'tabs' => $tabs, 'total' => $total, 'can_export' => $canExport,
        ];
    }
}
