<?php

namespace App\Livewire\Concerns;

use App\Support\Datasets\Dataset;
use App\Support\Datasets\QuerySpec;
use Closure;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * X17.2 (Stitch 4): picked rows of a list drawn with <x-list.frame> / <x-list.table>, for a component on HasSmartFilters.
 *
 * The browser keeps the ticks in $picked (row ids as text) and sends them with the next request. With $pickedAll the whole filtered list
 * is picked and $picked holds the rows taken out of it, so "select all" never turns into a long list of ids.
 * An action reads them through onPicked(): while it runs, the picked rows are one more filter (the hidden field Dataset::ROW) in
 * $textFilters, so exports, totals, reports and statistics go through the list's own query (city scope and permission included), and the ids
 * travel where text filters travel: server-side tokens and the session, never an address or a saved view.
 *
 * The component gives pickScope() (what the ticks belong to: they are dropped when it changes) and pickedFigures() (the totals of the
 * picked rows), calls keepPicked() in render(), and wraps its own actions: onPicked(fn () => ...).
 */
trait PicksRows
{
    /** @var list<string> */
    public array $picked = [];

    public bool $pickedAll = false;

    #[Locked]
    public string $pickedFor = '';

    private bool $pickApplied = false;

    /** The source, filters, conditions and search the ticks were made under (not the order, the page or the columns). */
    abstract protected function pickScope(): string;

    /** @return list<array{label: string, value: string, unit: string}> the totals of the picked rows, for the line under the table */
    #[Renderless]
    abstract public function pickedFigures(): array;

    protected function keepPicked(): void
    {
        $scope = md5($this->pickScope());
        if ($this->pickedFor !== '' && $this->pickedFor !== $scope) {
            $this->clearPicked();
        }
        $this->pickedFor = $scope;
    }

    public function clearPicked(): void
    {
        $this->picked = [];
        $this->pickedAll = false;
    }

    /** @return array{picked?: array{ids: list<string>, all: bool}} the ticks as one more filter of a list's Excel (App\Support\TableTools\PickedRows) */
    protected function pickedForFile(): array
    {
        return $this->picking() ? ['picked' => ['ids' => array_values(array_filter($this->picked, 'is_string')), 'all' => $this->pickedAll]] : [];
    }

    protected function picking(): bool
    {
        return $this->pickedAll || $this->picked !== [];
    }

    /** Runs $do on the picked rows, or on the whole list when none is picked. A pick that cannot be read stops with a message: never the whole list instead. */
    protected function onPicked(Closure $do): mixed
    {
        if ($this->pickApplied || ! $this->picking()) {
            return $do();
        }
        $filter = $this->pickedFilter();
        if ($filter === null) {
            $this->error = __('lists.too_many_picked', ['max' => QuerySpec::MAX_VALUES]);

            return null;
        }
        $kept = $this->textFilters;
        $this->pickApplied = true;
        try {
            if ($filter !== []) {
                $this->textFilters[Dataset::ROW] = $filter;
            }

            return $do();
        } finally {
            $this->textFilters = $kept;
            $this->pickApplied = false;
        }
    }

    /** @return array{op: string, values: list<string>}|array{}|null the row filter; [] when the whole list is meant; null when it cannot be built */
    private function pickedFilter(): ?array
    {
        $ids = array_values(array_unique(array_map('strval', array_filter($this->picked, 'is_scalar'))));
        if (array_filter($ids, fn (string $id) => preg_match('/\A[0-9][0-9-]{0,60}\z/', $id) !== 1) !== []) {
            return null;
        }
        // The list may already show picked rows only (it came back from their statistics): the new pick stays inside them.
        $base = $this->textFilters[Dataset::ROW] ?? null;
        $within = $base === null ? null : array_map('strval', (array) $base['values']);
        if ($this->pickedAll) {
            $filter = match ($base['op'] ?? null) {
                'in' => ['op' => 'in', 'values' => array_values(array_diff($within, $ids))],
                default => ['op' => 'not_in', 'values' => array_values(array_unique([...$within ?? [], ...$ids]))],
            };
            if ($filter['op'] === 'not_in' && $filter['values'] === []) {
                return [];
            }
        } else {
            $filter = ['op' => 'in', 'values' => match ($base['op'] ?? null) {
                'in' => array_values(array_intersect($ids, $within)),
                'not_in' => array_values(array_diff($ids, $within)),
                default => $ids,
            }];
        }

        return QuerySpec::filterErrors($this->dataset(), ['field' => Dataset::ROW, ...$filter]) === [] ? $filter : null;
    }
}
