<x-layouts.hc :title="__('kobo.title')">
    <x-hc.visits-hub/>
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:12px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:kobo-index />
</x-layouts.hc>
