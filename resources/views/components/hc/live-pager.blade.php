{{-- X7 T10d: previous / next of a Livewire list that uses WithPagination (the same markup as the plain pager). --}}
@props(['rows'])
@if($rows->lastPage() > 1)
<div class="hc-pagination">
    <span>{{ __('hc.page', ['page' => number_format($rows->currentPage()), 'pages' => number_format($rows->lastPage())]) }}</span>
    <nav aria-label="pagination">
        <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
        <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
    </nav>
</div>
@endif
