@props(['status'])
@php
    // An address that matches no route never reaches SetLocale, so the language comes from the address itself.
    $prefix = request()->segment(1);
    if (in_array($prefix, ['ar', 'en'], true)) {
        app()->setLocale($prefix);
    }
    $locale = app()->isLocale('en') ? 'en' : 'ar';
    // The language link reopens the same address; where that cannot work (a form post, no language in the address) it opens the home page.
    $switchUrl = in_array($prefix, ['ar', 'en'], true) && request()->isMethod('GET') ? null : url($locale === 'ar' ? 'en' : 'ar');
@endphp
<x-layouts.auth :title="__('projects.error_'.$status.'_title')" :switch-url="$switchUrl">
    <div class="hc-auth-fields">
        <p class="hc-hint">{{ __('projects.error_code', ['code' => $status]) }}</p>
        <p>{{ __('projects.error_'.$status.'_message') }}</p>
        {{-- Home opens for a signed-in user and sends anyone else to sign in; an unknown address carries no session to tell them apart. --}}
        <x-hc.button :href="route('home', ['locale' => $locale])" icon="home">{{ __('projects.back_home') }}</x-hc.button>
    </div>
</x-layouts.auth>
