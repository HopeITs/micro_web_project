<x-layouts.hc :title="__('hc.nav_legal_queue')">
    <div class="hc-page-head"><div><h1>{{ __('hc.nav_legal_queue') }}</h1><p>{{ __('queues.legal.page_intro') }}</p></div></div>
    <livewire:queue-page queue="legal" />
</x-layouts.hc>
