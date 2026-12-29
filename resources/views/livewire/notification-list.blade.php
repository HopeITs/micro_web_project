@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
@endphp
<div data-file-order="{{ $fileOrder }}">
    @if($notice)<x-hc.alert type="success" style="margin-block-end:16px">{{ $notice }}</x-hc.alert>@endif
    <x-hc.card :flush="true">
        {{-- X7 T10b: the shared list bar (tabs = kinds with counts, search, cities, multi-choice filters, one Excel export). --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>
        <div wire:loading.class="opacity-60">
            @if($rows->total() === 0)
                <x-hc.empty :title="__('staff.notifications.empty')" icon="bell"/>
            @else
            {{-- One slim line: "select all", and the action only once something is ticked. --}}
            @php($all = min($rows->total(), \App\Services\Staff\NotificationInboxService::SELECT_LIMIT))
            <div class="hc-toolbar" style="align-items:center;padding-block:4px;min-height:54px" x-data>
                <label style="display:inline-flex;gap:10px;align-items:center;min-height:44px;font-weight:700;font-size:.88rem;cursor:pointer">
                    <input type="checkbox" style="width:22px;height:22px" x-bind:checked="$wire.selected.length >= {{ $all }}" x-on:change="$event.target.checked ? $wire.selectAll() : ($wire.selected = [])">
                    {{ __('staff.notifications.select_all') }} <span class="muted num">({{ $all }})</span>
                </label>
                <span class="muted" x-cloak x-show="$wire.selected.length">{{ __('staff.notifications.selected') }} <span class="num" x-text="$wire.selected.length"></span></span>
                <x-hc.button type="button" variant="secondary" size="sm" icon="check" wire:click="markSeen" style="margin-inline-start:auto" x-cloak x-show="$wire.selected.length">{{ __('staff.notifications.mark_seen') }}</x-hc.button>
            </div>
            <div class="hc-table-wrap"><table class="hc-table" data-smart="off">
                <thead><tr><th>{{ __('staff.notifications.mark') }}</th>
                    <x-hc.sort-th column="project" :label="__('staff.notifications.project')" :sort="$sortKey" :dir="$sortDir"/>
                    <x-hc.sort-th column="kind" :label="__('staff.notifications.kind')" :sort="$sortKey" :dir="$sortDir"/>
                    <x-hc.sort-th column="title" :label="__('staff.notifications.about')" :sort="$sortKey" :dir="$sortDir"/>
                    <th>{{ __('staff.notifications.body') }}</th>
                    <x-hc.sort-th column="date" :label="__('staff.notifications.date')" :sort="$sortKey" :dir="$sortDir"/>
                    <x-hc.sort-th column="sender" :label="__('staff.notifications.sent_by')" :sort="$sortKey" :dir="$sortDir"/>
                    <th>{{ __('staff.notifications.open') }}</th></tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr wire:key="n-{{ $row->id }}">
                        <td><input type="checkbox" wire:model="selected" value="{{ $row->id }}" aria-label="{{ __('staff.notifications.mark') }}: {{ $row->title ?: $row->body }}" style="width:22px;height:22px"></td>
                        <td>@if($row->project_id)<a class="num ltr" href="{{ route('projects.show', ['locale' => $locale, 'project' => $row->project_id]) }}">{{ $row->project_code }}-{{ $row->project_number }}</a>@else —@endif<div class="muted">{{ $en ? $row->city_name_en : $row->city_name_ar }}</div></td>
                        <td>{{ __('staff.notifications.kinds.'.$row->kind) }}</td>
                        <td>{{ $row->title ?: '—' }}</td>
                        <td style="white-space:pre-line">{{ $row->amount ?? $row->body }}</td>
                        <td class="num ltr">{{ substr((string) $row->notice_date, 0, 10) }}</td>
                        <td>{{ $row->sender ?: '—' }}</td>
                        <td>@if($row->project_id && $row->links['finance'])<a href="{{ route('finance.show', ['locale' => $locale, 'project' => $row->project_id]) }}">{{ __('staff.notifications.finance') }}</a> @endif
                            @if($row->project_id && $row->links['visits'])<a href="{{ route('visits.hub', ['locale' => $locale, 'project' => $row->project_id]) }}">{{ __('staff.notifications.visits') }}</a>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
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
