@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
@endphp
<x-layouts.hc :title="__('field.meeting.title')">
    <div class="hc-page-head"><div><h1>{{ __('field.meeting.title') }}</h1><p>{{ __('field.meeting.intro') }}</p></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <x-hc.button variant="secondary" icon="chart" :href="route('meetings.report', ['locale' => $locale])">{{ __('field.meeting.report') }}</x-hc.button>
            @if($creatable->count() === 1)
                <x-hc.button icon="plus" :href="route('meetings.create', ['locale' => $locale, 'city' => $creatable->first()->id])">{{ __('field.meeting.new') }}</x-hc.button>
            @elseif($creatable->count() > 1)
                {{-- One add button; with several writable cities a small menu asks which city the meeting belongs to. --}}
                <div class="hc-filter-add" x-data="{ open: {{ request()->boolean('new') ? 'true' : 'false' }} }" @click.outside="open = false" @keydown.escape.stop="open = false">
                    <button type="button" class="hc-btn hc-btn-primary" @click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="true" aria-controls="meeting-new-cities" data-open="new-meeting">
                        <x-hc.icon name="plus" :size="18"/>{{ __('field.meeting.new') }} <span aria-hidden="true">▾</span>
                    </button>
                    <div id="meeting-new-cities" class="hc-dropdown hc-city-menu" x-show="open" x-cloak role="menu" aria-label="{{ __('hc.cities') }}">
                        @foreach($creatable as $c)
                            <a class="hc-city-check" role="menuitem" href="{{ route('meetings.create', ['locale' => $locale, 'city' => $c->id]) }}">{{ $en ? $c->name_en : $c->name_ar }}</a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div></div>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:profession-meeting-list/>
</x-layouts.hc>
