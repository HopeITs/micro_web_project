{{--
    X17.2 the table of a list, inside <x-list.frame>: a menu under every column name (<x-list.column-menu>), 44px rows with at most two lines,
    a state as icon and word, the currency under the column name when the rows shown share one, a tick box per row. On a phone the same rows
    are cards: `card` says which columns make them: ['title' => key, 'sub' => [keys], 'state' => key|null, 'all' => show the other columns too].
    rows: a paginator of dataset rows (each has `id`); table: HasDatasetColumns::dataTable(); filters: columnFilters() (kind multi | text |
    date | range); currency: the alias of the row's currency, selected on every row; narrowed: whether any condition is on (the words of an empty list); toggle: the method that ticks a value of a multi filter.
    Optional: link (fn (row) => address) with link-title puts a link on the project number, or on the first filled column when it is hidden,
    for a source whose cells have none; empty: the words of an empty table that is one day of the list; without: what an empty list offers (<x-list.without>); late (fn (row) => bool) draws a red edge on a late row; card.units (the alias of the row's currency) writes it beside an amount on a phone card.
--}}
@props(['rows', 'table', 'filters' => [], 'selectable' => true, 'currency' => null, 'card', 'toggle' => 'toggleFilterValue', 'narrowed' => true, 'link' => null, 'linkTitle' => null, 'late' => null, 'empty' => null, 'without' => []])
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
        <tr class="hc-l-empty"><td class="full" colspan="{{ $span }}"><x-hc.empty :title="$empty ?? ($narrowed ? __('lists.none') : __('lists.nothing_yet'))">{{ $narrowed && $empty === null ? __('lists.none_hint') : '' }}</x-hc.empty>@if($empty === null) <x-list.without :without="$without"/> @endif</td></tr>
    @endif
    @foreach($rows as $row)
        @php
            $cells = array_map(fn ($c) => $c['field']->cell($row), $byKey);
            if ($link !== null) {
                $linked = isset($cells['number']) ? 'number' : collect($cells)->search(fn ($c) => $c['text'] !== '' && ! $c['badge']);
                $linked === false || $cells[$linked]['href'] = $link($row);
            }
            $name = $cells[$card['title']]['text'] ?? '';
            $href = $link !== null ? $link($row) : collect($cells)->pluck('href')->filter()->first();
            // Every word is isolated (U+2068 … U+2069): numbers, codes and dates beside each other keep their order in Arabic.
            $said = fn (string $key) => ! isset($card['units']) || $cells[$key]['text'] === '' ? $cells[$key]['text']
                : "\u{2068}".$cells[$key]['text'].($byKey[$key]['field']->type === 'money' ? ' '.$unitOf((string) $row->{$card['units']}) : '')."\u{2069}";
            $id = (string) $row->id;
        @endphp
        <tr @class(['is-late' => $late !== null && $late($row)]) wire:key="row-{{ $id }}" data-row="{{ $id }}" @if($selectable) :class="isOn(@js($id)) && 'is-picked'" @endif>
            @if($selectable)
                <td class="hc-l-tick"><label><input type="checkbox" x-effect="$el.checked = isOn(@js($id))" x-on:change="flip(@js($id), $el)" aria-label="{{ __('lists.pick_row', ['name' => $name !== '' ? $name : $id]) }}" data-pick></label></td>
            @endif
            @foreach($byKey as $key => $col)
                @php
                    $cell = $cells[$key];
                    // A coded value is a condition of its column; not the one that opens the row, and never a number of a person.
                    $choice = $key === $card['title'] || $cell['href'] || $cell['text'] === '' || $col['field']->sensitive || $col['field']->contact || ! $col['field']->hasOptions() ? null : ($row->{$col['field']->alias()} ?? null);
                    $choice = $choice !== null && $col['field']->type === 'bool' ? ($choice ? '1' : '0') : $choice;
                @endphp
                <td data-label="{{ $col['label'] }}" @class(['num' => $col['field']->numeric(), 'is-long' => mb_strlen($cell['text']) > 14, 'is-title' => $key === $card['title'], 'is-state' => $key === $card['state'], 'is-rest' => $key !== $card['title'] && $key !== $card['state'] && ! in_array($key, $card['sub'], true), 'is-sub' => in_array($key, $card['sub'], true)])>
                    @if($cell['text'] === '')
                        <span class="hc-l-none"><span aria-hidden="true">—</span><span class="sr-only">{{ __('hc.not_set') }}</span></span>
                    @elseif($cell['badge'])
                        <x-list.value :filter="$filters[$key] ?? null" :value="$choice"><x-list.row-state :cell="$cell"/></x-list.value>
                    @elseif($cell['href'])
                        <a class="row-link" href="{{ $cell['href'] }}" @if($linkTitle) title="{{ $linkTitle }}" @endif><span @class([$cell['class'], 'ltr' => $cell['ltr']]) @if($cell['ltr']) dir="ltr" @endif>{{ $cell['text'] }}</span></a>
                    @else
                        <x-list.value :filter="$filters[$key] ?? null" :value="$choice"><span @class(['hc-l-text', $cell['class'], 'ltr' => $cell['ltr']]) @if($cell['ltr']) dir="ltr" @endif>{{ $cell['text'] }}</span></x-list.value>@if($col['field']->type === 'money' && count($units) > 1) <small class="hc-l-unit">{{ $unitOf((string) $row->{$currency}) }}</small>@endif
                    @endif
                    @if($key === $card['title'])<x-list.phone-card :words="array_map($said, $card['sub'])" :href="$href"/>@endif
                </td>
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
</div>
<x-list.value-menu/>
