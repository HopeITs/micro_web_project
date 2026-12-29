{{--
    X17.3.6 the month calendar at the top of a list's card, with the switch between list and calendar (first drawn for the agenda, X17.3.4):

        <x-list.calendar :look="$look" :month="'2026-12'" :weeks="Agenda::weeks($month)" :days="$days" :day="$day">
            <x-slot:counts> words beside the month </x-slot:counts>   <x-slot:day-tools> beside the name of the chosen day </x-slot:day-tools>
        </x-list.calendar>

    look: cal | list; the rows of the chosen day stand under it, drawn by the list. days: date => ['count' => rows of the day, 'chips' => [['text', 'class', 'time']]]
    (at most three are drawn on a wide screen; a phone shows the number). A chip is grey; is-done green, is-late red, is-canceled struck out.
    The component answers shiftMonth(±1), pickDay(date) and the calls named by `show` and `today-call` (App\Livewire\Concerns\HasCalendar).
    month-in-list: the list is one month too, so the month stays above it. Look: resources/css/modules/agenda.css.
--}}
@props(['look', 'month' => '', 'weeks' => [], 'days' => [], 'day' => '', 'show' => 'setLook', 'todayCall' => 'thisMonth', 'monthInList' => false])
@php
    // Syrian month names (كانون الأول, not ديسمبر).
    $ar = app()->isLocale('ar');
    $said = fn (string $date, string $format) => \Illuminate\Support\Carbon::parse($date)->locale($ar ? 'ar_SY' : 'en')->translatedFormat($format);
    $monthName = $month === '' ? '' : $said($month.'-01', 'F Y');
    $today = now()->toDateString();
    $cal = $look === 'cal';
@endphp
<div class="ag-head">
    @if($cal || $monthInList)
        <div class="ag-nav">
            <button type="button" class="hc-icon-btn" wire:click="shiftMonth(-1)" aria-label="{{ __('agenda.prev') }}" title="{{ __('agenda.prev') }}" data-month-prev><x-hc.icon name="chevron" class="ag-prev"/></button>
            <h2 data-month="{{ $month }}">{{ $monthName }}</h2>
            <button type="button" class="hc-icon-btn" wire:click="shiftMonth(1)" aria-label="{{ __('agenda.next') }}" title="{{ __('agenda.next') }}" data-month-next><x-hc.icon name="chevron" class="ag-next"/></button>
            <button type="button" class="hc-l-btn" wire:click="{{ $todayCall }}">{{ __('agenda.today') }}</button>
        </div>
    @endif
    <span class="ag-counts">{{ $counts ?? '' }}</span>
    <div class="ag-looks" role="group" aria-label="{{ __('agenda.looks.label') }}">
        @foreach(['cal' => 'calendar', 'list' => 'menu'] as $l => $icon)
            <button type="button" wire:click="{{ $show }}('{{ $l }}')" aria-pressed="{{ $look === $l ? 'true' : 'false' }}" data-look="{{ $l }}"><x-hc.icon :name="$icon" :size="18"/>{{ __('agenda.looks.'.$l) }}</button>
        @endforeach
    </div>
</div>
@if($cal)
    <div class="hc-agenda-month" role="grid" aria-label="{{ $monthName }}" wire:loading.class="opacity-60">
        <div class="hc-agenda-row hc-agenda-weekdays" role="row">@foreach(range(12, 18) as $n)@php($w = $said('2026-12-'.$n, $ar ? 'l' : 'D'))<span role="columnheader"><i class="ag-long">{{ $w }}</i><i class="ag-short">{{ preg_replace('/^ال/u', '', $w) }}</i></span>@endforeach</div>
        @foreach($weeks as $week)
            <div class="hc-agenda-row" role="row">
                @foreach($week as $d)
                    @if($d === null)<span class="hc-agenda-day is-out" role="gridcell"></span>
                    @else
                        @php($cell = $days[$d] ?? ['count' => 0, 'chips' => []])
                        <button type="button" role="gridcell" wire:key="d-{{ $d }}" wire:click="pickDay('{{ $d }}')" data-day="{{ $d }}" @if($cell['count']) data-count="{{ $cell['count'] }}" @endif
                            @class(['hc-agenda-day', 'is-today' => $d === $today, 'is-picked' => $d === $day]) aria-pressed="{{ $d === $day ? 'true' : 'false' }}">
                            <span class="hc-agenda-date num">{{ (int) substr($d, 8) }}</span>
                            @foreach(array_slice($cell['chips'], 0, 3) as $chip)
                                <span class="hc-agenda-chip {{ $chip['class'] ?? '' }}" title="{{ $chip['text'] }}">@if($chip['time'] ?? null)<bdi class="num">{{ $chip['time'] }}</bdi> @endif{{ $chip['text'] }}</span>
                            @endforeach
                            @if($cell['more'] ?? 0)<span class="hc-agenda-more">{{ __('agenda.more', ['n' => $cell['more']]) }}</span>@endif
                            @if($cell['count'])<span class="hc-agenda-dot num">{{ number_format($cell['count']) }}</span>@endif
                        </button>
                    @endif
                @endforeach
            </div>
        @endforeach
    </div>
    <div class="ag-day" data-day-sheet="{{ $day }}">
        <h2>{{ $said($day, 'l j F') }}</h2>
        {{ $dayTools ?? '' }}
    </div>
@endif
