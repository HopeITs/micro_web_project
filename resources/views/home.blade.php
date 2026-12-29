{{-- "Today" (X17.1.4): one arrangement by role. A manager: figures, where the files stand, what is asked, the cities. The others: what is
     asked, beside it today's activities and the chart with their two figures. Whoever has nothing to do: the figures and where the files
     stand. The pins come last. --}}
@php
    $ar = app()->isLocale('ar');
    $work = $today['segments'] !== [];
    $cities = implode($ar ? '، ' : ', ', $today['cities']);
@endphp
<x-layouts.hc :title="__('hc.nav_home')">
    <div @class(['hc-td', 'is-quiet' => ! $work]) data-today>
        <h1>{{ __($today['manager'] ? 'desk.title_manager' : 'desk.title') }} <small>{{ now()->locale($ar ? 'ar_SY' : 'en')->translatedFormat('l j F Y') }}@if($cities !== '') · {{ $cities }}@endif</small></h1>
        @if($today['changes'])
            <p class="hc-td-changes"><a class="hc-td-link" href="{{ $today['changes']['href'] }}" data-changes="{{ $today['changes']['count'] }}">{{ trans_choice('desk.changes', $today['changes']['count'], ['count' => number_format($today['changes']['count'])]) }}</a></p>
        @endif
        @includeWhen(! $work && ($today['agenda']['rows'] ?? []) !== [], 'desk.agenda')
        @if($today['manager'] || ! $work)
            @include('desk.figures', ['wide' => true])
            @include('desk.flow')
        @endif
        <div class="hc-td-cols">
            @if($work)
                <div class="hc-td-stack">@include('desk.todo')</div>
            @endif
            <div class="hc-td-stack">
                @includeWhen($work, 'desk.agenda')
                @includeWhen($today['attention'], 'desk.attention')
                @include('desk.chart', ['figures' => $work && ! $today['manager']])
                <livewire:my-desk/>
            </div>
        </div>
    </div>
</x-layouts.hc>
