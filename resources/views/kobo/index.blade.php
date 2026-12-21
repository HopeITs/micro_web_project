<x-layouts.hc :title="__('kobo.title')">
    <div class="hc-page-head"><div><h1>{{ __('kobo.title') }}</h1><p>{{ __('kobo.intro') }}</p></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-start">
            <livewire:project-picker target="kobo.visit.create" capability="visits.manage" :label="__('kobo.new_visit')" />
            @include('smart-search.analyze-button', ['ds' => 'search_kobo'])
            <x-hc.button variant="ghost" icon="globe" :href="route('offline.visits', ['locale' => app()->getLocale()])">{{ __('offline.page.link') }}</x-hc.button>
        </div>
    </div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:12px">{{ session('status') }}</x-hc.alert>@endif
    @include('partials.section-tabs', ['section' => 'kobo', 'current' => 'kobo'])
    <livewire:kobo-index />
</x-layouts.hc>
