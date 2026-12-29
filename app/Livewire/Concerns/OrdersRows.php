<?php

namespace App\Livewire\Concerns;

use App\Support\RowOrder;

/** X17.3.2: the order from the column names for a list whose rows are put together in PHP. The list declares `public string $sort = ''` (kept in the address). */
trait OrdersRows
{
    /** @return array<string, list<string>> see RowOrder::apply() */
    abstract protected function orders(): array;

    /** `date` ascending, `-date` descending, '' the usual order. */
    public function sortTo(string $choice): void
    {
        $this->sort = isset($this->orders()[ltrim($choice, '-')]) ? $choice : '';
    }

    protected function ordered(array $rows): array
    {
        return RowOrder::apply($rows, $this->sort, $this->orders());
    }
}
