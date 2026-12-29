@php
    $en = app()->getLocale() === 'en';
    $name = fn ($ar, $enName) => $en && $enName ? $enName : $ar;
    $locale = app()->getLocale();
@endphp
<div data-file-order="{{ $fileOrder }}">
    @if($notice !== '')<x-hc.alert type="success" style="margin-block-end:12px">{{ $notice }}</x-hc.alert>@endif
    <x-hc.list-bar :bar="$listBar" search-model="q"/>
    <x-hc.card :flush="true">
        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('visits.schedule.none')" icon="calendar">{{ __('visits.schedule.none_hint') }}</x-hc.empty>
            @else
            @php($money = \App\Support\MoneyAccess::any())
            @php($sortable = array_values(array_diff(\App\Services\Field\VisitScheduleService::SORT_KEYS, $money ? [] : ['next_due'])))
            <x-hc.sort-select :columns="collect($sortable)->mapWithKeys(fn ($col) => [$col => __('visits.schedule.columns.'.$col)])->all()" :sort="$sortKey" :dir="$sortDir"/>
            <table class="hc-table stack" data-smart="off">
                <thead><tr>
                    @foreach(['number', 'project', 'beneficiary', 'state', 'donor', 'type', 'visit', 'date', 'home_area', 'project_area', 'mobile', ...($money ? ['next_due'] : []), 'status', 'note'] as $col)@if(in_array($col, $sortable, true))<x-hc.sort-th :column="$col" :label="__('visits.schedule.columns.'.$col)" :sort="$sortKey" :dir="$sortDir"/>@else<th>{{ __('visits.schedule.columns.'.$col) }}</th>@endif @endforeach
                    <th></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                    @php($manage = in_array((int) $r->city_id, $manageCities, true))
                    <tr wire:key="notice-{{ $r->id }}">
                        <td data-label="{{ __('visits.schedule.columns.number') }}"><span class="ltr num">{{ $r->display_number }}</span></td>
                        <td data-label="{{ __('visits.schedule.columns.project') }}">{{ $r->project_name ?: '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.beneficiary') }}">{{ $r->title ?: '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.state') }}">{{ $r->state_ar ? $name($r->state_ar, $r->state_en) : '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.donor') }}">{{ $r->donor_ar ? $name($r->donor_ar, $r->donor_en) : '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.type') }}">{{ $r->type_ar ? $name($r->type_ar, $r->type_en) : '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.visit') }}"><span class="ltr">{{ $r->body }}</span> @if($r->seen)<x-hc.badge tone="neutral">{{ __('visits.schedule.hidden_badge') }}</x-hc.badge>@endif</td>
                        <td data-label="{{ __('visits.schedule.columns.date') }}" class="num">{{ $r->notice_date }}@if($r->original_date)<br><small class="muted">{{ __('visits.schedule.original', ['date' => $r->original_date]) }}</small>@endif</td>
                        <td data-label="{{ __('visits.schedule.columns.home_area') }}">{{ $r->home_area ?: '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.project_area') }}">{{ $r->project_area ?: '—' }}</td>
                        <td data-label="{{ __('visits.schedule.columns.mobile') }}" class="ltr">{{ $r->mobile ?: '—' }}</td>
                        @if($money)<td data-label="{{ __('visits.schedule.columns.next_due') }}" class="num">{{ $r->next_due ?: '—' }}</td>@endif
                        <td data-label="{{ __('visits.schedule.columns.status') }}">@if($r->status === 'done')<x-hc.badge tone="ok">{{ __('visits.schedule.done') }}</x-hc.badge>@elseif($r->status === 'na') — @else<x-hc.badge tone="warn">{{ __('visits.schedule.not_yet') }}</x-hc.badge>@endif</td>
                        <td data-label="{{ __('visits.schedule.columns.note') }}">{{ $r->note ?: '—' }}@if($r->change_reason)<br><small class="muted">{{ $r->change_reason }}</small>@endif</td>
                        <td class="full">
                            <div style="display:flex;gap:6px;flex-wrap:wrap">
                                @if($r->project_id)<a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ route('visits.hub', ['locale' => $locale, 'project' => $r->project_id]) }}"><x-hc.icon name="map" :size="16"/>{{ __('visits.schedule.open_project') }}</a>@endif
                                @if($manage)
                                    @if($r->seen)
                                        <x-hc.button size="sm" variant="ghost" wire:click="setHidden({{ $r->id }}, false)" wire:confirm="{{ __('visits.schedule.restore_confirm') }}">{{ __('visits.schedule.restore') }}</x-hc.button>
                                    @else
                                        <x-hc.button size="sm" variant="ghost" wire:click="setHidden({{ $r->id }}, true)" wire:confirm="{{ __('visits.schedule.hide_confirm') }}">{{ __('visits.schedule.hide') }}</x-hc.button>
                                        @if($r->kind === 'visit')<x-hc.button size="sm" variant="ghost" wire:click="edit({{ $r->id }}, 'reschedule')">{{ __('visits.schedule.reschedule') }}</x-hc.button>@endif
                                    @endif
                                    <x-hc.button size="sm" variant="ghost" wire:click="edit({{ $r->id }}, 'note', @js((string) $r->note))">{{ __('visits.schedule.note') }}</x-hc.button>
                                @endif
                            </div>
                            @if($editing === (int) $r->id && $mode === 'note')
                                <form wire:submit="saveNote" class="hc-grid" style="gap:8px;margin-block-start:8px">
                                    <textarea class="hc-textarea" rows="2" wire:model="noteText" aria-label="{{ __('visits.schedule.note') }}"></textarea>
                                    @error('note')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                                    <div style="display:flex;gap:6px"><x-hc.button size="sm" type="submit" icon="check">{{ __('visits.schedule.save_note') }}</x-hc.button><x-hc.button size="sm" variant="ghost" wire:click="cancel">{{ __('visits.schedule.cancel') }}</x-hc.button></div>
                                </form>
                            @elseif($editing === (int) $r->id && $mode === 'reschedule')
                                <form wire:submit="saveReschedule" class="hc-grid" style="gap:8px;margin-block-start:8px">
                                    <x-hc.field :label="__('visits.schedule.new_date')" for="vs-date-{{ $r->id }}" :error="$errors->first('date')" required>
                                        <input class="hc-input num ltr" type="date" id="vs-date-{{ $r->id }}" wire:model="newDate">
                                    </x-hc.field>
                                    <x-hc.field :label="__('visits.schedule.reason')" for="vs-reason-{{ $r->id }}" :error="$errors->first('reason')" required>
                                        <input class="hc-input" id="vs-reason-{{ $r->id }}" wire:model="reason" maxlength="500">
                                    </x-hc.field>
                                    <label class="hc-check"><input type="checkbox" wire:model="shiftLater"> {{ __('visits.schedule.shift_later') }}</label>
                                    <div style="display:flex;gap:6px"><x-hc.button size="sm" type="submit" icon="check">{{ __('visits.schedule.reschedule') }}</x-hc.button><x-hc.button size="sm" variant="ghost" wire:click="cancel">{{ __('visits.schedule.cancel') }}</x-hc.button></div>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>

        @if($rows->lastPage() > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}</span>
            <div style="display:flex;gap:8px">
                @if(! $rows->onFirstPage())<x-hc.button variant="secondary" size="sm" wire:click="previousPage">{{ __('hc.previous') }}</x-hc.button>@endif
                @if($rows->hasMorePages())<x-hc.button variant="secondary" size="sm" wire:click="nextPage">{{ __('hc.next') }}</x-hc.button>@endif
            </div>
        </div>
        @endif
    </x-hc.card>
</div>
