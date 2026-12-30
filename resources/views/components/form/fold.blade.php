{{--
    X17.5 optional extras folded in one line: :title says what is inside, :note whether anything is filled ("2 of 6 filled", "empty").
    A person opens and closes it (wire:ignore.self keeps that over a Livewire answer); an error inside opens it (forms.js).
    Also one repeated row of many fields: :title and :note are then its own words (see applications/_grid).
--}}
@props(['title', 'note' => null, 'open' => false])
<details wire:ignore.self {{ $attributes->class('fm-fold') }} @if($open) open @endif>
    <summary><span class="fm-fold-title">{{ $title }}</span>@if($note !== null && $note !== '')<span class="fm-fold-note">{{ $note }}</span>@endif<x-hc.icon name="chevron" :size="18" class="chev"/></summary>
    <div class="fm-fold-body">{{ $slot }}</div>
</details>
