<x-layouts.hc :title="request()->query('ds') === 'all' ? __('data.all.title') : __('smart.title')">
    {{-- X5.6: "All data" is a source of its own page: many groups at once, so a component of its own. --}}
    @if(request()->query('ds') === 'all')
        <h1 class="sr-only">{{ __('data.title') }}</h1>
        <livewire:all-data />
    @else
        {{-- W4: the «سجلات» mode of «البحث الذكي»; its head carries the page's heading. --}}
        <livewire:explore-page />
    @endif
</x-layouts.hc>
