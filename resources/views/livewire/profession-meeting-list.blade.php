@php
    $locale = app()->getLocale();
    $headers = ['date' => __('field.meeting.date'), 'career' => __('field.meeting.career'), 'city' => __('staff.tasks.city'), 'place' => __('field.meeting.place'),
        'invited' => __('field.meeting.invited'), 'attendance' => __('field.meeting.attendance'), 'absent' => __('field.meeting.absent'), 'state' => __('field.meeting.state')];
    $columnFilters = $this->columnFilters(['date' => 'meeting_date', 'career' => 'career', 'city' => 'city', 'place' => 'place',
        'invited' => 'invited', 'attendance' => 'attended', 'absent' => 'absent', 'state' => 'record_state']);
    $columnFilters['state']['kind'] = 'select';
    $careerFilter = $columnFilters['career'];
    $columnFilters['career']['options'] = array_filter($careerFilter['options'],
        fn (string $label) => preg_match('/^\s*\p{Pd}[\p{Pd}\s]*$/u', $label) !== 1);
@endphp
<div class="hc-meeting-list">
    <x-hc.card :flush="true" class="hc-data-card">
        {{-- X7 T8b: the shared one-row list bar (tabs by draft / final, search and ask, cities, filters). --}}
        <x-hc.list-bar :bar="$listBar" :export="true" :show-city-menu="false"
            :individual-filter="$careerFilter" :single-choice-filter="$columnFilters['state']"/>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->total() === 0 && ! $this->columnFiltered())
                <x-hc.empty :title="__('field.meeting.empty')" icon="meeting"/>
            @else
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    @foreach($headers as $key => $title)
                        <th scope="col" aria-sort="{{ $sort === $key ? ($dir === 'desc' ? 'descending' : 'ascending') : 'none' }}" wire:key="th-{{ $key }}">
                            <button type="button" class="hc-sort @if($sort === $key) is-sorted @endif" wire:click="sortBy('{{ $key }}')">
                                <span>{{ $title }}</span>
                                <span class="hc-sort-ind" aria-hidden="true">{{ $sort === $key ? ($dir === 'desc' ? '▼' : '▲') : '↕' }}</span>
                                @if($sort === $key)<span class="sr-only">({{ __('hc.sort_'.$dir) }})</span>@endif
                            </button>
                        </th>
                    @endforeach
                </tr>
                <x-hc.col-filters :columns="array_keys($headers)" :filters="$columnFilters"/>
                </thead>
                <tbody x-data>
                @if($rows->total() === 0)
                    <tr><td colspan="{{ count($headers) }}"><x-hc.empty :title="__('field.meeting.empty')" icon="meeting"/></td></tr>
                @endif
                @foreach($rows as $r)
                    <tr wire:key="meeting-{{ $r->id }}" class="hc-meeting-row"
                        x-on:click="
                            !$event.defaultPrevented && $event.button === 0 && !$event.ctrlKey && !$event.metaKey
                                && !$event.shiftKey && !$event.altKey && !$event.target.closest('a, button, input, select, textarea, label')
                                && window.getSelection()?.type !== 'Range' && $el.querySelector('[data-meeting-link]').click()
                        ">
                        <td class="num ltr">
                            <a data-meeting-link href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $r->id]) }}"
                                @if(! $r->meeting_date) aria-label="{{ __('field.meeting.open_meeting') }}" @endif>{{ $r->meeting_date ? substr((string) $r->meeting_date, 0, 10) : '—' }}</a>
                        </td>
                        <td>{{ implode('، ', $r->careers) ?: '—' }}</td><td>{{ $r->city }}</td><td>{{ $r->place ?: '—' }}</td>
                        <td>{{ $r->invited_count ?? '—' }}</td><td>{{ $r->attendance_count ?? '—' }}</td><td>{{ $r->absence_count ?? '—' }}</td>
                        <td><x-hc.badge>{{ $r->record_state === 'final' ? __('field.meeting.state_final') : __('field.meeting.state_draft') }}</x-hc.badge></td></tr>
                @endforeach</tbody>
            </table>
            @endif
        </div>

        {{-- Phones: one card per meeting instead of the eight-column table; the filters stay in the bar's Filters drawer. --}}
        <ul class="hc-meeting-cards" wire:loading.class="opacity-60">
            @forelse($rows as $r)
                <li wire:key="meeting-card-{{ $r->id }}">
                    <a class="hc-meeting-card" href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $r->id]) }}">
                        <span class="hc-meeting-card-top">
                            <strong>{{ implode('، ', $r->careers) ?: '—' }}</strong>
                            <x-hc.badge>{{ $r->record_state === 'final' ? __('field.meeting.state_final') : __('field.meeting.state_draft') }}</x-hc.badge>
                        </span>
                        <span class="hc-meeting-card-meta">
                            <span class="num ltr">{{ $r->meeting_date ? substr((string) $r->meeting_date, 0, 10) : '—' }}</span>
                            <span>{{ $r->city }}</span>
                            @if($r->place)<span>{{ $r->place }}</span>@endif
                        </span>
                        @if($r->invited_count !== null || $r->attendance_count !== null || $r->absence_count !== null)
                        <span class="hc-meeting-card-counts">
                            <span>{{ $headers['invited'] }} <b class="num">{{ $r->invited_count ?? '—' }}</b></span>
                            <span>{{ $headers['attendance'] }} <b class="num">{{ $r->attendance_count ?? '—' }}</b></span>
                            <span>{{ $headers['absent'] }} <b class="num">{{ $r->absence_count ?? '—' }}</b></span>
                        </span>
                        @endif
                    </a>
                </li>
            @empty
                <li><x-hc.empty :title="__('field.meeting.empty')" icon="meeting"/></li>
            @endforelse
        </ul>

        @if($rows->lastPage() > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}</span>
            <nav aria-label="pagination">
                <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
            </nav>
        </div>
        @endif
    </x-hc.card>
</div>
