<x-layouts.hc :title="\App\Support\Sections::has(request()->query('s')) ? __(\App\Support\Sections::ALL[request()->query('s')]['title']) : __('data.tab.explore')">
    {{-- X6.1: the source picker is the visible title of the page, so the heading is for screen readers. --}}
    @php($section = \App\Support\Sections::has(request()->query('s')) ? request()->query('s') : '')
    @if($section === '')
        <h1 class="sr-only">{{ __('data.title') }}</h1>
    @else
        <div class="hc-page-head"><div><h1>{{ __(\App\Support\Sections::ALL[$section]['title']) }}</h1></div></div>
        @include('partials.section-tabs', ['section' => $section, 'current' => request()->query('ds', 'projects')])
    @endif
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    {{-- X5.6: "All data" is a source of its own page: many groups at once, so a component of its own. --}}
    @if(request()->query('ds') === 'all')
        <h1 class="sr-only">{{ __('data.title') }}</h1>
        <livewire:all-data />
    @else
        {{-- W4: the «سجلات» mode of «البحث الذكي»; its head carries the page's heading. --}}
        <livewire:explore-page />
    @endif
</x-layouts.hc>
