<x-layouts.hc :title="__('data.reports_title')">
    {{-- X17: the tabs of Reports in one line; the heading is the statistics' own (the sentence of its conditions), as on the list. --}}
    <x-hc.data-hub :head="false"/>
    <livewire:pivot-workbench />
</x-layouts.hc>
