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
        :late="fn ($row) => ! $row->row_paid && $row->row_due !== null && substr((string) $row->row_due, 0, 10) < $today"/>
</div>
