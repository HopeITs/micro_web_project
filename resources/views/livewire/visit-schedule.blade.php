{{--
    X17.3.3: the visit schedule in the new list look (<x-list.plain>). Whoever manages the visits of the row's city gets one button at its end; it
    opens a panel with the new date, the note and hide / restore. On a phone the press on a card opens the rest of its columns.
--}}
@php
    $en = app()->getLocale() === 'en';
    $name = fn ($ar, $enName) => $en && $enName ? $enName : $ar;
    $locale = app()->getLocale();
    // Money: the next instalment is on this screen only for who may see money (owner, decision 7).
    $money = \App\Support\MoneyAccess::any();
    $today = now()->toDateString();
    $word = fn (string $key) => __('visits.schedule.columns.'.$key);
    $kinds = ['beneficiary' => 'text', 'number' => 'text', 'project' => 'text', 'visit' => 'text', 'date' => 'date', 'status' => null, 'state' => 'text', 'donor' => 'text', 'type' => 'text',
        'home_area' => 'text', 'project_area' => 'text', 'mobile' => null, ...($money ? ['next_due' => 'date'] : []), 'note' => 'text'];
    $columns = [];
    foreach ($kinds as $key => $kind) {
        $columns[$key] = ['label' => $word($key), 'kind' => $kind, 'filter' => $menus[$key] ?? null];
    }
    $analyzeUrl = \App\Support\SmartSearch::analyzeUrl(auth()->user(), 'search_visit_dates');
    $row = $editing === null ? null : $rows->getCollection()->firstWhere('id', $editing);
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :data-file-order="$fileOrder" :bar="$listBar" :all="__('visits.schedule.all_title')" :noun="__('visits.schedule.noun')" :count="trans_choice('visits.schedule.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sortKey" :dir="$sortDir" toggle="toggleFilterValue" search-model="q" :hint="__('visits.schedule.q_hint')" table="mon-table" class="mon-schedule"
    :empty-title="__('visits.schedule.none')" :empty-text="__('visits.schedule.none_hint')" empty-icon="calendar">
    <x-slot:own>@include('smart-search.analyze-button', ['ds' => 'search_visit_dates'])</x-slot:own>
    <x-slot:menu>@if($analyzeUrl !== null)<a role="menuitem" href="{{ $analyzeUrl }}"><x-hc.icon name="chart" :size="18"/>{{ __('smart.analyze') }}</a>@endif</x-slot:menu>
    <x-slot:notes>@if($notice !== '')<x-hc.alert type="success" role="status">{{ $notice }}</x-hc.alert>@endif</x-slot:notes>
    <x-slot:filters><x-list.panel-filters :filters="$this->panelFilters()"/></x-slot:filters>
    @if($manageCities !== [])<x-slot:last><th scope="col" class="mon-end"><span class="sr-only">{{ __('queues.actions') }}</span></th></x-slot:last> @endif

    <tbody>
    @foreach($rows as $r)
        @php
            $manage = in_array((int) $r->city_id, $manageCities, true);
            $visit = $r->kind === 'visit';
            $late = $visit && $r->status === null && ! $r->seen && $r->notice_date < $today;
            $status = match (true) {
                $r->status === 'na' => null,
                $r->status === 'done' => ['text' => __('visits.schedule.done'), 'tone' => 'ok', 'icon' => 'check'],
                $late => ['text' => __('visits.schedule.dues.missed'), 'tone' => 'danger', 'icon' => 'clock'],
                default => ['text' => __('visits.schedule.not_yet'), 'tone' => null, 'icon' => 'calendar'],
            };
            $title = $r->title ?: ($r->project_name ?: '—');
            $note = implode(' · ', array_filter([$r->note, $r->change_reason]));
            $act = $visit && ! $r->seen && $r->status !== 'done' ? 'reschedule' : 'note';
        @endphp
        <tr wire:key="notice-{{ $r->id }}" @class(['is-late' => $late]) x-data="{ all: false }" data-row="{{ $r->id }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $r->id }}') }">
            @if($picks)<x-list.tick :id="$r->id" :name="$title"/>@endif
            <td class="is-title">
                @if($r->project_id)<a class="row-link" href="{{ route('visits.hub', ['locale' => $locale, 'project' => $r->project_id]) }}" title="{{ __('visits.schedule.open_project') }}: {{ $title }}"><span>{{ $title }}</span></a>@else<span class="hc-l-text">{{ $title }}</span>@endif
                <x-list.phone-all :words="[$r->display_number, $r->body, $r->notice_date]" :name="$title"/>
            </td>
            <td class="is-rest" data-label="{{ $word('number') }}"><span class="ltr num">{{ $r->display_number }}</span></td>
            <td class="is-rest mon-words" data-label="{{ $word('project') }}"><span class="hc-l-text">{{ $r->project_name ?: '—' }}</span></td>
            <td class="is-rest" data-label="{{ $word('visit') }}"><span class="ltr mon-line">{{ $r->body }}</span>@if($r->seen)<span class="hc-l-state" data-hidden><x-hc.icon name="eye-off" :size="16"/><span>{{ __('visits.schedule.hidden_badge') }}</span></span>@endif</td>
            <td class="is-rest" data-label="{{ $word('date') }}"><span><span class="num mon-line">{{ $r->notice_date }}</span>@if($r->original_date)<small class="mon-sub">{{ __('visits.schedule.original', ['date' => $r->original_date]) }}</small>@endif</span></td>
            <td class="is-state">@if($status)<x-list.row-state :cell="$status"/>@else<span class="hc-l-none">—</span>@endif</td>
            <td class="is-rest mon-nowrap" data-label="{{ $word('state') }}">{{ $r->state_ar ? $name($r->state_ar, $r->state_en) : '—' }}</td>
            <td class="is-rest" data-label="{{ $word('donor') }}">{{ $r->donor_ar ? $name($r->donor_ar, $r->donor_en) : '—' }}</td>
            <td class="is-rest" data-label="{{ $word('type') }}">{{ $r->type_ar ? $name($r->type_ar, $r->type_en) : '—' }}</td>
            <td class="is-rest" data-label="{{ $word('home_area') }}">{{ $r->home_area ?: '—' }}</td>
            <td class="is-rest" data-label="{{ $word('project_area') }}">{{ $r->project_area ?: '—' }}</td>
            <td class="is-rest" data-label="{{ $word('mobile') }}"><span class="ltr num">{{ $r->mobile ?: '—' }}</span></td>
            @if($money)<td class="is-rest" data-label="{{ $word('next_due') }}"><span class="num mon-line">{{ $r->next_due ?: '—' }}</span></td>@endif
            <td class="is-rest mon-long" data-label="{{ $word('note') }}"><span class="hc-l-text" title="{{ $note }}">{{ $note ?: '—' }}</span></td>
            @if($manageCities !== [])
                <td class="mon-end">@if($manage)<button type="button" class="hc-l-btn" wire:click="edit({{ $r->id }}, '{{ $act }}', @js((string) $r->note))" title="{{ __('visits.schedule.change') }}: {{ $title }}" data-row-action="{{ $act }}">{{ __('visits.schedule.'.$act) }}</button>@endif</td>
            @endif
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('visits.schedule.intro') }}</p></x-slot:foot>
    <x-slot:windows>
        @if($row !== null && in_array((int) $row->city_id, $manageCities, true))
            <x-hc.drawer id="visit-notice" :title="$row->title ?: $row->display_number" close="cancel">
                <div class="mon-window">
                    <p class="hc-l-note"><span class="ltr num">{{ $row->display_number }}</span> · <span class="ltr">{{ $row->body }}</span> · <span class="num">{{ $row->notice_date }}</span>@if($row->original_date) · {{ __('visits.schedule.original', ['date' => $row->original_date]) }}@endif</p>
                    @if($errors->has('visit') || $errors->has('id'))<x-hc.alert type="danger">{{ $errors->first('visit') ?: $errors->first('id') }}</x-hc.alert>@endif
                    @php
                        $moves = $row->kind === 'visit' && ! $row->seen;
                        $parts = $moves ? ($mode === 'note' ? ['note', 'reschedule'] : ['reschedule', 'note']) : ['note'];
                    @endphp
                    @foreach($parts as $part)
                        @if($part === 'reschedule')
                            <form wire:submit="saveReschedule" class="mon-form" data-reschedule-form>
                                <h3>{{ __('visits.schedule.reschedule') }}</h3>
                                <x-hc.field :label="__('visits.schedule.new_date')" for="vs-date-{{ $row->id }}" :error="$errors->first('date')" required>
                                    <input class="hc-input num ltr" type="date" id="vs-date-{{ $row->id }}" wire:model="newDate">
                                </x-hc.field>
                                <x-hc.field :label="__('visits.schedule.reason')" for="vs-reason-{{ $row->id }}" :error="$errors->first('reason')" required>
                                    <input class="hc-input" id="vs-reason-{{ $row->id }}" wire:model="reason" maxlength="500">
                                </x-hc.field>
                                <label class="hc-check"><input type="checkbox" wire:model="shiftLater"> {{ __('visits.schedule.shift_later') }}</label>
                                <div><x-hc.button size="sm" type="submit" icon="check">{{ __('visits.schedule.reschedule') }}</x-hc.button></div>
                            </form>
                        @else
                            <form wire:submit="saveNote" class="mon-form" data-note-form>
                                <h3><label for="vs-note-{{ $row->id }}">{{ __('visits.schedule.note') }}</label></h3>
                                <textarea class="hc-textarea" id="vs-note-{{ $row->id }}" rows="3" wire:model="noteText"></textarea>
                                @error('note')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                                <div><x-hc.button size="sm" :variant="$moves ? 'secondary' : 'primary'" type="submit" icon="check">{{ __('visits.schedule.save_note') }}</x-hc.button></div>
                            </form>
                        @endif
                    @endforeach
                    <div class="mon-form">
                        @if($row->seen)
                            <div><x-hc.button size="sm" variant="secondary" wire:click="setHidden({{ $row->id }}, false)" wire:confirm="{{ __('visits.schedule.restore_confirm') }}">{{ __('visits.schedule.restore') }}</x-hc.button></div>
                        @else
                            <div><x-hc.button size="sm" variant="secondary" wire:click="setHidden({{ $row->id }}, true)" wire:confirm="{{ __('visits.schedule.hide_confirm') }}">{{ __('visits.schedule.hide') }}</x-hc.button></div>
                        @endif
                    </div>
                </div>
            </x-hc.drawer>
        @endif
    </x-slot:windows>
</x-list.plain>
