<?php

namespace App\Livewire\Concerns;

use Livewire\Attributes\Url;

/**
 * X7 T10d: the from / to dates and the shared chips of the two audit lists (a date range is not a multi-choice filter, so the drawer shows
 * two date inputs and the bar one removable chip for the range). A date that is not a real day between 2000 and 2100 is dropped.
 */
trait HasAuditRange
{
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    public function updatedFrom(): void
    {
        $this->resetPage();
    }

    public function updatedTo(): void
    {
        $this->resetPage();
    }

    protected function cleanDate(string $value): string
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
            return '';
        }

        return $value;
    }

    /** @return array{from: string, to: string} */
    protected function rangeFilters(): array
    {
        return ['from' => $this->cleanDate($this->from), 'to' => $this->cleanDate($this->to)];
    }

    /** @return list<array{key: string, label: string, summary: string}> */
    protected function rangeChips(): array
    {
        $range = $this->rangeFilters();
        if ($range['from'] === '' && $range['to'] === '') {
            return [];
        }

        return [['key' => 'range', 'label' => __('audit.from').' / '.__('audit.to'), 'summary' => ($range['from'] ?: '…').' → '.($range['to'] ?: '…')]];
    }

    /** Clears the range chip; true when it was this chip. */
    protected function removeRange(string $key): bool
    {
        if ($key !== 'range') {
            return false;
        }
        $this->from = $this->to = '';
        $this->resetPage();

        return true;
    }
}
