<x-layouts.hc :title="__('data.tab.explore')">
    <x-hc.data-hub/>
    {{-- X5.6: "All data" is a source of its own page: many groups at once, so a component of its own. --}}
    @if(request()->query('ds') === 'all')
        <livewire:all-data />
    @else
        <livewire:explore-page />
    @endif
</x-layouts.hc>
