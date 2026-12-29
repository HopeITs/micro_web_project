<x-layouts.hc :title="__('restored.title')">
    {{-- X17.3.2: the heading and the buttons are the list's own (the sentence of its conditions). --}}
    <x-hc.back :to="route('home', ['locale' => app()->getLocale()])" :label="__('hc.back_to.home')"/>
    <livewire:restored-items-list />
</x-layouts.hc>
