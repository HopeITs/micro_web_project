{{--
    X4 W2: the one header of "Data & reports". Every analytics page (workspace, statistics, search reports, report builder, downloads)
    opens with it, so they read as tabs of one page. The tabs come from App\Support\DataHub (each keeps its own permission rule).
    <x-hc.data-hub/> — the current tab is found from the route.
--}}
@php($tabs = auth()->user() ? \App\Support\DataHub::tabs(auth()->user()) : [])
@php($current = collect($tabs)->firstWhere('current', true))
<div class="hc-page-head hc-hub-head">
    <div>
        <h1>{{ __('data.title') }}</h1>
        <p>{{ $current ? __('data.tab_hint.'.$current['key']) : __('data.intro') }}</p>
    </div>
</div>
@if(count($tabs) > 1)
    <nav class="hc-hub-tabs" aria-label="{{ __('data.title') }}" x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ inline: 'center', block: 'nearest' })">
        @foreach($tabs as $tab)
            <a href="{{ $tab['url'] }}" class="hc-hub-tab" @if($tab['current']) aria-current="page" @endif>
                <x-hc.icon :name="$tab['icon']" :size="17"/><span>{{ __('data.tab.'.$tab['key']) }}</span>
            </a>
        @endforeach
    </nav>
@endif
