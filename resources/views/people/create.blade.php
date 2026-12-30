<x-layouts.hc :title="__('people.new')">
    <div class="hc-pf fm">
        <x-hc.back :to="route('people.index', ['locale' => app()->getLocale()])" :label="__('people.back')"/>
        <x-form.head :title="__('people.new')"/>
        <p class="fm-note"><x-hc.icon name="warning" :size="17"/> {{ __('people.new_intro') }}</p>
        <livewire:person-form />
    </div>
</x-layouts.hc>
