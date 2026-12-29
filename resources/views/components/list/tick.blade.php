{{-- X17.3.6 the tick box of a row in <x-list.plain picks>: a cell of its own at the start of the row; without `id` the heading that ticks the rows shown. The row carries data-row and :class="isOn(id) && 'is-picked'". --}}
@props(['id' => null, 'name' => ''])
@if($id === null)
    <th scope="col" class="hc-l-tick"><label><input type="checkbox" x-effect="$el.checked = shownState() === 2; $el.indeterminate = shownState() === 1" x-on:change="flipShown(); $el.checked = shownState() === 2" aria-label="{{ __('lists.pick_shown') }}" data-pick-shown></label></th>
@else
    <td class="hc-l-tick"><label><input type="checkbox" x-effect="$el.checked = isOn('{{ $id }}')" x-on:change="flip('{{ $id }}', $el)" aria-label="{{ __('lists.pick_row', ['name' => $name]) }}" data-pick></label></td>
@endif
