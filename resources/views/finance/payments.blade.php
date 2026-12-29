<x-layouts.hc :title="__('finance.section.title')">
    {{-- X17.2.4: the heading and the buttons are the list's own (the sentence of its conditions). --}}
    @include('partials.section-tabs', ['section' => 'finance', 'current' => 'payments'])
    <livewire:payment-schedule />
</x-layouts.hc>
