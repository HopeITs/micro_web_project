@props(['title' => null])
@php
    $account = auth()->user();
    $locale = app()->getLocale();
    $other = $locale === 'ar' ? 'en' : 'ar';
    $route = request()->route();
    // Route::view includes internal defaults (view/status); only URL placeholders are path parameters.
    $pathParameters = $route ? array_intersect_key($route->parameters(), array_flip($route->parameterNames())) : [];
    $languageUrl = $route?->getName() ? route($route->getName(), array_merge(request()->query(), $pathParameters, ['locale' => $other])) : url($other);
    $nav = $account ? \App\Support\Navigation::for($account) : [];
    $sidebar = \App\Support\Navigation::sidebar($nav);
    $new = $account ? \App\Support\NewMenu::for($account) : [];
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="{{ asset('favicon.ico') }}?v=2" sizes="any">
    @include('partials.pwa-head')
    <title>{{ $title ? $title.' · ' : '' }}{{ __('hc.brand') }}</title>
    <script>try { var t = localStorage.getItem('hc.theme'); if (t === 'dark' || t === 'light') document.documentElement.dataset.theme = t; } catch (e) {}</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<script>try { if (localStorage.getItem('hc.rail') === '1') document.documentElement.classList.add('rail-pending'); } catch (e) {}</script>
<body x-data="{ nav: false, make: false, rail: document.documentElement.classList.contains('rail-pending'), theme: document.documentElement.dataset.theme || 'auto',
        setTheme(t) { this.theme = t; if (t === 'auto') { delete document.documentElement.dataset.theme } else { document.documentElement.dataset.theme = t } try { localStorage.setItem('hc.theme', t) } catch (e) {} },
        toggleRail() { this.rail = !this.rail; document.documentElement.classList.remove('rail-pending'); try { localStorage.setItem('hc.rail', this.rail ? '1' : '0') } catch (e) {} } }"
      :class="{ 'is-rail': rail }"
      x-init="const s = () => document.body.classList.toggle('is-scrolled', window.scrollY > 4); s(); window.addEventListener('scroll', s, { passive: true })"
      @keydown.escape.window="make ? make = false : nav = false">
