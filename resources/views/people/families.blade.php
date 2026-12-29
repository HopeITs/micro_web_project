<x-layouts.hc :title="__('families.title')">
    {{-- X17.2: the heading is the list's own (the sentence of its conditions, with its buttons); the section shows its tabs above it. --}}
    @include('people._tabs', ['current' => 'families'])
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:families-index />
</x-layouts.hc>
