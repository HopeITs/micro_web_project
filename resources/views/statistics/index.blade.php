<x-layouts.hc :title="__('statistics.title')">
    <x-hc.data-hub/>
    {{-- X4 W2b: the axes moved into the workspace; this page stays reachable until the owner accepts the move. --}}
    <x-hc.alert type="info" style="margin-block-end:16px" data-moved>
        {{ __('data.statistics_moved') }}
        <a class="row-link" href="{{ route('explore.index', ['locale' => app()->getLocale(), 'ds' => 'projects', 'v' => 'pivot', 'rows' => 'state']) }}">{{ __('data.statistics_moved_link') }}</a>
    </x-hc.alert>
    <livewire:statistics-page />
</x-layouts.hc>
