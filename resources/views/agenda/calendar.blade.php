{{-- X17.3.4: the top of the agenda's card: the month and its two looks (calendar or list), then the calendar and the name of the chosen day. --}}
<div class="ag-head">
    @unless($always)<div class="ag-nav">
        <button type="button" class="hc-icon-btn" wire:click="shiftMonth(-1)" aria-label="{{ __('agenda.prev') }}" title="{{ __('agenda.prev') }}" data-month-prev><x-hc.icon name="chevron" class="ag-prev"/></button>
        <h2 data-month="{{ $month }}">{{ $monthName }}</h2>
        <button type="button" class="hc-icon-btn" wire:click="shiftMonth(1)" aria-label="{{ __('agenda.next') }}" title="{{ __('agenda.next') }}" data-month-next><x-hc.icon name="chevron" class="ag-next"/></button>
        <button type="button" class="hc-l-btn" wire:click="today">{{ __('agenda.today') }}</button>
    </div>@endunless
    <span class="ag-counts">@foreach(\App\Services\Agenda\Agenda::STATUSES as $s)@if($counts[$s] ?? 0)<span>{{ __('agenda.status.'.$s) }}: <b class="num">{{ $counts[$s] }}</b></span>@endif @endforeach</span>
    <div class="ag-looks" role="group" aria-label="{{ __('agenda.looks.label') }}">
        @foreach(['cal' => 'calendar', 'list' => 'menu'] as $l => $icon)
            <button type="button" wire:click="show('{{ $l }}')" aria-pressed="{{ $look === $l ? 'true' : 'false' }}" data-look="{{ $l }}"><x-hc.icon :name="$icon" :size="18"/>{{ __('agenda.looks.'.$l) }}</button>
        @endforeach
    </div>
</div>
@if($look === 'cal')
    <div class="hc-agenda-month" role="grid" aria-label="{{ $monthName }}" wire:loading.class="opacity-60">
        <div class="hc-agenda-row hc-agenda-weekdays" role="row">@foreach($weekdays as $w)<span role="columnheader"><i class="ag-long">{{ $w }}</i><i class="ag-short">{{ preg_replace('/^ال/u', '', $w) }}</i></span>@endforeach</div>
        @foreach($weeks as $week)
            <div class="hc-agenda-row" role="row">
                @foreach($week as $d)
                    @if($d === null)<span class="hc-agenda-day is-out" role="gridcell"></span>
                    @else
                        @php($items = $byDay[$d] ?? [])
                        <button type="button" role="gridcell" wire:key="d-{{ $d }}" wire:click="pickDay('{{ $d }}')" data-day="{{ $d }}"
                            @class(['hc-agenda-day', 'is-today' => $d === $today, 'is-picked' => $d === $day]) aria-pressed="{{ $d === $day ? 'true' : 'false' }}">
                            <span class="hc-agenda-date num">{{ (int) substr($d, 8) }}</span>
                            @foreach(array_slice($items, 0, 3) as $it)
                                <span @class(['hc-agenda-chip', 'is-'.$it['status'], 'is-late' => $d < $today && in_array($it['status'], ['scheduled', 'in_progress'], true)]) title="{{ $it['kind'] }}">@if($it['starts_at'])<bdi class="num">{{ $it['starts_at'] }}</bdi> @endif{{ $it['kind'] }}</span>
                            @endforeach
                            @if(count($items) > 3)<span class="hc-agenda-more">{{ __('agenda.more', ['n' => count($items) - 3]) }}</span>@endif
                            @if($items !== [])<span class="hc-agenda-dot num" aria-label="{{ __('agenda.count', ['n' => count($items)]) }}">{{ count($items) }}</span>@endif
                        </button>
                    @endif
                @endforeach
            </div>
        @endforeach
    </div>
    <div class="ag-day" data-day-sheet="{{ $day }}">
        <h2>{{ $dayName($day) }}</h2>
        @if($canAdd)<button type="button" class="hc-l-btn" wire:click="add('{{ $day }}')" data-add-day><x-hc.icon name="plus" :size="18"/>{{ __('agenda.add_day') }}</button>@endif
    </div>
@endif
