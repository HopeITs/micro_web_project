<?php

namespace App\Livewire\Concerns;

/**
 * X17.3.6: a value in a cell is a condition of its column (<x-list.value>), for a list over a registered dataset. It only ever sets a filter the
 * column offers this account, with one of its own choices; the component has HasSmartFilters and setColumnFilter().
 */
trait PicksCellValues
{
    /** $how: 'only' this value, 'not' this value, 'all' takes the column's condition off. */
    public function pickCellValue(string $field, string $value, string $how = 'only'): void
    {
        $f = $this->offeredField($field);
        if ($how === 'all') {
            $this->setColumnFilter($field);
        } elseif ($how === 'only' && ($f === null || $f->hasOptions())) {
            $this->setColumnFilter($field, $value); // the cities of a list with a city menu are no filter of its dataset
        } elseif ($how === 'not' && $f?->hasOptions() && array_key_exists($value, $f->options())) {
            ['op' => $op, 'values' => $values] = $this->filters[$f->key] ?? ['op' => 'not_in', 'values' => []];
            $values = array_map('strval', $values);
            $left = array_values(array_diff($values, [$value]));
            if ($op === 'not_in') {
                $this->put($f, 'not_in', [...$left, $value]);
            } elseif ($op === 'in' && $left !== [] && $left !== $values) {
                $this->put($f, 'in', $left);
            }
        }
    }

    /** Whether "hide" means something beside the column's present condition: the list engine can say "not", and other values are shown too. */
    protected function canHideValues(?array $filter): bool
    {
        $op = $filter['op'] ?? 'not_in';

        return $op === 'not_in' || ($op === 'in' && count($filter['values']) > 1);
    }
}
