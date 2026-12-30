{{-- X17.6: the desktop program's history in the list look (<x-list.plain>). Read only, no tabs. --}}
@php
    $columns = ['description' => ['label' => __('audit.col.description')], 'time' => ['label' => __('audit.col.time'), 'kind' => 'date'],
        'user' => ['label' => __('audit.col.user'), 'kind' => 'text'],
        'table' => ['label' => __('audit.col.table'), 'kind' => 'text', 'filter' => $this->columnPick('table')],
        'city' => ['label' => __('audit.col.city'), 'kind' => 'text']];
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="__('audit.desktop_title')" :noun="__('audit.desktop_title')" :count="trans_choice('audit.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sort" :dir="$dir" :hint="__('audit.q')" table="mon-table adm-log" class="adm-list"
    :empty-title="__('audit.none')" :empty-text="__('hc.no_results_hint')" empty-icon="clipboard">
    <x-slot:filters>
        <x-hc.plain-filters :filters="$this->plainFilterSections()"/>
        <x-hc.date-range-filter/>
        <label class="hc-field"><span class="hc-label">{{ __('audit.user') }}</span><input type="search" class="hc-input" maxlength="100" wire:model.live.debounce.400ms="user" autocomplete="off"></label>
    </x-slot:filters>

    <tbody>
    @foreach($rows as $row)
        <tr wire:key="log-{{ $row['legacy_id'] ?? $loop->index }}-{{ $loop->index }}" x-data="{ all: false }" data-row="{{ $row['id'] }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $row['id'] }}') }">
            @if($picks)<x-list.tick :id="$row['id']" :name="$row['text']"/>@endif
            <td class="is-title adm-what"><span class="hc-l-text" title="{{ $row['text'] }}"><bdi>{{ $row['text'] }}</bdi></span><x-list.phone-all :words="[$row['user'] ?? '', $row['time'] ?? '']" :name="$row['text']"/></td>
            <td class="is-rest" data-label="{{ __('audit.col.time') }}"><bdi class="ltr num adm-nowrap">{{ $row['time'] ?? '—' }}</bdi></td>
            <td class="is-rest" data-label="{{ __('audit.col.user') }}"><bdi>{{ $row['user'] ?? '—' }}</bdi></td>
            <td class="is-rest" data-label="{{ __('audit.col.table') }}"><bdi class="ltr">{{ $row['table'] ?? '—' }}</bdi></td>
            <td class="is-rest" data-label="{{ __('audit.col.city') }}">{{ $row['city'] }}</td>
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('audit.read_only') }}. {{ __('audit.desktop_intro') }}</p></x-slot:foot>
</x-list.plain>
