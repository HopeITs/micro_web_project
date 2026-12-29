{{-- X17.2 the second line of a row as a phone card: "project • number", a link that covers the card. Hidden on wide screens, where the same words are columns. --}}
@props(['words' => [], 'href' => null])
@php($text = implode(' • ', array_filter($words, fn ($w) => $w !== '')))
@if($href)
    <a class="hc-l-sub" href="{{ $href }}">{{ $text }}</a>
@else
    <span class="hc-l-sub">{{ $text }}</span>
@endif
