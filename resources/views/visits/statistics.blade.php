<x-layouts.hc :title="__('visits.statistics.title')">
    <div class="hc-page-head"><div><h1>{{ __('visits.statistics.title') }}</h1><p>{{ __('visits.statistics.intro') }}</p></div></div>
    <x-hc.visits-hub/>
    <livewire:visitor-statistics />
</x-layouts.hc>
