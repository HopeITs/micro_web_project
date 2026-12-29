<x-layouts.hc :title="__('field.meeting.title')">
    {{-- X17.3.3: the heading and the buttons are the list's own (the sentence of its conditions). --}}
    @include('partials.section-tabs', ['section' => 'meetings', 'current' => 'meetings'])
    @if(session('status'))<x-hc.alert type="success" style="margin-block-end:16px">{{ session('status') }}</x-hc.alert>@endif
    <livewire:profession-meeting-list/>
</x-layouts.hc>
