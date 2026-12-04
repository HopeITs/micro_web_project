@php
    $locale = app()->getLocale();
    $canSend = app(\App\Services\Staff\NotificationInboxService::class)->sendCities(auth()->user())->isNotEmpty();
@endphp
<x-layouts.hc :title="__('staff.notifications.title')">
    <div class="hc-page-head"><div><h1>{{ __('staff.notifications.title') }}</h1><p>{{ __('staff.notifications.intro') }}</p></div>
        @if($canSend)<x-hc.button icon="mail" :href="route('notifications.create', ['locale' => $locale])">{{ __('staff.notifications.send_title') }}</x-hc.button>@endif
    </div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    {{-- X7 T10b: the list is a live Livewire component on the shared list bar. --}}
    <livewire:notification-list />
</x-layouts.hc>
