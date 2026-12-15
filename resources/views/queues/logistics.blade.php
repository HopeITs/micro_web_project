<x-layouts.hc :title="__('hc.nav_logistics_queue')">
    <div class="hc-page-head"><div><h1>{{ __('hc.nav_logistics_queue') }}</h1><p>{{ __('queues.logistics.page_intro') }}</p></div></div>
    <livewire:queue-page queue="logistics" />
</x-layouts.hc>
