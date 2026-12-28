{{-- One line of the sidebar (App\Support\Navigation). $item; $pin = it may be pinned to the top (kept in this browser only). --}}
@php($label = __('hc.nav_'.$item['key']))
<div class="hc-nav-row" @if($pin) data-nav-key="{{ $item['key'] }}" data-unpin="{{ __('hc.unpin', ['name' => $label]) }}" x-show="!isPinned(@js($item['key']))" @endif>
    <a class="hc-nav-link" href="{{ $item['url'] }}" @if($item['current']) aria-current="page" @endif :title="rail ? @js($label) : null"><x-hc.icon :name="$item['icon']"/><span class="hc-nav-label">{{ $label }}</span>@if($item['readonly'])<small class="hc-nav-ro">{{ __('hc.view_only') }}</small>@endif @if($item['badge'])<b class="hc-nav-badge" aria-label="{{ __('hc.badge_waiting', ['count' => $item['badge']]) }}">{{ $item['badge'] > 999 ? '999+' : $item['badge'] }}</b>@endif</a>
    @if($pin)<button type="button" class="hc-nav-pin" aria-pressed="false" aria-label="{{ __('hc.pin', ['name' => $label]) }}" title="{{ __('hc.pin', ['name' => $label]) }}" @click="toggle(@js($item['key']))"><x-hc.icon name="pin" :size="15"/></button>@endif
</div>
