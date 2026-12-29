<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Services\Agenda\Agenda;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * X17.3.6 (helper 10): the same list on a month calendar (<x-list.calendar>), beside the list. The look, the month and the day stay in the
 * address; the conditions, tabs and rights are the list's own. The list counts its rows per day of calendarMonth() and shows those of the
 * day calendarDay() gives under the calendar.
 */
trait HasCalendar
{
    #[Url(except: 'list')]
    public string $look = 'list';

    #[Url(as: 'cal', except: '')]
    public string $calMonth = '';

    #[Url(as: 'day', except: '')]
    public string $calDay = '';

    public function setLook(string $look): void
    {
        $this->look = $look === 'cal' ? 'cal' : 'list';
        $this->calendarMoved();
    }

    public function shiftMonth(int $by): void
    {
        $this->calMonth = Carbon::createFromFormat('Y-m-d', $this->calendarMonth().'-01')->addMonths($by > 0 ? 1 : -1)->format('Y-m');
        $this->calDay = '';
        $this->calendarMoved();
    }

    public function thisMonth(): void
    {
        $this->calMonth = '';
        $this->calDay = '';
        $this->calendarMoved();
    }

    public function pickDay(string $day): void
    {
        if ($this->isDayOfMonth($day)) {
            $this->calDay = $day;
            $this->calendarMoved();
        }
    }

    protected function onCalendar(): bool
    {
        return $this->look === 'cal';
    }

    /** The month shown, YYYY-MM: this month until another is chosen. */
    protected function calendarMonth(): string
    {
        return preg_match('/\A20\d{2}-(0[1-9]|1[0-2])\z/', $this->calMonth) === 1 ? $this->calMonth : now()->format('Y-m');
    }

    /** The day whose rows are shown: the chosen one, else today, else the first day of the month that has rows. @param  list<string>  $filled  days with rows, in order */
    protected function calendarDay(array $filled): string
    {
        return match (true) {
            $this->isDayOfMonth($this->calDay) => $this->calDay,
            now()->format('Y-m') === $this->calendarMonth() => now()->toDateString(),
            default => $filled[0] ?? $this->calendarMonth().'-01',
        };
    }

    /** @param  array<string, array{count: int, chips: list<array{text: string, class?: string, time?: ?string}>}>  $days  by date, only the days with rows */
    protected function calendar(array $days): array
    {
        ksort($days);

        return ['month' => $this->calendarMonth(), 'weeks' => Agenda::weeks($this->calendarMonth()), 'days' => $days, 'day' => $this->calendarDay(array_keys($days)),
            'total' => array_sum(array_column($days, 'count'))];
    }

    private function isDayOfMonth(string $day): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m) === 1 && str_starts_with($day, $this->calendarMonth()) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function calendarMoved(): void
    {
        method_exists($this, 'resetPage') && $this->resetPage();
        method_exists($this, 'clearPicked') && $this->clearPicked();
    }
}
