<x-layouts.hc :title="__('strength.list.title')">
    <x-hc.back :to="route('home', ['locale' => app()->getLocale()])" :label="__('hc.back_to.home')"/>
    <div class="hc-page-head"><div><h1>{{ __('strength.list.title') }}</h1><p>{{ __('strength.list.intro') }}</p></div></div>
    <livewire:strength-list />
</x-layouts.hc>
