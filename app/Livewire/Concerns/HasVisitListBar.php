<?php

namespace App\Livewire\Concerns;

/**
 * X7 T10c: the shared one-row list bar (<x-hc.list-bar>) for a Livewire list that has NO registered Dataset (Kobo, the visit schedule, the visit
 * results, the visitor statistics). A minimal adapter: the list names its drawer filters once (plainFields(): multi-choice options, or a date
 * range) and keeps its own query; this draws the bar array the component expects (chips, the "+ filter" menu, the editor) and answers the
 * same calls the bar makes (openFilter, closeFilter, removeFilter, toggleFilterValue, setFilterRange). «اسأل» reads the search box with PlainAsk (AsksInWords; only where there is a search box),
 * there are no saved views, and nothing here touches the data: a list reads its own properties through plainValues() / setPlainValues().
 *
 * The list also keeps `public array $cities` + toggleCity() and calls plainBar([...]) from render().
 */
trait HasVisitListBar
{
    use AsksInWords;

    /** The filter whose editor is open in the drawer. */
    public ?string $editingFilter = null;

    /**
     * @return array<string, array{label: string, type: string, options?: array<string, string>, counts?: array<string, int>, exclusive?: bool}>
     *                                                                                                                                           type "options" (multi-choice; `exclusive` allows exactly one) or "date" (a from-to range); only the fields currently offered
     */
    abstract protected function plainFields(): array;

    /** @return list<string> the chosen option values, or [from, to] of a date field (strings) */
    abstract protected function plainValues(string $key): array;

    /** Stores values the user chose (an empty list means "back to the default"); the list cleans them as its own properties require. */
    abstract protected function setPlainValues(string $key, array $values): void;

    /** @return list<string> what a field holds when nothing is chosen (shown without a chip); [] unless the list has a default */
    protected function plainDefault(string $key): array
    {
        return [];
    }

    private function plainField(string $key): ?array
    {
        return $this->plainFields()[$key] ?? null;
    }

    private function plainChanged(): void
    {
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    public function openFilter(string $field): void
    {
        $this->editingFilter = $this->plainField($field) !== null ? $field : null;
    }

    public function closeFilter(): void
    {
        $this->editingFilter = null;
    }

    /** The filters of the conditions panel, all at once (<x-list.panel-filters>); `openFilter` and its one editor stay for the old bar. */
    public function panelFilters(): array
    {
        $out = [];
        foreach ($this->plainFields() as $key => $f) {
            $values = array_map('strval', $this->plainValues($key));
            $out[] = ['key' => $key, 'label' => $f['label'], 'type' => $f['type'], 'exclusive' => (bool) ($f['exclusive'] ?? false),
                'from' => $f['type'] === 'date' ? ($values[0] ?? '') : '', 'to' => $f['type'] === 'date' ? ($values[1] ?? '') : '',
                'options' => array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => (string) $label, 'selected' => in_array((string) $value, $values, true)], array_keys($f['options'] ?? []), array_values($f['options'] ?? []))];
        }

