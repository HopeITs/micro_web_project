@php
    $locale = app()->getLocale();
    // Syrian month names (كانون الأول, not ديسمبر).
    $dateLocale = $locale === 'ar' ? 'ar_SY' : 'en';
    $dayName = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->locale($dateLocale)->translatedFormat('l j F');
    $weekdays = collect(range(0, 6))->map(fn ($i) => \Illuminate\Support\Carbon::parse('2026-12-12')->addDays($i)->locale($dateLocale)->translatedFormat($locale === 'ar' ? 'l' : 'D'));
    $tone = ['scheduled' => 'info', 'in_progress' => 'warn', 'done' => 'ok', 'delayed' => 'warn', 'canceled' => null];
@endphp
<div data-agenda>
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif

    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-agenda-head">
            <div class="hc-agenda-nav">
                <x-hc.button size="sm" variant="ghost" wire:click="shiftMonth(-1)" :aria-label="__('agenda.prev')" data-month-prev>‹</x-hc.button>
                <h2 data-month="{{ $month }}">{{ $monthName }}</h2>
                <x-hc.button size="sm" variant="ghost" wire:click="shiftMonth(1)" :aria-label="__('agenda.next')" data-month-next>›</x-hc.button>
                <x-hc.button size="sm" variant="secondary" wire:click="today">{{ __('agenda.today') }}</x-hc.button>
            </div>
            <span class="muted hc-agenda-counts">
                @foreach(\App\Services\Agenda\Agenda::STATUSES as $s)@if($counts[$s] ?? 0)<span>{{ __('agenda.status.'.$s) }}: <b class="num">{{ $counts[$s] }}</b></span>@endif @endforeach
            </span>
            @if($canAdd)<x-hc.button size="sm" icon="plus" wire:click="add" data-agenda-add>{{ __('agenda.add') }}</x-hc.button>@endif
        </div>

        <div class="hc-agenda-month" role="grid" aria-label="{{ $monthName }}" wire:loading.class="opacity-60">
            <div class="hc-agenda-row hc-agenda-weekdays" role="row">@foreach($weekdays as $w)<span role="columnheader">{{ $w }}</span>@endforeach</div>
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
                                    <span class="hc-agenda-chip is-{{ $it['status'] }}">@if($it['starts_at'])<bdi class="num">{{ $it['starts_at'] }}</bdi> @endif{{ $it['kind'] }}</span>
                                @endforeach
                                @if(count($items) > 3)<span class="hc-agenda-more">{{ __('agenda.more', ['n' => count($items) - 3]) }}</span>@endif
                                @if($items !== [])<span class="hc-agenda-dot num" aria-label="{{ __('agenda.count', ['n' => count($items)]) }}">{{ count($items) }}</span>@endif
                            </button>
                        @endif
                    @endforeach
                </div>
            @endforeach
        </div>
    </x-hc.card>

    {{-- The sheet of the chosen day. --}}
    <x-hc.card :title="$dayName($day)" data-day-sheet="{{ $day }}">
        @if($canAdd)
            <x-slot:actions><x-hc.button size="sm" variant="secondary" icon="plus" wire:click="add('{{ $day }}')">{{ __('agenda.add_day') }}</x-hc.button></x-slot:actions>
        @endif
        @if($dayRows === [])
            <p class="muted" style="margin:0">{{ __('agenda.none_day') }}</p>
        @else
            <ul class="hc-agenda-list">
                @foreach($dayRows as $r)
                    <li wire:key="a-{{ $r['id'] }}" data-activity="{{ $r['id'] }}" data-status="{{ $r['status'] }}">
                        <div class="hc-agenda-time num">@if($r['starts_at']){{ $r['starts_at'] }}@if($r['ends_at'])–{{ $r['ends_at'] }}@endif @else — @endif</div>
                        <div class="hc-agenda-body">
                            <strong>{{ $r['kind'] }}</strong>
                            <x-hc.badge :tone="$tone[$r['status']]">{{ __('agenda.status.'.$r['status']) }}</x-hc.badge>
                            <span class="muted">{{ __('agenda.places.'.$r['kind_place']) }}</span>
                            @if($r['project'])<div><a href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}#progress"><bdi>{{ $r['project'] }}</bdi></a>@if($r['beneficiary']) · {{ $r['beneficiary'] }}@endif</div>@endif
                            <div class="muted">{{ implode('، ', array_column($r['team'], 'name')) }}@if($r['place']) · {{ $r['place'] }}@endif</div>
                            @if($r['by_step'])<div class="hc-hint">{{ __('agenda.by_step', ['step' => $r['step']]) }}</div>@endif
                            @if($r['result'])<div>{{ __('agenda.result') }}: {{ $r['result'] }}</div>@endif
                            @if($r['note'])<div class="muted">{{ $r['note'] }}</div>@endif
                        </div>
                        @if($r['can_edit'])
                            <div class="hc-agenda-actions">
                                @if(in_array($r['stored_status'], \App\Services\Agenda\Agenda::OPEN, true) && ! $r['by_step'])
                                    <x-hc.button size="sm" wire:click="markDone({{ $r['id'] }})" data-done="{{ $r['id'] }}">{{ __('agenda.mark_done') }}</x-hc.button>
                                @endif
                                <x-hc.button size="sm" variant="secondary" wire:click="edit({{ $r['id'] }})" data-edit="{{ $r['id'] }}">{{ __('agenda.edit') }}</x-hc.button>
                                <x-hc.button size="sm" variant="ghost" wire:click="delete({{ $r['id'] }})" wire:confirm="{{ __('agenda.confirm_delete') }}" data-delete="{{ $r['id'] }}">{{ __('agenda.delete') }}</x-hc.button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-hc.card>

    @if($editing !== null)
        <x-hc.card :title="$editing === 0 ? __('agenda.new') : __('agenda.change')" id="agenda-form">
            <form wire:submit="save" class="hc-agenda-form" data-agenda-form>
                <x-hc.field :label="__('agenda.kind')" for="ag-kind" :error="$errors->first('form.kind_id')" required>
                    <select class="hc-select" id="ag-kind" wire:model.live="form.kind_id" required>
                        <option value="">—</option>
                        @foreach(['external', 'internal'] as $p)
                            <optgroup label="{{ __('agenda.places.'.$p) }}">
                                @foreach($kinds->where('place', $p) as $k)<option value="{{ $k->id }}">{{ $k->name }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('agenda.date')" for="ag-date" :error="$errors->first('form.on_date')" required>
                    <input class="hc-input" type="date" id="ag-date" wire:model="form.on_date" required>
                </x-hc.field>
                <x-hc.field :label="__('agenda.from')" for="ag-from" :error="$errors->first('form.ends_at')">
                    <input class="hc-input" type="time" id="ag-from" wire:model="form.starts_at">
                </x-hc.field>
                <x-hc.field :label="__('agenda.to')" for="ag-to">
                    <input class="hc-input" type="time" id="ag-to" wire:model="form.ends_at">
                </x-hc.field>
                <x-hc.field :label="__('agenda.project')" for="ag-project" :error="$errors->first('form.project')" :hint="__('agenda.project_hint')">
                    <input class="hc-input" type="text" id="ag-project" dir="ltr" wire:model.live.debounce.500ms="form.project" placeholder="ALP-1184" autocomplete="off">
                </x-hc.field>
                @if(count($manageCities) > 1)
                    <x-hc.field :label="__('agenda.city')" for="ag-city" :error="$errors->first('form.city_id')" :hint="__('agenda.city_hint')">
                        <select class="hc-select" id="ag-city" wire:model.live="form.city_id">
                            <option value="">—</option>
                            @foreach($manageCities as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @elseif($errors->has('form.city_id'))<p class="hc-error" role="alert">{{ $errors->first('form.city_id') }}</p>
                @endif
                <x-hc.field :label="__('agenda.where')" for="ag-place">
                    <input class="hc-input" type="text" id="ag-place" wire:model="form.place" maxlength="255">
                </x-hc.field>
                <x-hc.field :label="__('agenda.status_label')" for="ag-status">
                    <select class="hc-select" id="ag-status" wire:model="form.status">
                        @foreach(\App\Services\Agenda\Agenda::STATUSES as $s)<option value="{{ $s }}">{{ __('agenda.status.'.$s) }}</option>@endforeach
                    </select>
                </x-hc.field>
                <fieldset class="hc-agenda-team">
                    <legend>{{ __('agenda.team') }} <span aria-hidden="true">*</span></legend>
                    @if($candidates->isEmpty())<p class="muted" style="margin:0">{{ __('agenda.team_city_first') }}</p>@endif
                    @foreach($candidates as $c)
                        <label class="hc-check"><input type="checkbox" value="{{ $c->id }}" wire:model="form.team"> {{ $c->username }}</label>
                    @endforeach
                    @error('form.team')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <x-hc.field :label="__('agenda.result')" for="ag-result" class="is-wide">
                    <textarea class="hc-textarea" id="ag-result" wire:model="form.result" rows="2" maxlength="5000"></textarea>
                </x-hc.field>
                <x-hc.field :label="__('agenda.note')" for="ag-note" class="is-wide">
                    <textarea class="hc-textarea" id="ag-note" wire:model="form.note" rows="2" maxlength="5000"></textarea>
                </x-hc.field>
                <div class="hc-agenda-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('agenda.save') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="cancel">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </form>
        </x-hc.card>
    @endif
</div>
