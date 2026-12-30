<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Support\TableTools\PickedRows;
use Illuminate\Support\Arr;
use Livewire\Attributes\Renderless;

/**
 * X17.7 (owner, 30 Dec 2026: every table can be ticked, and the ticked rows get their own actions): the tick boxes of a list with its own query
 * (<x-list.plain :picks>), whose Excel then holds the ticked rows only. The component's export passes on pickedForFile() and its service
 * narrows the query with App\Support\TableTools\PickedRows. Shown only to those who may export.
 */
trait PicksForExcel
{
    use PicksRows;

    /** What the list shows now, as its Excel gets it. @return array<string, mixed> */
    abstract protected function exportFilters(): array;

    protected function pickScope(): string
    {
        return (string) json_encode(Arr::except($this->exportFilters(), ['sort', 'dir', 'columns', PickedRows::KEY]));
    }

    #[Renderless]
    public function pickedFigures(): array
    {
        return [];
    }

    /** Ticks made under other filters are dropped before the list is drawn. */
    public function renderingPicksForExcel(): void
    {
        $this->keepPicked();
    }
}
