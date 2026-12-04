@php($locale = app()->getLocale())
<x-layouts.hc :title="__('admin.title')">
    <div class="hc-page-head">
        <div><p class="hc-eyebrow">{{ __('hc.group_tools') }}</p><h1>{{ __('admin.title') }}</h1><p>{{ __('admin.intro') }}</p></div>
        <x-hc.button icon="plus" :href="route('admin.accounts.new', ['locale' => $locale])">{{ __('admin.new') }}</x-hc.button>
    </div>
    @include('admin._nav')

    {{-- X7 T10d: the list is live (shared list bar); its own access check runs on every round trip. --}}
    <livewire:admin-accounts-list/>
</x-layouts.hc>
