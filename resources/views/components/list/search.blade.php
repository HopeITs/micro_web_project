{{--
    The one search box of a list: typing searches the rows; «اسأل» (or Enter) reads the words as conditions. A column pasted from Excel becomes commas.
    model: the search property; can: whether this list can be asked; note: the tooltip; phone: the box of the conditions panel (it closes the panel).
--}}
@props(['id', 'model' => 'search', 'can' => true, 'note' => '', 'max' => 1000, 'phone' => false])
@php
    $paste = "const t = (\$event.clipboardData || window.clipboardData).getData('text'); if (/[\\r\\n]/.test(t)) { \$event.preventDefault(); \$el.setRangeText(t.split(/[\\r\\n]+/).map(s => s.trim()).filter(Boolean).join(', '), \$el.selectionStart, \$el.selectionEnd, 'end'); \$el.dispatchEvent(new Event('input', { bubbles: true })); }";
    $submit = ($can ? '$wire.askSearch(); ' : '').($phone ? 'panelOpen = false' : '');
@endphp
<form @class(['hc-l-search', 'has-ask' => $can, 'hc-l-phone' => $phone]) role="search" x-on:submit.prevent="{{ $submit }}">
    <x-hc.icon name="search" :size="18"/>
    <label class="sr-only" for="{{ $id }}">{{ __('lists.search_here') }}</label>
    <input id="{{ $id }}" type="search" wire:model.live.debounce.300ms="{{ $model }}" placeholder="{{ $can ? __('lists.search_or_ask') : __('lists.search_here') }}" title="{{ $note }}" maxlength="{{ $max }}" autocomplete="off" x-on:paste="{{ $paste }}" @if(! $phone) data-ask="search" @endif>
    @if($can)<button type="submit" class="hc-l-ask" title="{{ __('lists.search_hint') }}" data-ask-button><x-hc.icon name="spark" :size="16"/>{{ __('hc.list_bar.ask') }}</button>@endif
</form>
