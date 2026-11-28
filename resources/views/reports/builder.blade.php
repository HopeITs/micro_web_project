<x-layouts.hc :title="__('report_builder.title')">
    <x-hc.data-hub/>
    {{-- X4 W2b part 2: this page moved into the workspace; it stays reachable until the owner accepts the move. --}}
    <x-hc.alert type="info" style="margin-block-end:16px" data-moved>
        {{ __('data.reports_moved') }}
        <a class="row-link" href="{{ route('explore.index', ['locale' => app()->getLocale()] + ['v' => 'pivot']) }}">{{ __('data.reports_moved_link') }}</a>
    </x-hc.alert>
    <livewire:report-builder />
</x-layouts.hc>
