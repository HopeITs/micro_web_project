{{--
    X17.2 the table of a list, inside <x-list.frame>: a menu under every column name (<x-list.column-menu>), 44px rows with at most two lines,
    a state as icon and word, the currency under the column name when the rows shown share one, a tick box per row. On a phone the same rows
    are cards: `card` says which columns make them: ['title' => key, 'sub' => [keys], 'state' => key|null, 'all' => show the other columns too].
    rows: a paginator of dataset rows (each has `id`); table: HasDatasetColumns::dataTable(); filters: columnFilters() (kind multi | text |
    date | range); currency: the alias of the row's currency, selected on every row; narrowed: whether any condition is on (the words of an empty list); toggle: the method that ticks a value of a multi filter.
--}}
@props(['rows', 'table', 'filters' => [], 'selectable' => true, 'currency' => null, 'card', 'toggle' => 'toggleFilterValue', 'narrowed' => true])
@php
    $units = $currency === null ? [] : collect($rows->items())->pluck($currency)->filter()->unique()->values()->all();
    $unitOf = fn (?string $code) => match ($code) { 'SYP', 'SP' => __('lists.syp'), null => '', default => $code };
    $byKey = array_column($table['columns'], null, 'key');
    $span = count($table['columns']) + ($selectable ? 1 : 0);
@endphp
<div class="hc-l-scroll" x-ref="scroll" wire:loading.class="is-busy" wire:target.except="pickedFigures">
<table class="hc-table hc-l-table" data-smart="off" @if($card['all']) data-all @endif>
    <thead><tr>
        @if($selectable)
            <th scope="col" class="hc-l-tick"><label><input type="checkbox" x-effect="$el.checked = shownState() === 2; $el.indeterminate = shownState() === 1" x-on:change="flipShown()" aria-label="{{ __('lists.pick_shown') }}" data-pick-shown></label></th>
        @endif
        @foreach($table['columns'] as $col)
            <th scope="col" @class(['num' => $col['field']->numeric()]) aria-sort="{{ $col['dir'] === 'asc' ? 'ascending' : ($col['dir'] === 'desc' ? 'descending' : 'none') }}" wire:key="lth-{{ $col['key'] }}">
                <x-list.column-menu :col="$col" :filter="$filters[$col['key']] ?? null" :toggle="$toggle" :unit="$col['field']->type === 'money' && count($units) === 1 ? $unitOf((string) $units[0]) : null"/>
            </th>
        @endforeach
    </tr></thead>
    <tbody>
    @if(count($rows) === 0)
        <tr class="hc-l-empty"><td class="full" colspan="{{ $span }}"><x-hc.empty :title="$narrowed ? __('lists.none') : __('lists.nothing_yet')">{{ $narrowed ? __('lists.none_hint') : '' }}</x-hc.empty></td></tr>
    @endif
    @foreach($rows as $row)
        @php
            $cells = array_map(fn ($c) => $c['field']->cell($row), $byKey);
            $name = $cells[$card['title']]['text'] ?? '';
            $href = collect($cells)->pluck('href')->filter()->first();
            $id = (string) $row->id;
        @endphp
        <tr wire:key="row-{{ $id }}" data-row="{{ $id }}" @if($selectable) :class="isOn(@js($id)) && 'is-picked'" @endif>
            @if($selectable)
                <td class="hc-l-tick"><label><input type="checkbox" x-effect="$el.checked = isOn(@js($id))" x-on:change="flip(@js($id), $el)" aria-label="{{ __('lists.pick_row', ['name' => $name !== '' ? $name : $id]) }}" data-pick></label></td>
            @endif
            @foreach($byKey as $key => $col)
                @php($cell = $cells[$key])
                <td data-label="{{ $col['label'] }}" @class(['num' => $col['field']->numeric(), 'is-long' => mb_strlen($cell['text']) > 14, 'is-title' => $key === $card['title'], 'is-state' => $key === $card['state'], 'is-rest' => $key !== $card['title'] && $key !== $card['state'] && ! in_array($key, $card['sub'], true), 'is-sub' => in_array($key, $card['sub'], true)])>
                    @if($cell['text'] === '')
                        <span class="hc-l-none"><span aria-hidden="true">—</span><span class="sr-only">{{ __('hc.not_set') }}</span></span>
                    @elseif($cell['badge'])
                        <x-list.row-state :cell="$cell"/>
                    @elseif($cell['href'])
                        <a class="row-link" href="{{ $cell['href'] }}"><span @class([$cell['class'], 'ltr' => $cell['ltr']]) @if($cell['ltr']) dir="ltr" @endif>{{ $cell['text'] }}</span></a>
                    @else
                        <span @class(['hc-l-text', $cell['class'], 'ltr' => $cell['ltr']]) @if($cell['ltr']) dir="ltr" @endif>{{ $cell['text'] }}</span>@if($col['field']->type === 'money' && count($units) > 1) <small class="hc-l-unit">{{ $unitOf((string) $row->{$currency}) }}</small>@endif
                    @endif
                    @if($key === $card['title'])<x-list.phone-card :words="array_map(fn ($s) => $cells[$s]['text'], $card['sub'])" :href="$href"/>@endif
                </td>
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
</div>
