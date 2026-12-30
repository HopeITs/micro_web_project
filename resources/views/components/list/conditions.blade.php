{{--
    X17.2 the service row under the title. Every list keeps the same places (owner, 30 Dec 2026): the search box first (slot `search`), "+ condition"
    beside it; at the far end the view switch (slot `lead`), the columns (slot `tail`) and Excel, always last. The chips, one per condition, and "clear all" stand on their own line below, so no button ever moves. On a phone only the switch, "Conditions N" and the order (slot `sort`) stay; the chips
    are in the panel. Every chip: ['key', 'label', 'summary', 'remove' => a wire:click expression, 'edit' => a wire expression or null].
    :add="false" for a list with nothing to choose: no "+ condition" (a phone keeps its button while there is a search to type).
    Pressing a chip or "+ condition" opens the panel of the frame (panelOpen); its focus returns to the control that opened it.
--}}
@props(['chips' => [], 'clear' => 'clearFilters', 'add' => true, 'excel' => false, 'excelTitle' => null])
<div class="hc-l-bar">
    @isset($search)<div class="hc-l-find">{{ $search }}</div>@endisset
    @if($add || $chips !== [] || isset($search))<button type="button" class="hc-l-btn hc-l-phone" x-on:click="panelOpen = true" aria-haspopup="dialog" data-open="filters-phone"><x-hc.icon name="filter" :size="18"/>{{ $chips === [] ? __('lists.conditions') : __('lists.conditions_n', ['count' => count($chips)]) }}</button>@endif
    {{ $sort ?? '' }}
    @if($add)<button type="button" class="hc-l-btn hc-l-desk" x-on:click="panelOpen = true" aria-haspopup="dialog" :aria-expanded="panelOpen ? 'true' : 'false'" aria-label="{{ __('lists.add_condition_label') }}" data-open="filters">+ {{ __('lists.add_condition') }}</button>@endif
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
        @if($chips !== [])
            <button type="button" class="hc-l-link" wire:click="{{ $clear }}" data-clear-all>{{ __('lists.clear_all') }}</button>
        @endif
    </div>
    {{ $lead ?? '' }}
    <div class="hc-l-tail">{{ $tail ?? '' }}@if($excel)<button type="button" class="hc-l-btn hc-l-desk" :class="n() > 0 && 'is-away'" wire:click="exportTable('xlsx')" wire:loading.attr="disabled" wire:target="exportTable" @if($excelTitle) title="{{ $excelTitle }}" @endif data-export="list"><x-hc.icon name="download" :size="18"/>{{ __('lists.excel') }}</button>@endif</div>
</div>