        return $out;
    }

    /** One of the filters as the menu of a column name (<x-list.column-menu>); null when the list does not offer it now. */
    protected function columnFilter(string $key): ?array
    {
        $f = $this->plainField($key);
        if ($f === null || ! empty($f['exclusive'])) {
            return null;
        }
        $values = array_map('strval', $this->plainValues($key));
        $on = $values !== [] && $values !== array_map('strval', $this->plainDefault($key));

        return ['field' => $key, 'kind' => $f['type'] === 'date' ? 'date' : 'multi', 'value' => $on ? implode(',', $values) : '', 'options' => $f['options'] ?? [], 'selected' => $values, 'words' => '',
            'from' => $values[0] ?? '', 'to' => $values[1] ?? ''];
    }

    /** The column menu's "remove". */
    public function setColumnFilter(string $field, string $value = ''): void
    {
        $value === '' && $this->removeFilter($field);
    }

    public function removeFilter(string $field): void
    {
        if ($this->plainField($field) === null) {
            return;
        }
        $this->setPlainValues($field, []);
        $this->editingFilter = $this->editingFilter === $field ? null : $this->editingFilter;
        $this->plainChanged();
    }

    protected function askFilters(): array
    {
        return $this->plainFields();
    }

    protected function askSetFilter(string $key, array $values): void
    {
        $f = $this->plainField($key);
        if ($f === null) {
            return;
        }
        if (($f['type'] ?? '') === 'options') {
            $values = array_values(array_filter($values, fn ($v) => array_key_exists($v, $f['options'] ?? [])));
        }
        $this->setPlainValues($key, $values);
        $this->plainChanged();
    }

    /** Ticks or unticks one value of an option field ("exclusive" fields keep exactly the one clicked). */
    public function toggleFilterValue(string $field, string $value): void
    {
        $f = $this->plainField($field);
        if ($f === null || $f['type'] !== 'options' || ! array_key_exists($value, $f['options'] ?? [])) {
            return;
        }
        $current = array_map('strval', $this->plainValues($field));
        $values = ! empty($f['exclusive']) ? [$value] : (in_array($value, $current, true) ? array_values(array_diff($current, [$value])) : [...$current, $value]);
        $this->setPlainValues($field, $values);
        $this->plainChanged();
    }

    /** Date fields; either bound may be left empty, both empty goes back to the default. */
    public function setFilterRange(string $field, ?string $from = null, ?string $to = null): void
    {
        $f = $this->plainField($field);
        if ($f === null || $f['type'] !== 'date') {
            return;
        }
        $from = trim((string) $from);
        $to = trim((string) $to);
        $this->setPlainValues($field, $from === '' && $to === '' ? [] : [$from, $to]);
        $this->plainChanged();
    }

    /** Back to every default (the list's own clearFilters() calls it besides resetting cities and search). */
    protected function clearPlainFilters(): void
    {
        foreach (array_keys($this->plainFields()) as $key) {
            $this->setPlainValues($key, []);
        }
        $this->editingFilter = null;
    }

    /** What <x-hc.filter-bar> draws: the "+ filter" menu, a chip per filter that differs from its default, and the open editor. */
    private function plainFilterBar(): array
    {
        $fields = $this->plainFields();
        $menu = [];
        $chips = [];
        foreach ($fields as $key => $f) {
            $values = array_map('strval', $this->plainValues($key));
            $active = $values !== array_map('strval', $this->plainDefault($key)) && $values !== [];
            $menu[] = ['key' => $key, 'label' => $f['label'], 'active' => $active];
            if ($active) {
                $chips[] = ['key' => $key, 'label' => $f['label'], 'summary' => $this->plainSummary($f, $values)];
            }
        }

        $editor = null;
        if ($this->editingFilter !== null && isset($fields[$this->editingFilter])) {
            $key = $this->editingFilter;
            $f = $fields[$key];
            $values = array_map('strval', $this->plainValues($key));
            if ($f['type'] === 'date') {
                $editor = ['key' => $key, 'label' => $f['label'], 'type' => 'date', 'op' => 'between', 'values' => count($values) === 2 ? $values : ['', ''], 'ops' => []];
            } else {
                $options = [];
                foreach ($f['options'] ?? [] as $value => $label) {
                    $options[] = ['value' => (string) $value, 'label' => (string) $label, 'count' => isset($f['counts']) ? (int) ($f['counts'][$value] ?? 0) : null, 'selected' => in_array((string) $value, $values, true)];
                }
                $editor = ['key' => $key, 'label' => $f['label'], 'type' => 'select', 'op' => 'in', 'values' => $values, 'options' => $options, 'ops' => []];
            }
        }

        return ['menu' => $menu, 'chips' => $chips, 'editor' => $editor, 'presets' => [], 'views' => null, 'ask' => null];
    }

    private function plainSummary(array $field, array $values): string
    {
        if ($field['type'] === 'date') {
            [$from, $to] = [$values[0] ?? '', $values[1] ?? ''];

            return $from !== '' && $to !== '' ? $from.' – '.$to : ($from !== '' ? '≥ '.$from : '≤ '.$to);
        }
        $labels = array_map(fn ($v) => (string) ($field['options'][$v] ?? $v), $values);
        $shown = implode('، ', array_slice($labels, 0, 2));

        return count($labels) > 2 ? $shown.' +'.(count($labels) - 2) : $shown;
    }

    /**
     * Everything <x-hc.list-bar> draws.
     *
     * @param  array{total: int, search?: string, placeholder?: string, tabs?: list<array{key: string, label: string, count: int, active: bool, tone?: ?string}>, cities?: array<int|string, string>, can_export?: bool, with_search?: bool, with_filters?: bool}  $parts
     */
    protected function plainBar(array $parts): array
    {
        $filterBar = $this->plainFilterBar();
        $cities = $parts['cities'] ?? [];
        $ask = $this->askBar($parts['tabs'] ?? [], $cities, (bool) ($parts['with_search'] ?? true), (bool) ($parts['with_filters'] ?? true) && $this->plainFields() !== []);

        return $ask + [
            'id' => 'lb-'.$this->getId(),
            'search' => (string) ($parts['search'] ?? ''),
            'placeholder' => $parts['placeholder'] ?? __('hc.list_bar.search'),
            'filter_bar' => $filterBar,
            'chips' => $filterBar['chips'],
            'cities' => $cities,
            'chosen_cities' => property_exists($this, 'cities') ? array_map('strval', $this->cities) : [],
            'tabs' => $parts['tabs'] ?? [],
            'total' => $parts['total'],
            'can_export' => (bool) ($parts['can_export'] ?? false),
            'with_search' => (bool) ($parts['with_search'] ?? true),
            'with_filters' => (bool) ($parts['with_filters'] ?? true),
        ];
    }

    /** One tab entry: counted rows and whether it is the chosen one. */
    protected function plainTab(string $key, string $label, int $count, bool $active): array
    {
        return ['key' => $key, 'label' => $label, 'count' => $count, 'active' => $active, 'tone' => null];
    }

    /** A city menu from the account's cities (name and code, as the other lists). @param iterable<object> $cities */
    protected function plainCityMenu(iterable $cities): array
    {
        $en = app()->isLocale('en');
        $out = [];
        foreach ($cities as $c) {
            $out[(int) $c->id] = ($en ? $c->name_en : $c->name_ar).' · '.$c->code;
        }

        return $out;
    }
}
