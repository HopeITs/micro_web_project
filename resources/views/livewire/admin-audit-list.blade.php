{{-- X17.6: the website's audit log in the list look (<x-list.plain>). Read only: tabs by kind, a change opens under its action. --}}
@php
    $en = app()->getLocale() === 'en';
    $sortable = \App\Services\Staff\AuditLogService::WEB_SORT_KEYS;
    $columns = ['action' => ['label' => __('audit.col.action'), 'kind' => 'text', 'filter' => $this->columnPick('area')], 'time' => ['label' => __('audit.col.time'), 'kind' => 'date'],
        'account' => ['label' => __('audit.col.account'), 'kind' => 'text'], 'record' => ['label' => __('audit.col.record')], 'city' => ['label' => __('audit.col.city'), 'kind' => 'text'],
        'kind' => ['label' => __('audit.col.kind'), 'filter' => $this->columnPick('kind')]];
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="__('audit.title')" :noun="__('audit.title')" :count="trans_choice('audit.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sort" :dir="$dir" :hint="__('audit.actor')" table="mon-table adm-log" class="adm-list"
    :empty-title="__('audit.none')" :empty-text="__('hc.no_results_hint')" empty-icon="clipboard">
    <x-slot:filters>
        <x-hc.plain-filters :filters="$this->plainFilterSections()"/><x-hc.date-range-filter/>
    </x-slot:filters>

    <tbody>
    @foreach($rows as $row)
        @php
            $state = ['text' => __('audit.kinds.'.$row['kind']).($row['outcome'] === 'failed' ? ' · '.__('audit.outcomes.failed') : ''),
                'tone' => $row['kind'] === 'denied' || $row['outcome'] === 'failed' ? 'danger' : null,
                'icon' => ['change' => 'edit', 'view' => 'eye', 'security' => 'shield', 'denied' => 'x'][$row['kind']]];
        @endphp
        <tr wire:key="event-{{ $row['id'] }}" x-data="{ all: false }" data-row="{{ $row['id'] }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $row['id'] }}') }">
            @if($picks)<x-list.tick :id="$row['id']" :name="$row['label']"/>@endif
            <td class="is-title adm-what"><span class="adm-act" title="{{ $row['event'] }}">{{ $row['label'] }}</span>
                @if($row['decision'] && $row['kind'] === 'security')<bdi class="adm-code" dir="ltr">{{ $row['decision'] }}</bdi>@endif
                <x-list.phone-all :words="[$row['actor'] ?? '', $row['time']]" :name="$row['label']"/>
                @if($row['changes'] !== [])
                    <details class="adm-changes"><summary>{{ trans_choice('audit.changes_summary', count($row['changes'])) }}</summary>
                        <dl>@foreach($row['changes'] as $c)<dt>{{ $c['label'] }}</dt><dd>@if($c['hidden'])<span class="muted">{{ __('audit.changed') }}</span>@else<del><bdi>{{ $c['before'] ?? '—' }}</bdi></del> <span aria-hidden="true">{{ $en ? '→' : '←' }}</span> <ins><bdi>{{ $c['after'] ?? '—' }}</bdi></ins>@if($c['cut']) <small class="muted">({{ __('audit.cut') }})</small>@endif @endif</dd>@endforeach</dl>
                    </details>
                @endif</td>
            <td class="is-rest" data-label="{{ __('audit.col.time') }}"><bdi class="ltr num adm-nowrap">{{ $row['time'] }}</bdi></td>
            <td class="is-rest" data-label="{{ __('audit.col.account') }}">@if($row['actor'])<bdi class="ltr">{{ $row['actor'] }}</bdi>@else<span class="hc-l-none">—</span>@endif</td>
            <td class="is-rest" data-label="{{ __('audit.col.record') }}">@if($row['url'])<a class="row-link" href="{{ $row['url'] }}"><bdi>{{ $row['subject'] }}</bdi></a>@elseif($row['subject'])<bdi>{{ $row['subject'] }}</bdi>@else<span class="hc-l-none">—</span>@endif</td>
            <td class="is-rest" data-label="{{ __('audit.col.city') }}">{{ $row['city'] ?? '—' }}</td>
            <td class="is-state"><x-list.row-state :cell="$state"/></td>
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('audit.read_only') }}. {{ __('audit.scope_note') }}</p></x-slot:foot>
</x-list.plain>
