{{--
    Dataset table (smart-search plan 2026-11, phase 2) for a Livewire list using HasDatasetColumns:
    <x-hc.data-table :rows="$paginator" :table="$this->dataTable()"/>. Columns come from Field[] (label, Field::cell()),
    sortable headers call sortBy(key, shift) and carry aria-sort; on phones `hc-table stack` turns rows into cards
    labelled by data-label.
--}}
{{-- X6.1: with :filters (the search page; X7 T11a: every list on HasListBar, $this->columnFilters()) a second header row filters each
     column (<x-hc.col-filters>); the table then stays when nothing matches. --}}
{{-- selectable: a tick box before the first cell of each row; the ticked rows' sum columns (keys in :sum, money per the row's :currency alias) are added up by the page. --}}
@props(['rows', 'table', 'filters' => null, 'selectable' => false, 'sum' => [], 'currency' => null])
<table class="hc-table stack" data-smart="off">
    <thead><tr>
        @foreach($table['columns'] as $col)
            @php $dir = $col['dir']; @endphp
            <th scope="col" @class(['num' => $col['field']->numeric()]) aria-sort="{{ $dir === 'asc' ? 'ascending' : ($dir === 'desc' ? 'descending' : 'none') }}" wire:key="th-{{ $col['key'] }}">
                @if($selectable && $loop->first)<input type="checkbox" class="hc-pick-all" aria-label="{{ __('data.pick_all') }}" x-on:change="$root.querySelectorAll('input.hc-pick').forEach(i => i.checked = $event.target.checked); recalc()">@endif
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
        <x-hc.col-filters :columns="array_column($table['columns'], 'key')" :filters="$filters"/>
    @endif
    </thead>
    <tbody>
    @if($filters !== null && count($rows) === 0)
        <tr><td class="full" colspan="{{ count($table['columns']) }}"><x-hc.empty :title="__('hc.no_results')">{{ __('hc.no_results_hint') }}</x-hc.empty></td></tr>
    @endif
    @foreach($rows as $row)
        @php
            $sel = [];
            if ($selectable) {
                foreach ($table['columns'] as $c) {
                    $v = in_array($c['key'], $sum, true) ? ($row->{$c['field']->alias()} ?? null) : null;
                    is_numeric($v) && $sel[] = [$c['label'], $v + 0, $c['field']->type === 'money' && $currency ? (string) ($row->{$currency} ?? '') : ''];
                }
            }
        @endphp
        <tr wire:key="row-{{ $row->id }}" @if($selectable) data-sel="{{ json_encode($sel) }}" @endif>
            @foreach($table['columns'] as $col)
                @php $cell = $col['field']->cell($row); @endphp
                <td data-label="{{ $col['label'] }}" @class(['num' => $col['field']->numeric()])>
                    @if($selectable && $loop->first)<input type="checkbox" class="hc-pick" aria-label="{{ __('data.pick_row') }}" x-on:change="recalc()">@endif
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
