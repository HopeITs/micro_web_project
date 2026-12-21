<?php

namespace App\Livewire\Concerns;

use App\Services\Reports\Saved\ReportBasket;
use Illuminate\Validation\ValidationException;

/**
 * X16 "+ to the report": the result is built exactly as "Add to a report" builds it (the component's addToReport(), with its checks
 * and what it leaves out), then appended to the account's report basket (ReportBasket) instead of opening the long editor. The
 * person stays on the screen; the browser event `basket-added` carries a short confirmation.
 */
trait AddsToBasket
{
    /** True while addToBasket() runs: addToReport() hands its payload to putInBasket() instead of redirecting. */
    private bool $toBasket = false;

    public function addToBasket(): void
    {
        $this->toBasket = true;
        try {
            $this->addToReport(null);
        } finally {
            $this->toBasket = false;
        }
    }

    /** @param  array{item: array, notes?: list<string>, page_title?: string, cities?: list<int>}  $payload */
    private function putInBasket(array $payload): void
    {
        try {
            $count = app(ReportBasket::class)->add($this->account(), $payload);
        } catch (ValidationException $e) {
            $this->error = collect($e->errors())->flatten()->first() ?? __('data.summary_not_addable');

            return;
        }
        $this->error = null;
        $this->dispatch('basket-added', count: $count, text: trim(__('basket.added', ['n' => $count]).' '.implode(' ', (array) ($payload['notes'] ?? []))));
    }
}
