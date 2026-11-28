<x-layouts.hc :title="__('search.title')">
    <x-hc.data-hub/>
    {{-- X4 W2b part 2: this page moved into the workspace; it stays reachable until the owner accepts the move. --}}
    <x-hc.alert type="info" style="margin-block-end:16px" data-moved>
        {{ __('data.search_moved') }}
        <a class="row-link" href="{{ route('explore.index', ['locale' => app()->getLocale()] + ['ds' => 'search_applications']) }}">{{ __('data.search_moved_link') }}</a>
    </x-hc.alert>
    <livewire:search-page />
</x-layouts.hc>
