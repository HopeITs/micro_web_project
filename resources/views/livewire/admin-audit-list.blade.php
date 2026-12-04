@php
    $en = app()->getLocale() === 'en';
    $tone = ['change' => 'info', 'view' => null, 'security' => 'warn', 'denied' => 'danger'];
    $sortable = \App\Services\Staff\AuditLogService::WEB_SORT_KEYS;
    $headers = ['time' => __('audit.col.time'), 'account' => __('audit.col.account'), 'action' => __('audit.col.action'), 'record' => __('audit.col.record'), 'city' => __('audit.col.city'), 'kind' => __('audit.col.kind')];
@endphp
<div>
    <x-hc.card :flush="true">
        <style>
            .audit-changes { margin-block-start: 4px; font-size: .875rem; }
            .audit-changes summary { cursor: pointer; color: var(--info); min-height: 32px; display: list-item; }
            .audit-changes dl { display: grid; grid-template-columns: minmax(6rem, max-content) 1fr; gap: 4px 12px; margin: 6px 0 0; }
            .audit-changes dt { color: var(--muted); }
            .audit-changes dd { margin: 0; overflow-wrap: anywhere; }
            .audit-changes del { opacity: .75; }
            .audit-changes ins { text-decoration: none; font-weight: 600; }
        </style>
        @include('admin._audit-tabs', ['current' => 'admin.audit'])
        {{-- X7 T10d: the shared one-row list bar: tabs by kind with counts, account search, cities, filters drawer, one Excel button. --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/><x-hc.date-range-filter/></x-slot:drawer>
        </x-hc.list-bar>
        <p class="muted" style="padding-inline:20px;margin:0 0 8px">{{ __('audit.scope_note') }}</p>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('audit.none')">{{ __('hc.no_results_hint') }}</x-hc.empty>
            @else
            <x-hc.sort-select :columns="\Illuminate\Support\Arr::only($headers, $sortable)" :sort="$sort ?: null" :dir="$dir"/>
            <table class="hc-table stack" data-smart="off">
                <thead><tr>@foreach($headers as $key => $title)@if(in_array($key, $sortable, true))<x-hc.sort-th :column="$key" :label="$title" :sort="$sort ?: null" :dir="$dir" wire:key="th-{{ $key }}"/>@else<th>{{ $title }}</th>@endif @endforeach</tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr wire:key="event-{{ $row['id'] }}">
                        <td data-label="{{ __('audit.col.time') }}" class="num"><bdi class="ltr">{{ $row['time'] }}</bdi></td>
                        <td data-label="{{ __('audit.col.account') }}">@if($row['actor'])<bdi class="ltr">{{ $row['actor'] }}</bdi>@else<span class="muted">—</span>@endif</td>
                        <td data-label="{{ __('audit.col.action') }}"><span title="{{ $row['event'] }}">{{ $row['label'] }}</span>@if($row['decision'] && $row['kind'] === 'security')<br><small class="muted ltr"><bdi>{{ $row['decision'] }}</bdi></small>@endif
                            @if($row['changes'] !== [])
                                <details class="audit-changes"><summary>{{ trans_choice('audit.changes_summary', count($row['changes'])) }}</summary>
                                    <dl>@foreach($row['changes'] as $c)<dt>{{ $c['label'] }}</dt><dd>@if($c['hidden'])<span class="muted">{{ __('audit.changed') }}</span>@else<del><bdi>{{ $c['before'] ?? '—' }}</bdi></del> <span aria-hidden="true">{{ $en ? '→' : '←' }}</span><ins><bdi>{{ $c['after'] ?? '—' }}</bdi></ins>@if($c['cut']) <small class="muted">({{ __('audit.cut') }})</small>@endif @endif</dd>@endforeach</dl>
                                </details>
                            @endif</td>
                        <td data-label="{{ __('audit.col.record') }}">@if($row['url'])<a class="row-link" href="{{ $row['url'] }}"><bdi>{{ $row['subject'] }}</bdi></a>@elseif($row['subject'])<bdi>{{ $row['subject'] }}</bdi>@else<span class="muted">—</span>@endif</td>
                        <td data-label="{{ __('audit.col.city') }}">{{ $row['city'] ?? '—' }}</td>
                        <td data-label="{{ __('audit.col.kind') }}"><x-hc.badge :tone="$tone[$row['kind']]">{{ __('audit.kinds.'.$row['kind']) }}@if($row['outcome'] === 'failed') · {{ __('audit.outcomes.failed') }}@endif</x-hc.badge></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>
        <x-hc.live-pager :rows="$rows"/>
    </x-hc.card>
</div>
