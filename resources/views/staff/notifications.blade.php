<x-layouts.hc :title="__('staff.notifications.title')">
    {{-- X17.6: the title, the send button and the list are the Livewire component. --}}
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:notification-list />
</x-layouts.hc>
