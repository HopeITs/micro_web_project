<x-layouts.hc :title="__('data.tab.explore')">
    {{-- X6.1: the source picker is the visible title of the page, so the heading is for screen readers. --}}
    <h1 class="sr-only">{{ __('data.title') }}</h1>
    {{-- X5.6: "All data" is a source of its own page: many groups at once, so a component of its own. --}}
    @if(request()->query('ds') === 'all')
        <livewire:all-data />
    @else
        <livewire:explore-page />
    @endif
</x-layouts.hc>
