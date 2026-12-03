<x-layouts.hc :title="__('data.tab.summary')">
    {{-- X6.4: Reports = the quick summary (this tab) and the report documents; the header and its tabs come from App\Support\DataHub. --}}
    <x-hc.data-hub/>
    <livewire:report-summary />
</x-layouts.hc>
