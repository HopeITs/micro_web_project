@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
@endphp
<x-layouts.hc :title="__('field.meeting.title')">
    <div class="hc-page-head"><div><h1>{{ __('field.meeting.title') }}</h1><p>{{ __('field.meeting.intro') }}</p></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <x-hc.button variant="secondary" icon="chart" :href="route('meetings.report', ['locale' => $locale])">{{ __('field.meeting.report') }}</x-hc.button>
            @foreach($creatable as $c)<x-hc.button icon="plus" :href="route('meetings.create', ['locale' => $locale, 'city' => $c->id])">{{ __('field.meeting.new') }}@if($creatable->count() > 1) · {{ $en ? $c->name_en : $c->name_ar }}@endif</x-hc.button>@endforeach
        </div></div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:profession-meeting-list/>
</x-layouts.hc>
