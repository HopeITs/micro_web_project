{{--
    X6.4: the one header of Reports (the quick summary and the report documents, App\Support\DataHub; each tab keeps its permission
    rule). The data page (search, filter, download) is a menu item of its own and has no tabs.
    <x-hc.data-hub/> — the current tab is found from the route. :head="false": the tabs alone, for a page that carries its own heading (X17).
--}}
@props(['head' => true])
@php($tabs = auth()->user() ? \App\Support\DataHub::tabs(auth()->user()) : [])
@php($current = collect($tabs)->firstWhere('current', true))
@if($head)
<div class="hc-page-head hc-hub-head">
    <div>
        <h1>{{ __('data.reports_title') }}</h1>
        <p>{{ $current ? __('data.tab_hint.'.$current['key']) : __('data.reports_intro') }}</p>
    </div>
</div>
@endif
@if(count($tabs) > 1)
    <nav class="hc-hub-tabs" aria-label="{{ __('data.reports_title') }}" x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ inline: 'center', block: 'nearest' })">
        @foreach($tabs as $tab)
            <a href="{{ $tab['url'] }}" class="hc-hub-tab" data-hub-tab="{{ $tab['key'] }}" @if($tab['current']) aria-current="page" @endif>
                <x-hc.icon :name="$tab['icon']" :size="17"/><span>{{ __('data.tab.'.$tab['key']) }}</span>
            </a>
        @endforeach
    </nav>
@endif
