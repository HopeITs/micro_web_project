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
