{{--
    Dataset table (smart-search plan 2026-11, phase 2) for a Livewire list using HasDatasetColumns:
    <x-hc.data-table :rows="$paginator" :table="$this->dataTable()"/>. Columns come from Field[] (label, Field::cell()),
    sortable headers call sortBy(key, shift) and carry aria-sort; on phones `hc-table stack` turns rows into cards
    labelled by data-label.
--}}
{{-- X6.1: with :filters (the search page) a second header row filters each column; the table then stays when nothing matches. --}}
@props(['rows', 'table', 'filters' => null])
<table class="hc-table stack" data-smart="off">
    <thead><tr>
        @foreach($table['columns'] as $col)
            @php $dir = $col['dir']; @endphp
            <th scope="col" @class(['num' => $col['field']->numeric()]) aria-sort="{{ $dir === 'asc' ? 'ascending' : ($dir === 'desc' ? 'descending' : 'none') }}" wire:key="th-{{ $col['key'] }}">
                @if($col['sortable'])
                    <button type="button" class="hc-sort @if($dir) is-sorted @endif" wire:click="sortBy('{{ $col['key'] }}', $event.shiftKey)" title="{{ __('hc.sort_hint') }}">
                        <span>{{ $col['label'] }}</span>
                        <span class="hc-sort-ind" aria-hidden="true">{{ $dir === 'asc' ? '▲' : ($dir === 'desc' ? '▼' : '↕') }}</span>
                        @if($col['priority'])<sup class="hc-sort-pri">{{ $col['priority'] }}</sup>@endif
                        @if($dir)<span class="sr-only">({{ __('hc.sort_'.$dir) }})</span>@endif
                    </button>
                @else
                    {{ $col['label'] }}
                @endif
            </th>
        @endforeach
    </tr>
    @if($filters !== null)
        <tr class="hc-col-filters">
            @foreach($table['columns'] as $col)
                @php
                    $filter = $filters[$col['key']] ?? null;
                    $key = \Illuminate\Support\Js::from($col['key']);
                    $name = $filter === null ? '' : __('data.col_filter', ['field' => $filter['label']]);
                @endphp
                <td wire:key="cf-{{ $col['key'] }}-{{ md5((string) ($filter['value'] ?? '')) }}" @class(['is-set' => ($filter['value'] ?? '') !== ''])>
                    @if($filter === null)
                    @elseif($filter['kind'] === 'text')
                        <input type="search" class="hc-input" value="{{ $filter['value'] }}" placeholder="{{ __('data.col_search') }}" aria-label="{{ $name }}" autocomplete="off" data-col-filter="{{ $col['key'] }}"
                               x-on:change="$wire.setColumnFilter({{ $key }}, $el.value)" x-on:search="$wire.setColumnFilter({{ $key }}, $el.value)">
                    @elseif($filter['kind'] === 'range')
                        <button type="button" @class(['hc-col-range', 'is-set' => $filter['value'] !== '']) aria-label="{{ $name }}" data-col-filter="{{ $col['key'] }}"
                                x-on:click="filtersOpen = true; $wire.openFilter({{ $key }})"><bdi>{{ $filter['value'] !== '' ? $filter['value'] : __('data.col_range') }}</bdi></button>
                    @else
                        <select class="hc-select" aria-label="{{ $name }}" data-col-filter="{{ $col['key'] }}"
                                x-on:change="if ($el.value === '__range') { $el.value = {{ \Illuminate\Support\Js::from($filter['value']) }}; filtersOpen = true; $wire.openFilter({{ $key }}) } else { $wire.setColumnFilter({{ $key }}, $el.value) }">
                            <option value="">{{ __('data.col_all') }}</option>
                            @if($filter['value'] === '__multi')<option value="__multi" selected disabled>{{ __('data.col_multi') }}</option>@endif
                            @foreach($filter['options'] as $value => $label)
                                <option value="{{ $value }}" @selected((string) $filter['value'] === (string) $value)>{{ $label }}</option>
                            @endforeach
                            @if($filter['kind'] === 'date')<option value="__range" @selected($filter['value'] === '__range')>{{ __('data.col_range') }}</option>@endif
                        </select>
                    @endif
                </td>
            @endforeach
        </tr>
    @endif
    </thead>
    <tbody>
    @if($filters !== null && count($rows) === 0)
        <tr><td class="full" colspan="{{ count($table['columns']) }}"><x-hc.empty :title="__('hc.no_results')">{{ __('hc.no_results_hint') }}</x-hc.empty></td></tr>
    @endif
    @foreach($rows as $row)
        <tr wire:key="row-{{ $row->id }}">
            @foreach($table['columns'] as $col)
                @php $cell = $col['field']->cell($row); @endphp
                <td data-label="{{ $col['label'] }}" @class(['num' => $col['field']->numeric()])>
                    @if($cell['text'] === '')
                        {{ __('hc.not_set') }}
                    @else
                        @if($cell['href'])<a class="row-link" href="{{ $cell['href'] }}">@endif
                        @if($cell['badge'])
                            <x-hc.badge :tone="$cell['tone']" :icon="$cell['icon']">{{ $cell['text'] }}</x-hc.badge>@if(! empty($cell['state_en']))<x-hc.mini-path :state="$cell['state_en']"/>@endif
                        @else
                            <span @class([$cell['class'], 'ltr' => $cell['ltr']]) @if($cell['ltr']) dir="ltr" @endif>{{ $cell['text'] }}</span>
                        @endif
                        @if($cell['href'])</a>@endif
                    @endif
                </td>
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
