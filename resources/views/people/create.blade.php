<x-layouts.hc :title="__('people.new')">
    <x-hc.back :to="route('people.index', ['locale' => app()->getLocale()])" :label="__('people.back')"/>
    <div class="hc-page-head"><div><p class="hc-eyebrow">{{ __('people.title') }}</p><h1>{{ __('people.new') }}</h1><p>{{ __('people.new_intro') }}</p></div></div>
    <livewire:person-form />
</x-layouts.hc>