<a class="skip-link" href="#main">{{ __('hc.skip') }}</a>
<header class="hc-header">
    <button class="hc-icon-btn hc-menu-toggle" type="button" @click="nav = !nav" :aria-expanded="nav" aria-controls="hc-sidebar" aria-label="{{ __('hc.menu') }}"><x-hc.icon name="menu"/></button>
    <a class="hc-brand hc-header-brand" href="{{ route('home', ['locale' => $locale]) }}" aria-label="{{ __('hc.brand') }} · {{ __('hc.organization') }}">
        <img class="hc-logo-micro" src="{{ asset('assets/brand/micro-projects.svg') }}" alt="{{ __('hc.brand') }}" width="96" height="35">
    </a>
    {{-- X17.1: the wide search box is the palette's own button (Ctrl+K and "/" open it too). --}}
    @if($account)<livewire:command-palette />@endif
    <div class="hc-header-actions">
        @if($account && app(\App\Services\Staff\NotificationInboxService::class)->cities($account)->isNotEmpty())
            @php $unseen = app(\App\Services\Staff\NotificationInboxService::class)->count($account); @endphp
            <a class="hc-icon-btn hc-bell" href="{{ route('notifications.index', ['locale' => $locale]) }}" aria-label="{{ __('staff.nav_notifications') }}@if($unseen > 0) ({{ $unseen }})@endif" title="{{ __('staff.nav_notifications') }}"><x-hc.icon name="bell"/>@if($unseen > 0)<span class="hc-badge-dot" aria-hidden="true">{{ $unseen > 99 ? '99+' : $unseen }}</span>@endif</a>
        @endif
        <div style="position:relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
            <button class="hc-icon-btn" type="button" @click="open = !open" :aria-expanded="open" aria-label="{{ __('hc.theme') }}" title="{{ __('hc.theme') }}">
                <x-hc.icon name="sun" x-show="theme !== 'dark'"/><x-hc.icon name="moon" x-show="theme === 'dark'" x-cloak/>
            </button>
            <div class="hc-dropdown" x-show="open" x-cloak>
                <button type="button" @click="setTheme('light'); open = false"><x-hc.icon name="sun" :size="18"/>{{ __('hc.theme_light') }}</button>
                <button type="button" @click="setTheme('dark'); open = false"><x-hc.icon name="moon" :size="18"/>{{ __('hc.theme_dark') }}</button>
                <button type="button" @click="setTheme('auto'); open = false"><x-hc.icon name="settings" :size="18"/>{{ __('hc.theme_auto') }}</button>
            </div>
        </div>
        <a class="hc-icon-btn" data-language-switch href="{{ $languageUrl }}" lang="{{ $other }}" title="{{ $other === 'en' ? 'English' : 'العربية' }}" aria-label="{{ $other === 'en' ? 'English' : 'العربية' }}"><x-hc.icon name="globe"/></a>
        @if($account)
        <div style="position:relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
            <button class="hc-icon-btn" type="button" @click="open = !open" :aria-expanded="open" aria-label="{{ __('hc.account') }}"><x-hc.icon name="user"/></button>
            <div class="hc-dropdown" x-show="open" x-cloak>
                <div class="who"><strong class="ltr">{{ $account->username }}</strong>{{ __('hc.signed_in') }}</div>
                @if(Route::has('account.password'))<a href="{{ route('account.password', ['locale' => $locale]) }}"><x-hc.icon name="settings" :size="18"/>{{ __('account.change_title') }}</a>@endif
                <x-hc.install-app x-on:click="open = false"/>
                <form method="POST" action="{{ route('auth.logout', ['locale' => $locale]) }}" data-offline-wipe data-account="{{ (int) $account->getAuthIdentifier() }}" data-confirm="{{ __('offline.page.signout_confirm') }}">@csrf<button type="submit"><x-hc.icon name="logout" :size="18"/>{{ __('hc.logout') }}</button></form>
            </div>
        </div>
        @endif
    </div>
</header>
<button class="hc-backdrop" x-show="nav" x-cloak @click="nav = false" tabindex="-1" aria-label="{{ __('hc.close_menu') }}"></button>
<aside id="hc-sidebar" class="hc-sidebar" :class="{ 'is-open': nav }">
    <div class="hc-sidebar-head">
        <a class="hc-brand" href="{{ route('home', ['locale' => $locale]) }}" aria-label="{{ __('hc.brand') }} · {{ __('hc.organization') }}">
            <img class="hc-logo-micro" src="{{ asset('assets/brand/micro-projects.svg') }}" alt="{{ __('hc.brand') }}" width="110" height="40">
        </a>
        <button class="hc-icon-btn hc-rail-toggle" type="button" @click="toggleRail()" :aria-pressed="rail" :aria-label="rail ? @js(__('hc.expand_menu')) : @js(__('hc.collapse_menu'))" :title="rail ? @js(__('hc.expand_menu')) : @js(__('hc.collapse_menu'))"><x-hc.icon name="menu"/></button>
        @if($new)<button type="button" class="hc-btn hc-btn-primary hc-new-btn" data-new-open @click="make = !make" :aria-expanded="make" aria-expanded="false" aria-haspopup="dialog" aria-controls="hc-new" title="{{ __('hc.new_menu') }}"><x-hc.icon name="plus" :size="18"/><span>{{ __('hc.new_menu') }}</span></button>@endif
    </div>
    {{-- X17.1: the daily items, then the groups. The pinned items are kept in this browser only (hcSidebar in resources/js/app.js). --}}
    <nav class="hc-nav" aria-label="{{ __('hc.navigation') }}" x-data="hcSidebar(@js($account ? (int) $account->getAuthIdentifier() : 0))">
        @foreach($sidebar as $group => $section)
            @if($group === 'main')
                @foreach($section['items'] as $item)
                    @include('partials.nav-link', ['pin' => false])
                @endforeach
                @if(count($sidebar) > 1)
                    <div class="hc-nav-pins" x-show="pinned().length" x-cloak role="group" aria-label="{{ __('hc.pinned') }}">
                        <p class="hc-nav-group-title">{{ __('hc.pinned') }}</p>
                        <template x-for="item in pinned()" :key="item.key">
                            <div class="hc-nav-row">
                                <a class="hc-nav-link" :href="item.url" :aria-current="item.current ? 'page' : null" :title="rail ? item.label : null"><span class="hc-nav-icon" x-html="item.icon"></span><span x-text="item.label"></span><small class="hc-nav-ro" x-show="item.note" x-text="item.note"></small></a>
                                <button type="button" class="hc-nav-pin" aria-pressed="true" :aria-label="item.unpin" :title="item.unpin" @click="toggle(item.key)"><x-hc.icon name="pin" :size="15"/></button>
                            </div>
                        </template>
                    </div>
                @endif
            @else
                {{-- A group is folded by its heading; which ones start open is decided in Navigation::sidebar. The narrow rail shows every icon. --}}
                @php $open = $section['open']; @endphp
                <div @class(['hc-nav-section', 'is-open' => $open]) data-nav-group="{{ $group }}" x-data="{ open: {{ $open ? 'true' : 'false' }} }" :class="{ 'is-open': open }" x-show="groupHasItems($el)" @hc-nav-all.window="open = $event.detail">
                    <button type="button" class="hc-nav-group" @click="open = !open" aria-expanded="{{ $open ? 'true' : 'false' }}" :aria-expanded="open" aria-controls="nav-group-{{ $group }}"><span>{{ __('hc.group_'.$group) }}</span><x-hc.icon name="chevron" :size="16"/></button>
                    <div class="hc-nav-items" id="nav-group-{{ $group }}">
                        @foreach($section['items'] as $item)
                            @include('partials.nav-link', ['pin' => true])
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
        @if(count($sidebar) > 2)
            @php $allOpen = ! in_array(false, array_column($sidebar, 'open'), true); @endphp
            <button type="button" class="hc-nav-all" x-data="{ all: {{ $allOpen ? 'true' : 'false' }} }" @click="all = !all; $dispatch('hc-nav-all', all)" x-text="all ? @js(__('hc.fold_groups')) : @js(__('hc.open_groups'))">{{ __($allOpen ? 'hc.fold_groups' : 'hc.open_groups') }}</button>
        @endif
        @if($account)<a class="hc-nav-link hc-nav-guide" data-guide-link href="{{ route('guide', ['locale' => $locale]) }}" @if(request()->routeIs('guide')) aria-current="page" @endif :title="rail ? @js(__('guide.nav')) : null"><x-hc.icon name="info"/><span class="hc-nav-label">{{ __('guide.nav') }}</span></a>@endif
    </nav>
</aside>
@if($new)
{{-- X17.1: the "New" menu: a small window beside its button on a wide screen, a panel at the bottom on a phone. Its rules are in App\Support\NewMenu. --}}
<button class="hc-new-backdrop" type="button" x-show="make" x-cloak @click="make = false" tabindex="-1" aria-label="{{ __('hc.close') }}"></button>
<div id="hc-new" class="hc-new" role="dialog" aria-modal="true" aria-labelledby="hc-new-title" x-show="make" x-cloak x-trap="make"
     @keydown.arrow-down.prevent="$focus.wrap().next()" @keydown.arrow-up.prevent="$focus.wrap().previous()">
    <div class="hc-new-head"><h2 id="hc-new-title">{{ __('hc.new_menu_title') }}</h2><button type="button" class="hc-icon-btn" @click="make = false" aria-label="{{ __('hc.close') }}"><x-hc.icon name="x" :size="18"/></button></div>
    <ul>
        @foreach($new as $entry)
            <li><a href="{{ $entry['url'] }}" @if($loop->first) autofocus @endif data-new="{{ $entry['key'] }}" @click="make = false; nav = false"><x-hc.icon :name="$entry['icon']" :size="19"/><span>{{ $entry['label'] }}</span></a></li>
        @endforeach
    </ul>
</div>
@endif
<main id="main" class="hc-main" tabindex="-1">
    @if(app()->environment('local') || config('app.data_notice') === 'real')<x-hc.alert type="warning" class="mb-4" style="margin-block-end:16px">{{ __(config('app.data_notice') === 'real' ? 'hc.real_data_notice' : 'hc.synthetic_notice') }}</x-hc.alert>@endif
    @if(session()->has('last_login'))
        <x-hc.alert type="info" style="margin-block-end:16px" data-last-login>
            @if(session('last_login')){{ __('hc.last_login', ['when' => \Illuminate\Support\Carbon::parse(session('last_login'))->setTimezone(\App\Services\Staff\AuditLogService::TIMEZONE)->locale(app()->getLocale())->translatedFormat(app()->getLocale() === 'ar' ? 'l j F Y، الساعة H:i' : 'l j F Y, H:i')]) }}@else{{ __('hc.first_login_welcome') }}@endif
        </x-hc.alert>
    @endif
    {{ $slot }}
</main>
@if($account)
<nav class="hc-bottombar" aria-label="{{ __('hc.bottom_navigation') }}">
    @foreach(\App\Support\Navigation::bottomBar($nav, $new !== []) as $item)
        @if($item['key'] === 'new')
            <button type="button" class="is-add" data-bottom="new" @click="make = !make; nav = false" :aria-expanded="make" aria-expanded="false" aria-haspopup="dialog" aria-controls="hc-new"><span class="hc-bottombar-icon"><x-hc.icon name="plus" :size="22"/></span><span>{{ __('hc.bottom_new') }}</span></button>
        @else
            <a href="{{ $item['url'] }}" data-bottom="{{ $item['key'] }}" @if($item['current']) aria-current="page" @endif><span class="hc-bottombar-icon"><x-hc.icon :name="$item['icon']" :size="22"/></span><span>{{ __('hc.bottom_'.$item['key']) }}</span></a>
        @endif
    @endforeach
    <button type="button" data-bottom="more" @click="nav = !nav" :aria-expanded="nav" aria-controls="hc-sidebar"><span class="hc-bottombar-icon"><x-hc.icon name="menu" :size="22"/></span><span>{{ __('hc.bottom_more') }}</span></button>
</nav>
@endif
@livewireScripts
</body>
</html>
