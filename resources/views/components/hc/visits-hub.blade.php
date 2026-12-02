{{-- X4 W3b: the tab strip of "Visits" (schedule, results, statistics); tabs come from App\Support\VisitsHub. One tab shows no strip. --}}
@php($tabs = auth()->user() ? \App\Support\VisitsHub::tabs(auth()->user()) : [])
@if(count($tabs) > 1)
    <nav class="hc-hub-tabs" aria-label="{{ __('hc.nav_visits') }}" x-data x-init="$el.querySelector('[aria-current]')?.scrollIntoView({ inline: 'center', block: 'nearest' })">
        @foreach($tabs as $tab)
            <a href="{{ $tab['url'] }}" class="hc-hub-tab" @if($tab['current']) aria-current="page" @endif>
                <x-hc.icon :name="$tab['icon']" :size="17"/><span>{{ $tab['label'] }}</span>
            </a>
        @endforeach
    </nav>
@endif
