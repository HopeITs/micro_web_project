<?php

namespace App\Livewire\Concerns;

/** X17.3.2: a multi-choice filter of HasPlainListBar inside the menu of the column it belongs to (the `filter` of a column of <x-list.plain>). */
trait FiltersInColumns
{
    /** @return array{field: string, kind: string, options: array, selected: list<string>, value: string}|null null when there is nothing to choose */
    protected function columnPick(string $key): ?array
    {
        $options = $this->plainFilters()[$key]['options'] ?? [];
        $chosen = $this->plainGet($key);

        return $options === [] ? null : ['field' => $key, 'kind' => 'multi', 'options' => $options, 'selected' => $chosen, 'value' => implode(',', $chosen)];
    }

    /** "Remove this column's condition": $column is the filter the column holds (columnPick() names it). */
    public function setColumnFilter(string $column, string $value): void
    {
        $value === '' && $this->removeFilter($this->pickOf($column));
    }

    /** The filter of a column when the two have different names. */
    protected function pickOf(string $column): string
    {
        return $column;
    }
}
