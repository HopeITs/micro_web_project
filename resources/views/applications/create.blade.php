<x-layouts.hc :title="__('applications.new')">
    <div class="hc-pf fm">
        <x-hc.back :to="route('projects.index', ['locale' => app()->getLocale()])" :label="__('hc.back')"/>
        <x-form.head :title="__('applications.new')"/>
        @unless($draft)<livewire:application-drafts />@endunless
        <livewire:application-form :person-id="$personId" :draft="$draft" />
        <p class="fm-note">{{ __('applications.new_intro') }}</p>
    </div>
</x-layouts.hc>
