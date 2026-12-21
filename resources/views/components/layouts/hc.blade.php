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
    {{-- X7: density, applied before first paint like the theme --}}
    <script>try { if (localStorage.getItem('hc-density') === 'compact') document.documentElement.dataset.density = 'compact'; } catch (e) {}</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<script>try { if (localStorage.getItem('hc.rail') === '1') document.documentElement.classList.add('rail-pending'); } catch (e) {}</script>
<body x-data="{ nav: false, rail: document.documentElement.classList.contains('rail-pending'), theme: document.documentElement.dataset.theme || 'auto',
        setTheme(t) { this.theme = t; if (t === 'auto') { delete document.documentElement.dataset.theme } else { document.documentElement.dataset.theme = t } try { localStorage.setItem('hc.theme', t) } catch (e) {} },
        toggleRail() { this.rail = !this.rail; document.documentElement.classList.remove('rail-pending'); try { localStorage.setItem('hc.rail', this.rail ? '1' : '0') } catch (e) {} } }"
      :class="{ 'is-rail': rail }"
      x-init="const s = () => document.body.classList.toggle('is-scrolled', window.scrollY > 4); s(); window.addEventListener('scroll', s, { passive: true })"
      @keydown.escape.window="nav = false">
<a class="skip-link" href="#main">{{ __('hc.skip') }}</a>
<header class="hc-header">
    <button class="hc-icon-btn hc-menu-toggle" type="button" @click="nav = !nav" :aria-expanded="nav" aria-controls="hc-sidebar" aria-label="{{ __('hc.menu') }}"><x-hc.icon name="menu"/></button>
    <button class="hc-icon-btn hc-rail-toggle" type="button" @click="toggleRail()" :aria-pressed="rail" :aria-label="rail ? @js(__('hc.expand_menu')) : @js(__('hc.collapse_menu'))" :title="rail ? @js(__('hc.expand_menu')) : @js(__('hc.collapse_menu'))"><x-hc.icon name="menu"/></button>
    <a class="hc-brand" href="{{ route('home', ['locale' => $locale]) }}" aria-label="{{ __('hc.brand') }} · {{ __('hc.organization') }}">
        <img class="hc-logo-micro" src="{{ asset('assets/brand/micro-projects.svg') }}" alt="{{ __('hc.brand') }}" width="96" height="35">
    </a>
    <div class="hc-header-actions">
        @if($account)<livewire:command-palette />@endif
        @if($account && app(\App\Services\Staff\NotificationInboxService::class)->cities($account)->isNotEmpty())
            @php $unseen = app(\App\Services\Staff\NotificationInboxService::class)->count($account); @endphp
            <a class="hc-icon-btn" style="position:relative" href="{{ route('notifications.index', ['locale' => $locale]) }}" aria-label="{{ __('staff.nav_notifications') }}@if($unseen > 0) ({{ $unseen }})@endif" title="{{ __('staff.nav_notifications') }}"><x-hc.icon name="bell"/>@if($unseen > 0)<span class="hc-badge-dot" aria-hidden="true">{{ $unseen > 99 ? '99+' : $unseen }}</span>@endif</a>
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
    <nav aria-label="{{ __('hc.navigation') }}">
        @foreach($nav as $group => $items)
            @if($group === 'main')
                @foreach($items as $item)
                    @include('partials.nav-link')
                @endforeach
            @else
                {{-- X6.2: a group is folded unless it holds the current page; the narrow rail shows every icon. --}}
                @php $open = in_array(true, array_column($items, 'current'), true); @endphp
                <div @class(['hc-nav-section', 'is-open' => $open]) data-nav-group="{{ $group }}" x-data="{ open: {{ $open ? 'true' : 'false' }} }" :class="{ 'is-open': open }">
                    <button type="button" class="hc-nav-group" @click="open = !open" aria-expanded="{{ $open ? 'true' : 'false' }}" :aria-expanded="open" aria-controls="nav-group-{{ $group }}"><span>{{ __('hc.group_'.$group) }}</span><x-hc.icon name="chevron" :size="16"/></button>
                    <div class="hc-nav-items" id="nav-group-{{ $group }}">
                        @foreach($items as $item)
                            @include('partials.nav-link')
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
    </nav>
</aside>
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
    @foreach(\App\Support\Navigation::bottomBar($nav) as $item)
        <a href="{{ $item['url'] }}" @class(['is-add' => $item['key'] === 'new_application']) data-bottom="{{ $item['key'] }}" @if($item['current']) aria-current="page" @endif><span class="hc-bottombar-icon"><x-hc.icon :name="$item['icon']" :size="22"/></span><span>{{ __('hc.bottom_'.$item['key']) }}</span></a>
    @endforeach
    <button type="button" data-bottom="more" @click="nav = !nav" :aria-expanded="nav" aria-controls="hc-sidebar"><span class="hc-bottombar-icon"><x-hc.icon name="menu" :size="22"/></span><span>{{ __('hc.bottom_more') }}</span></button>
</nav>
@endif
@livewireScripts
</body>
</html>
