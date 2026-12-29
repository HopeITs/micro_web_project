{{--
    X17.3.6 a value of a cell that is a condition of its column: <x-list.value :filter="..." :value="...">what the cell shows</x-list.value>.
    filter: the column's entry as in <x-list.column-menu> (field, options, value; hide: whether the list can say "not this value"), or null; value:
    one of its options, anything else is drawn as it is. Not for the value that opens the row, nor for free words, amounts and people.
    Pressed by resources/js/modules/list.js on wide screens only (<x-list.value-menu>); a phone card has no such button.
--}}
@props(['filter' => null, 'value' => null])
@php($label = $filter === null || (string) $value === '' ? null : ($filter['options'][(string) $value] ?? null))
@if($label === null){{ $slot }}@else<span class="hc-l-val" data-field="{{ $filter['field'] }}" data-value="{{ $value }}" data-name="{{ $filter['field'] === 'city' ? explode(' · ', $label)[0] : $label }}" @if($filter['hide'] ?? false) data-hide @endif @if(($filter['value'] ?? '') !== '') data-on @endif>{{ $slot }}</span>@endif
