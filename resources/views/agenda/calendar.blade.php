{{-- X17.3.4: the top of the agenda's card: the month and its two looks (calendar or list), then the calendar and the name of the chosen day (<x-list.calendar>). --}}
@php
    $days = array_map(fn (array $items) => ['count' => count($items), 'more' => count($items) - 3 > 0 ? count($items) - 3 : 0,
        'chips' => array_map(fn ($it) => ['text' => $it['kind'], 'time' => $it['starts_at'],
            'class' => 'is-'.$it['status'].($it['on_date'] < $today && in_array($it['status'], ['scheduled', 'in_progress'], true) ? ' is-late' : '')], array_slice($items, 0, 3))], $byDay);
@endphp
<x-list.calendar :look="$look" :month="$month" :weeks="$weeks" :days="$days" :day="$day" show="show" today-call="today" :month-in-list="! $always">
    <x-slot:counts>@foreach(\App\Services\Agenda\Agenda::STATUSES as $s)@if($counts[$s] ?? 0)<span>{{ __('agenda.status.'.$s) }}: <b class="num">{{ $counts[$s] }}</b></span>@endif @endforeach</x-slot:counts>
    <x-slot:day-tools>@if($canAdd)<button type="button" class="hc-l-btn" wire:click="add('{{ $day }}')" data-add-day><x-hc.icon name="plus" :size="18"/>{{ __('agenda.add_day') }}</button>@endif</x-slot:day-tools>
</x-list.calendar>
