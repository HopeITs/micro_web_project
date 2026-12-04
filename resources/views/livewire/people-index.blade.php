<div>
    @include('partials.filters-style')
    <x-hc.card :flush="true" class="hc-data-card">
        {{-- X7 T10a: the one-row list bar (tabs with / without projects, search and ask, cities, filters, columns, one Excel button). --}}
        <x-hc.list-bar :bar="$listBar" :picker="$columnPicker" :export="true"/>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($people->isEmpty() && ! $this->columnFiltered())
                <x-hc.empty :title="__('hc.no_results')">{{ __('people.no_results_hint') }}</x-hc.empty>
            @else
            {{-- X7 T11a: sorting and a filter under each column (the drawer's filters, one state). --}}
                <x-hc.data-table :rows="$people" :table="$table" :filters="$this->columnFilters()"/>
            @endif
        </div>

        @if($people->total() > $table['per_page_choices'][0] || $people->lastPage() > 1)
        <div class="hc-pagination">
            <span aria-live="polite">{{ __('hc.results', ['count' => number_format($people->total())]) }} · {{ __('hc.page', ['page' => $people->currentPage(), 'pages' => $people->lastPage()]) }}</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                <select class="hc-select" wire:model.live="perPage">
                    @foreach($table['per_page_choices'] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
                </select>
            </label>
            @if($people->lastPage() > 1)
            <nav aria-label="pagination">
                <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$people->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $people->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
            </nav>
            @endif
        </div>
        @endif
    </x-hc.card>
</div>
