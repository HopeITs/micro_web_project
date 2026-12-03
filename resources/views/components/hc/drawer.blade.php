{{--
    X7: drawer. A side drawer for a short form inside a Livewire component: rendered only while open (the component decides), slides from
    the inline end (left in Arabic, right in English) and becomes a bottom sheet on phones. Focus is trapped while open and returns to the
    button that opened it; Esc, the backdrop and the close button call the component's `close` method. Built on the shared .hc-drawer.
--}}
@props(['id', 'title', 'close' => 'close', 'closeLabel' => __('project_page.needs.drawer.close')])
<div class="hc-drawer-root" wire:key="{{ $id }}" x-data x-on:keydown.escape.window.prevent="$wire.{{ $close }}()">
    <div class="hc-overlay" wire:click="{{ $close }}" aria-hidden="true"></div>
    <section {{ $attributes->class('hc-drawer hc-drawer-sheet') }} id="{{ $id }}" role="dialog" aria-modal="true" aria-labelledby="{{ $id }}-title" x-trap.noscroll="true">
        <header>
            <h2 id="{{ $id }}-title">{{ $title }}</h2>
            <button type="button" class="hc-icon-btn" wire:click="{{ $close }}" aria-label="{{ $closeLabel }}" title="{{ $closeLabel }}"><x-hc.icon name="x"/></button>
        </header>
        <div class="hc-drawer-body">{{ $slot }}</div>
        @isset($footer)<footer>{{ $footer }}</footer>@endisset
    </section>
</div>
