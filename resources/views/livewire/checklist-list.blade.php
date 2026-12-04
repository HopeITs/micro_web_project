<div>
    <x-hc.card :flush="true" class="hc-data-card">
        {{-- X7 T8c: the one-row list bar of the data page (tabs by the application path, search and ask, cities, filters, columns). --}}
        <x-hc.list-bar :bar="$listBar" :picker="$columnPicker" :export="true"/>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty() && ! $this->columnFiltered())
                <x-hc.empty :title="__('checklists.list.none')" icon="clipboard">{{ __('checklists.list.none_hint') }}</x-hc.empty>
            @else
                {{-- X7 T11a: sorting and a filter under each column (the drawer's filters, one state). --}}
                <x-hc.data-table :rows="$rows" :table="$table" :filters="$this->columnFilters()"/>
            @endif
        </div>

        <div class="hc-pagination">
            <span aria-live="polite">{{ __('checklists.list.total', ['count' => number_format($rows->total())]) }}@if($rows->lastPage() > 1) · {{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}@endif</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                <select class="hc-select" wire:model.live="perPage">
                    @foreach($table['per_page_choices'] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                </select>
            </label>
            @if($rows->lastPage() > 1)
            <nav aria-label="pagination">
                <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
            </nav>
            @endif
        </div>
    </x-hc.card>
</div>
