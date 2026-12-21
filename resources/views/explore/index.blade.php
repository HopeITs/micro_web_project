<x-layouts.hc :title="match (request()->query('s')) { 'requests' => __('hc.nav_requests'), 'people' => __('people.title'), default => __('data.tab.explore') }">
    {{-- X6.1: the source picker is the visible title of the page, so the heading is for screen readers. --}}
    @php($section = isset(\App\Support\Sections::SOURCES[request()->query('s')]) ? request()->query('s') : '')
    @if($section === '')
        <h1 class="sr-only">{{ __('data.title') }}</h1>
    @else
        <div class="hc-page-head"><div><p class="hc-eyebrow">{{ __('hc.group_applications') }}</p><h1>{{ $section === 'requests' ? __('hc.nav_requests') : __('people.title') }}</h1></div></div>
        @include('partials.section-tabs', ['section' => $section, 'current' => request()->query('ds', 'projects')])
    @endif
    {{-- X5.6: "All data" is a source of its own page: many groups at once, so a component of its own. --}}
    @if(request()->query('ds') === 'all')
        <livewire:all-data />
    @else
        <livewire:explore-page />
    @endif
</x-layouts.hc>
