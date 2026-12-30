{{-- «تقريري»: the report screen (App\Livewire\ReportsPage) opened on the report filled by "add to report" (ReportBasket). --}}
<x-layouts.hc :title="__('basket.mine')">
    <livewire:reports-page :mine="true" />
</x-layouts.hc>
