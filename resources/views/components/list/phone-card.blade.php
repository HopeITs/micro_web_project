{{-- X17.2 the second line of a row as a phone card: "project • number", a link that covers the card (click: a wire:click expression instead of an address). Hidden on wide screens, where the same words are columns. --}}
@props(['words' => [], 'href' => null, 'click' => null])
@php($text = implode(' • ', array_filter($words, fn ($w) => $w !== '')))
@if($href)
    <a class="hc-l-sub" href="{{ $href }}">{{ $text }}</a>
@elseif($click)
    <button type="button" class="hc-l-sub" wire:click="{{ $click }}">{{ $text }}</button>
@else
    <span class="hc-l-sub">{{ $text }}</span>
@endif
