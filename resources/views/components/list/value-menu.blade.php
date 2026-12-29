{{-- X17.3.6 the one menu of the values in the cells of a list (<x-list.value>): "show only", "hide" and "remove this column's condition". Inside the frame of the list (hcList). --}}
<p id="hc-l-val-hint" class="sr-only">{{ __('lists.value_hint') }}</p>
<div class="hc-l-menu" x-ref="values" x-show="cellOpen" x-cloak x-trap="cellOpen" role="dialog" :aria-label="cell.name" x-on:keydown.escape.stop="cellOpen = false" x-on:click.outside="$event.target.closest('.hc-l-val') || (cellOpen = false)" data-value-menu>
    <button type="button" x-on:click="pickCell('only')" data-cell="only" x-text="@js(__('lists.only_value')).replace(':value', () => cell.name)"></button>
    <button type="button" x-show="cell.hide" x-on:click="pickCell('not')" data-cell="not" x-text="@js(__('lists.hide_value')).replace(':value', () => cell.name)"></button>
    <button type="button" x-show="cell.on" x-on:click="pickCell('all')" data-cell="all">{{ __('lists.clear_column') }}</button>
</div>
