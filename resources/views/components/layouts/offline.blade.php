@props(['title' => null])
{{--
    X10 T6: a light layout for the offline visits page. No Livewire, no account or city markup and no CSRF token in the page: the
    service worker keeps a copy of it, so it holds interface strings only. The page's script reads everything else from IndexedDB or
    from the JSON endpoints (the token comes from /offline/session).
--}}
@php
    $locale = app()->getLocale();
    $other = $locale === 'ar' ? 'en' : 'ar';
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="{{ asset('favicon.ico') }}?v=2" sizes="any">
    @include('partials.pwa-head')
    <title>{{ $title ? $title.' · ' : '' }}{{ __('hc.brand') }}</title>
    <script>try { var t = localStorage.getItem('hc.theme'); if (t === 'dark' || t === 'light') document.documentElement.dataset.theme = t; } catch (e) {}</script>
    @vite(['resources/css/app.css', 'resources/js/offline/visits.js'])
</head>
<body class="hc-offline">
<a class="skip-link" href="#main">{{ __('hc.skip') }}</a>
<header class="hc-header">
    <a class="hc-brand" href="{{ route('home', ['locale' => $locale]) }}" aria-label="{{ __('hc.brand') }} · {{ __('hc.organization') }}">
        <img class="hc-logo-micro" src="{{ asset('assets/brand/micro-projects.svg') }}" alt="{{ __('hc.brand') }}" width="96" height="35">
    </a>
    <div class="hc-header-actions">
        <a class="hc-icon-btn" href="{{ route('offline.visits', ['locale' => $other]) }}" lang="{{ $other }}" title="{{ $other === 'en' ? 'English' : 'العربية' }}" aria-label="{{ $other === 'en' ? 'English' : 'العربية' }}"><x-hc.icon name="globe"/></a>
    </div>
</header>
<main id="main" class="hc-main" tabindex="-1">
    {{ $slot }}
</main>
</body>
</html>
