{{--
    X17.3.4: the activities of the chosen day, or of the month as a list. Each is one row; its name opens what else is known of it, with
    "edit" and "delete". The one button at the end is "done" (App\Services\Agenda\ActivityProof asks for the record first), for those who may.
--}}
@php
    use App\Services\Agenda\Agenda;
    $icons = ['scheduled' => 'calendar', 'in_progress' => 'sync', 'done' => 'check', 'delayed' => 'pause', 'canceled' => 'x'];
@endphp
@forelse($dayRows as $r)
    @php
        $late = in_array($r['status'], ['scheduled', 'in_progress'], true) && $r['on_date'] < $today;
        $state = $late ? ['text' => __('agenda.missed'), 'tone' => 'danger'] : ['text' => __('agenda.status.'.$r['status']), 'tone' => $r['status'] === 'done' ? 'ok' : null, 'icon' => $icons[$r['status']] ?? null];
        $time = $r['starts_at'] ? $r['starts_at'].($r['ends_at'] ? '–'.$r['ends_at'] : '') : '';
        $date = $look === 'list' ? $shortDay($r['on_date']) : '';
        $team = implode($comma, array_column($r['team'], 'name'));
        $doable = $r['can_edit'] && in_array($r['stored_status'], Agenda::OPEN, true) && ! $r['by_step'];
        $open = "ag-more-{$r['id']}";
    @endphp
    <tbody class="ag-group" wire:key="a-{{ $r['id'] }}" data-activity="{{ $r['id'] }}" data-status="{{ $r['status'] }}" x-data="{ open: false }" :class="{ 'is-open': open }">
        <tr @class(['ag-row', 'is-late' => $late]) @if($pickActions !== []) data-row="{{ $r['id'] }}" :class="isOn('{{ $r['id'] }}') && 'is-picked'" @endif>
            @if($pickActions !== [])<x-list.tick :id="$r['id']" :name="$r['kind'].' '.$r['project']"/>@endif
            <td class="ag-c-when" data-label="{{ __('agenda.date') }}">@if($date !== '')<span class="ag-line">{{ $date }}</span>@endif<bdi class="num">{{ $time !== '' ? $time : ($date === '' ? '—' : '') }}</bdi></td>
            <td class="is-title">
                <button type="button" class="ag-name" x-on:click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-controls="{{ $open }}" data-more="{{ $r['id'] }}"><span class="hc-l-text">{{ $r['kind'] }}</span><x-hc.icon name="chevron" :size="16"/></button>
                <x-list.phone-card :words="[trim($date.' '.$time), (string) $r['project'], (string) $r['beneficiary']]"/>
            </td>
            <td data-label="{{ __('agenda.project') }}">
                @if($r['project'])<a class="row-link" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}#progress"><span><bdi>{{ $r['project'] }}</bdi>@if($r['beneficiary']) {{ $r['beneficiary'] }}@endif</span></a>
                @else<span class="hc-l-none">{{ __('plan.no_project') }}</span>@endif
            </td>
            <td data-label="{{ __('agenda.team') }}"><span class="hc-l-text" title="{{ $team }}">{{ $team }}</span></td>
            <td data-label="{{ __('agenda.where') }}"><span class="hc-l-text">{{ $r['place'] ?: '—' }}</span></td>
            <td class="is-state" data-label="{{ __('agenda.status_label') }}"><x-list.value :filter="$late ? null : $columns['status']['filter']" :value="$r['status']"><x-list.row-state :cell="$state"/></x-list.value></td>
            <td class="ag-c-next">@if($doable)<button type="button" class="hc-l-btn" wire:click="markDone({{ $r['id'] }})" wire:loading.attr="disabled" wire:target="markDone({{ $r['id'] }})" data-done="{{ $r['id'] }}" aria-label="{{ __('agenda.mark_done') }}: {{ $r['kind'] }} {{ $r['project'] }}">{{ __('agenda.mark_done') }}</button>@endif</td>
        </tr>
        <tr class="ag-more" id="{{ $open }}" x-show="open" x-cloak>
            <td colspan="{{ $pickActions === [] ? 7 : 8 }}">
                <div class="ag-facts">
                    <span>{{ __('agenda.places.'.$r['kind_place']) }}</span>
                    <span class="hc-l-phone">{{ __('agenda.team') }}: {{ $team }}</span>
                    @if($r['place'])<span class="ag-c-where">{{ __('agenda.where') }}: {{ $r['place'] }}</span>@endif
                    @if($r['project'])<a class="hc-l-phone" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r['project_id']]) }}#progress"><bdi>{{ $r['project'] }}</bdi></a>@endif
                    @if($r['auto'])<span class="hc-l-state" data-auto-badge><x-hc.icon name="info" :size="16"/><span>{{ __('agenda.proof.auto.badge') }}</span></span>@endif
                    @if($late)<span>{{ __('agenda.status_label') }}: {{ __('agenda.status.'.$r['status']) }}</span>@endif
                    @if($r['by_step'])<span>{{ __('agenda.by_step', ['step' => $r['step']]) }}</span>@endif
                    @if($r['result'])<span class="is-wide">{{ __('agenda.result') }}: {{ $r['result'] }}</span>@endif
                    @if($r['note'])<span class="is-wide">{{ __('agenda.note') }}: {{ $r['note'] }}</span>@endif
                    @if($r['can_edit'])
                        <span class="is-wide ag-acts">
                            <button type="button" class="hc-l-btn" wire:click="edit({{ $r['id'] }})" data-edit="{{ $r['id'] }}"><x-hc.icon name="edit" :size="18"/>{{ __('agenda.edit') }}</button>
                            <button type="button" class="hc-l-btn" wire:click="delete({{ $r['id'] }})" wire:confirm="{{ __('agenda.confirm_delete_named', ['kind' => $r['kind'], 'date' => $r['on_date']]).($r['auto'] ? __('agenda.confirm_delete_auto') : '') }}" data-delete="{{ $r['id'] }}"><x-hc.icon name="x" :size="18"/>{{ __('agenda.delete') }}</button>
                        </span>
                    @endif
                </div>
            </td>
        </tr>
    </tbody>
@empty
    <tbody><tr class="hc-l-empty"><td colspan="{{ $pickActions === [] ? 7 : 8 }}"><p class="hc-l-none ag-none">{{ __('agenda.none_day') }}</p></td></tr></tbody>
@endforelse
