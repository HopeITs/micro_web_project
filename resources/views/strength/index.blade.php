<x-layouts.hc :title="__('strength.list.title')">
    {{-- X17.3: the heading and the buttons are the list's own (the sentence of its conditions). --}}
    <div class="hc-l"><x-hc.back :to="route('home', ['locale' => app()->getLocale()])" :label="__('hc.back_to.home')"/></div>
    <livewire:strength-list />
</x-layouts.hc>
