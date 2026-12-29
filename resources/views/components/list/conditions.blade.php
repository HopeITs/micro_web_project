{{--
    X17.2 the row under the title: the view switch (slot `lead`), one chip per condition, "+ condition", "clear all", the small search
    (slot `search`) and the columns (slot `tail`). On a phone only the switch, "Conditions N" and the order (slot `sort`) stay; the chips
    are in the panel. Every chip: ['key', 'label', 'summary', 'remove' => a wire:click expression, 'edit' => a wire expression or null].
    :add="false" for a list with nothing to choose: no "+ condition" (a phone keeps its button while there is a search to type).
    Pressing a chip or "+ condition" opens the panel of the frame (panelOpen); its focus returns to the control that opened it.
--}}
@props(['chips' => [], 'clear' => 'clearFilters', 'add' => true])
<div class="hc-l-bar">
    {{ $lead ?? '' }}
    @if($add || $chips !== [] || isset($search))<button type="button" class="hc-l-btn hc-l-phone" x-on:click="panelOpen = true" aria-haspopup="dialog" data-open="filters-phone"><x-hc.icon name="filter" :size="18"/>{{ $chips === [] ? __('lists.conditions') : __('lists.conditions_n', ['count' => count($chips)]) }}</button>@endif
    {{ $sort ?? '' }}
    <div class="hc-l-chips" role="group" aria-label="{{ __('lists.conditions') }}">
        @foreach($chips as $chip)
            <span class="hc-l-chip" wire:key="chip-{{ $chip['key'] }}" data-chip="{{ $chip['key'] }}">
                @php($words = $chip['label'].(in_array($chip['summary'], ['', $chip['label']], true) ? '' : ': '.$chip['summary']))
                @if(($chip['edit'] ?? null) !== null)
                    <button type="button" class="hc-l-chip-main" x-on:click="panelOpen = true; {{ $chip['edit'] }}" aria-haspopup="dialog" title="{{ __('lists.edit_condition', ['field' => $words]) }}"><span>{{ $words }}</span></button>
                @else
                    <span class="hc-l-chip-main"><span>{{ $words }}</span></span>
                @endif
                <button type="button" class="hc-l-chip-x" wire:click="{{ $chip['remove'] }}" aria-label="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}" title="{{ __('hc.filter_remove', ['field' => $chip['label']]) }}"><x-hc.icon name="x" :size="16"/></button>
            </span>
        @endforeach
        @if($add)<button type="button" class="hc-l-btn" x-on:click="panelOpen = true" aria-haspopup="dialog" :aria-expanded="panelOpen ? 'true' : 'false'" aria-label="{{ __('lists.add_condition_label') }}" data-open="filters">+ {{ __('lists.add_condition') }}</button>@endif
        @if($chips !== [])
            <button type="button" class="hc-l-link" wire:click="{{ $clear }}" data-clear-all>{{ __('lists.clear_all') }}</button>
        @endif
    </div>
    <div class="hc-l-tail">{{ $search ?? '' }}{{ $tail ?? '' }}</div>
</div>
