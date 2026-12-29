{{--
    X17.3.3 the second line of a phone card whose press opens every column of the row under it, for a list with more columns than a card shows and
    no page of its own to open: <tr x-data="{ all: false }" :class="{ 'is-all': all }">, this in td.is-title, and class `is-rest` with a data-label
    on the cells that open. Hidden on wide screens, where the same words are columns.
--}}
@props(['words' => [], 'name' => ''])
<button type="button" class="hc-l-sub hc-l-all" x-on:click="all = ! all" :aria-expanded="all ? 'true' : 'false'"><span class="sr-only">{{ $name }} </span>@foreach(array_values(array_filter($words, fn ($w) => (string) $w !== '')) as $i => $w)@if($i > 0) • @endif<bdi>{{ $w }}</bdi>@endforeach</button>
