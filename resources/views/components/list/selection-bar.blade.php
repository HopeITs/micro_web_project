{{--
    X17.2 (Stitch 4) the one dark bar while rows are picked: how many, "select all N", the actions on the picked rows, "clear". It takes the
    place of the page's own Excel / report / save buttons. On a phone the count stays above the cards and the actions become the bar at the
    bottom of the screen. $actions: list of ['label', 'short', 'icon', 'click' => a wire:click expression, 'key']; only those the account may use.
    Slot: the table's own actions, for who may do them.
--}}
@props(['actions' => []])
<div class="hc-l-pick" x-show="n() > 0 || selecting" x-cloak role="region" aria-label="{{ __('lists.select') }}" data-selection-bar>
    <strong role="status" aria-live="polite" x-text="words(@js(__('lists.picked_of')))"></strong>
    <button type="button" class="hc-l-pick-link" x-show="n() < total()" x-on:click="pickAll()" data-pick-all><span class="hc-l-desk" x-text="words(@js(__('lists.pick_all')))"></span><span class="hc-l-phone">{{ __('lists.pick_all_short') }}</span></button>
    <div class="hc-l-pick-acts" x-show="n() > 0">
        @foreach($actions as $action)
            <button type="button" wire:click="{{ $action['click'] }}" wire:loading.attr="disabled" data-picked-action="{{ $action['key'] }}"><x-hc.icon :name="$action['icon']" :size="20" class="hc-l-phone"/><span class="hc-l-desk">{{ $action['label'] }}</span><span class="hc-l-phone">{{ $action['short'] }}</span></button>
        @endforeach
        {{ $slot }}
    </div>
    <button type="button" class="hc-l-pick-link is-end" x-on:click="unpick()" data-pick-clear><x-hc.icon name="x" :size="16" class="hc-l-desk"/><span class="hc-l-desk">{{ __('lists.cancel_pick') }}</span><span class="hc-l-phone">{{ __('lists.cancel') }}</span></button>
    <p class="hc-l-pick-full" x-show="full" role="alert">{{ __('lists.too_many_picked', ['max' => \App\Support\Datasets\QuerySpec::MAX_VALUES]) }}</p>
</div>
