@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $headers = ['date' => __('field.meeting.date'), 'career' => __('field.meeting.career'), 'city' => __('staff.tasks.city'), 'place' => __('field.meeting.place'),
        'invited' => __('field.meeting.invited'), 'attendance' => __('field.meeting.attendance'), 'absent' => __('field.meeting.absent'), 'state' => __('field.meeting.state')];
    $numeric = ['invited', 'attendance', 'absent'];
@endphp
<div>
    @include('partials.filters-style')
    <x-hc.card :flush="true">
        <div class="hc-toolbar">
            <div class="hc-field grow">
                <label class="hc-label" for="meet-q">{{ __('hc.search') }}</label>
                <div style="position:relative">
                    <input id="meet-q" class="hc-input" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('tables.meetings_placeholder') }}" autocomplete="off" style="padding-inline-start:40px">
                    <x-hc.icon name="search" :size="18" style="position:absolute;inset-inline-start:12px;inset-block-start:12px;color:var(--muted)"/>
                </div>
            </div>
        </div>
        <x-hc.filter-bar :bar="$filterBar"/>
        <div class="hc-toolbar" style="align-items:center">
            @if($cityOptions->count() > 1)
                <span class="hc-label">{{ __('hc.cities') }}</span>
                <div class="hc-chips" role="group" aria-label="{{ __('hc.cities') }}">
                    @foreach($cityOptions as $c)
                        <button type="button" class="hc-chip" wire:click="toggleCity({{ $c->id }})" aria-pressed="{{ in_array((int) $c->id, array_map('intval', $cities), true) ? 'true' : 'false' }}">{{ $en ? $c->name_en : $c->name_ar }}</button>
                    @endforeach
                </div>
            @endif
            <span class="muted" style="margin-inline-start:auto" aria-live="polite">{{ __('hc.results', ['count' => number_format($rows->total())]) }}</span>
            @if($cities !== [] || $search !== '' || $filterBar['chips'] !== [])
                <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearFilters">{{ __('hc.clear') }}</x-hc.button>
            @endif
        </div>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->total() === 0)
                <x-hc.empty :title="__('field.meeting.empty')" icon="meeting"/>
            @else
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    @foreach($headers as $key => $title)
                        <th scope="col" @class(['num' => in_array($key, $numeric, true)]) aria-sort="{{ $sort === $key ? ($dir === 'desc' ? 'descending' : 'ascending') : 'none' }}" wire:key="th-{{ $key }}">
                            <button type="button" class="hc-sort @if($sort === $key) is-sorted @endif" wire:click="sortBy('{{ $key }}')">
                                <span>{{ $title }}</span>
                                <span class="hc-sort-ind" aria-hidden="true">{{ $sort === $key ? ($dir === 'desc' ? '▼' : '▲') : '↕' }}</span>
                                @if($sort === $key)<span class="sr-only">({{ __('hc.sort_'.$dir) }})</span>@endif
                            </button>
                        </th>
                    @endforeach
                </tr></thead>
                <tbody>@foreach($rows as $r)
                    <tr wire:key="meeting-{{ $r->id }}"><td class="num ltr"><a href="{{ route('meetings.show', ['locale' => $locale, 'meeting' => $r->id]) }}">{{ substr((string) $r->meeting_date, 0, 10) }}</a></td>
                        <td>{{ implode('، ', $r->careers) ?: '—' }}</td><td>{{ $r->city }}</td><td>{{ $r->place ?: '—' }}</td>
                        <td class="num">{{ $r->invited_count ?? '—' }}</td><td class="num">{{ $r->attendance_count ?? '—' }}</td><td class="num">{{ $r->absence_count ?? '—' }}</td>
                        <td><x-hc.badge>{{ $r->record_state === 'final' ? __('field.meeting.state_final') : __('field.meeting.state_draft') }}</x-hc.badge></td></tr>
                @endforeach</tbody>
            </table>
            @endif
        </div>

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
