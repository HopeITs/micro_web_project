@php
    $today = now()->toDateString();
    $locale = app()->getLocale();
    // Sums are per currency; the note stands only where there are two.
    $notes = array_values(array_filter([$relaxed ? __('hc.pay_view_relaxed') : null, $totals->count() > 1 ? __('finance.payments.currency_note') : null]));
@endphp
<div data-file-order="{{ $fileOrder }}">
    {{-- X17.2.4: the shared list screen; the tabs are the views of the schedule. The project number opens the project's finance page; a late instalment keeps its red mark whatever the columns. --}}
    <x-list.screen :rows="$rows" :table="$table" :bar="$listBar" :picker="$columnPicker" :screen="$screen" :add="$add" :analyze="$analyze" :error="$error" :notes="$notes"
        :tabs-label="__('finance.payments.view')" :link="fn ($row) => route('finance.show', ['locale' => $locale, 'project' => $row->project_id])" :link-title="__('finance.payments.open')"
        :late="fn ($row) => ! $row->row_paid && $row->row_due !== null && substr((string) $row->row_due, 0, 10) < $today"
        :picks="$calendar === null" :found="$found" :empty="$calendar === null ? null : __('finance.payments.calendar.none_day')">
        {{-- X17.3.6: the list or its calendar by due date; the picked rows belong to the list. --}}
        <x-slot:above>
            <x-list.calendar :look="$calendar === null ? 'list' : 'cal'" :month="$calendar['month'] ?? ''" :weeks="$calendar['weeks'] ?? []" :days="$calendar['days'] ?? []" :day="$calendar['day'] ?? ''">
                <x-slot:counts>@if($calendar !== null)<span data-month-count="{{ $calendar['total'] }}">{{ trans_choice('finance.payments.calendar.count', $calendar['total'], ['count' => number_format($calendar['total'])]) }}</span>@endif</x-slot:counts>
            </x-list.calendar>
        </x-slot:above>
    </x-list.screen>
</div>
