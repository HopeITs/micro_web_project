<x-layouts.hc :title="__('visits.results.title')">
    <div class="hc-page-head"><div><h1>{{ __('visits.results.title') }}</h1><p>{{ __('visits.results.intro') }}</p></div></div>
    <x-hc.visits-hub/>
    <livewire:visit-results />
</x-layouts.hc>
