{{--
    X17.3.3: the profession meetings in the new list look (<x-list.plain>). One row per meeting, which opens the meeting; on a phone the press on a
    card opens it, with its numbers on the card. The career filter hides the profession names that are only dashes.
--}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    if (isset($menus['career'])) {
        $menus['career']['options'] = array_filter($menus['career']['options'], fn (string $label) => preg_match('/^\s*\p{Pd}[\p{Pd}\s]*$/u', $label) !== 1);
    }
    $columns = ['career' => ['label' => __('field.meeting.career'), 'kind' => 'text'], 'date' => ['label' => __('field.meeting.date'), 'kind' => 'date'], 'city' => ['label' => __('staff.tasks.city'), 'kind' => 'text'],
        'place' => ['label' => __('field.meeting.place'), 'kind' => 'text'], 'invited' => ['label' => __('field.meeting.invited'), 'kind' => 'number'], 'attendance' => ['label' => __('field.meeting.attendance'), 'kind' => 'number'],
        'absent' => ['label' => __('field.meeting.absent'), 'kind' => 'number'], 'state' => ['label' => __('field.meeting.state'), 'kind' => 'text']];
    foreach ($columns as $key => $c) {
        $columns[$key]['filter'] = $menus[$key] ?? null;
    }
    $bar = ['chips' => array_map(fn ($c) => [...$c, 'edit' => "\$wire.openFilter('{$c['key']}')"], $listBar['chips'])] + $listBar;
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$bar" :all="__('field.meeting.all_title')" :noun="__('field.meeting.title')" :tab-in-title="false" :count="trans_choice('field.meeting.count_meetings', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sort ?? ''" :dir="$dir" toggle="toggleColumnValue" :hint="__('tables.meetings_placeholder')" table="mon-table" class="mon-meetings"
    :empty-title="__('field.meeting.empty')" empty-icon="meeting">
    <x-slot:actions>
        @if($creatable->count() === 1)
            <x-hc.button size="sm" icon="plus" :href="route('meetings.create', ['locale' => $locale, 'city' => $creatable->first()->id])"><span>{{ __('field.meeting.new') }}</span></x-hc.button>
        @elseif($creatable->count() > 1)
            {{-- One add button; with several writable cities a small menu asks which city the meeting belongs to. --}}
            <div class="hc-l-more mon-new" x-data="{ open: @js($openNew) }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false; $refs.new.focus()">
                <button type="button" class="hc-btn hc-btn-primary hc-btn-sm" x-ref="new" x-on:click="open = ! open" :aria-expanded="open ? 'true' : 'false'" aria-haspopup="menu" aria-controls="meeting-new-cities" data-open="new-meeting"><x-hc.icon name="plus" :size="18"/><span>{{ __('field.meeting.new') }}</span></button>
                <div id="meeting-new-cities" class="hc-l-menu is-more" x-show="open" x-cloak role="menu" aria-label="{{ __('hc.cities') }}">
                    @foreach($creatable as $c)
                        <a role="menuitem" href="{{ route('meetings.create', ['locale' => $locale, 'city' => $c->id]) }}">{{ $en ? $c->name_en : $c->name_ar }}</a>
                    @endforeach
                </div>
            </div>
        @endif
    </x-slot:actions>
    <x-slot:own><button type="button" class="hc-l-btn" x-on:click="savedOpen = true" aria-haspopup="dialog" data-open="saved"><x-hc.icon name="pin" :size="18"/>{{ __('lists.saved') }}</button></x-slot:own>
    <x-slot:menu><button type="button" role="menuitem" x-on:click="savedOpen = true" aria-haspopup="dialog"><x-hc.icon name="pin" :size="18"/>{{ __('lists.saved') }}</button></x-slot:menu>
    <x-slot:filters><x-hc.filter-bar :bar="[...$listBar['filter_bar'], 'ask' => null, 'views' => null]"/></x-slot:filters>

    <tbody>
    @foreach($rows as $r)
        @php
            $url = route('meetings.show', ['locale' => $locale, 'meeting' => $r->id]);
            $careers = implode($en ? ', ' : '، ', $r->careers) ?: __('field.meeting.open_meeting');
            $day = $r->meeting_date ? substr((string) $r->meeting_date, 0, 10) : '';
            $final = $r->record_state === 'final';
            $people = $r->attendance_count === null ? '' : $columns['attendance']['label'].' '.$r->attendance_count.($r->invited_count === null ? '' : ' / '.$r->invited_count);
        @endphp
        <tr wire:key="meeting-{{ $r->id }}" data-row="{{ $r->id }}" :class="{ 'is-picked': isOn('{{ $r->id }}') }">
            @if($picks)<x-list.tick :id="$r->id" :name="$careers"/>@endif
            <td class="is-title mon-careers"><a class="row-link" href="{{ $url }}" title="{{ $careers }}" data-meeting-link><span>{{ $careers }}</span></a><x-list.phone-card :words="[$day, $r->city, $people]" :href="$url"/></td>
            <td class="mon-nowrap" data-label="{{ $columns['date']['label'] }}"><span class="num ltr">{{ $day ?: '—' }}</span></td>
            <td class="mon-nowrap" data-label="{{ $columns['city']['label'] }}">{{ $r->city }}</td>
            <td class="mon-words" data-label="{{ $columns['place']['label'] }}"><span class="hc-l-text" title="{{ $r->place }}">{{ $r->place ?: '—' }}</span></td>
            <td class="num" data-label="{{ $columns['invited']['label'] }}">{{ $r->invited_count ?? '—' }}</td>
            <td class="num" data-label="{{ $columns['attendance']['label'] }}">{{ $r->attendance_count ?? '—' }}</td>
            <td class="num" data-label="{{ $columns['absent']['label'] }}">{{ $r->absence_count ?? '—' }}</td>
            <td class="is-state"><x-list.row-state :cell="['text' => __('field.meeting.state_'.($final ? 'final' : 'draft')), 'tone' => $final ? 'ok' : null, 'icon' => $final ? 'check' : 'pencil']"/></td>
        </tr>
    @endforeach
    </tbody>

    <x-slot:windows><x-list.saved-views :bar="$listBar['filter_bar']"/></x-slot:windows>
</x-list.plain>
