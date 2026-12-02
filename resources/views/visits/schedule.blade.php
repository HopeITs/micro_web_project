<x-layouts.hc :title="__('visits.schedule.title')">
    <div class="hc-page-head"><div><h1>{{ __('visits.schedule.title') }}</h1><p>{{ __('visits.schedule.intro') }}</p></div></div>
    <x-hc.visits-hub/>
    <livewire:visit-schedule />
</x-layouts.hc>
