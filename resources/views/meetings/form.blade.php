<x-layouts.hc :title="__('field.meeting.title')">
    <div class="hc-pf fm mt">
        <x-hc.back bare :to="route('meetings.index', ['locale' => app()->getLocale()])" :label="__('field.meeting.back')"/>
        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif
        <livewire:profession-meeting-form :meeting-id="$meetingId" :city="$city" />
    </div>
</x-layouts.hc>
