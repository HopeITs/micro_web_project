{{--
    X17.5 one section of a long form (see x-form.steps). One section is on the screen at a time; the others stay in the page, so what was typed
    is saved with the rest, and all of them print. `first` is the one the page opens with. The address #id opens it.
    The browser alone opens and closes it (wire:ignore.self), so a Livewire answer never moves the person to another section.
--}}
@props(['id', 'title', 'first' => false])
<section id="{{ $id }}" data-form-section data-title="{{ $title }}" aria-labelledby="{{ $id }}-title" wire:ignore.self {{ $attributes->class('hc-card fm-section') }} @unless($first) data-closed @endunless>
    <h2 id="{{ $id }}-title" tabindex="-1">{{ $title }}</h2>
    {{ $slot }}
</section>
