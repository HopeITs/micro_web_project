<div class="ri-list" x-data="{ picked: [], recalc() { this.picked = Array.from(this.$root.querySelectorAll('input.hc-pick:checked')).map(input => Number(input.closest('tr').getAttribute('wire:key').slice(4))); } }"
     x-init="window.Livewire && Livewire.hook('commit', ({ succeed }) => succeed(() => queueMicrotask(() => recalc())))">
    @if(session('restored_saved'))<x-hc.alert type="success">{{ session('restored_saved') }}</x-hc.alert>@endif
    @if($project !== null)
        <x-hc.alert type="info">{{ __('restored.project_scope') }} <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" wire:click="$set('project', null)">{{ __('restored.all_projects') }}</button></x-hc.alert>
    @endif
    <x-hc.card :flush="true" class="hc-data-card">
        <x-hc.list-bar :bar="$listBar" :picker="$columnPicker" :export="true"/>
        <p class="hc-hint" style="padding:0 16px">{{ __('restored.status_hint') }}</p>
        @if($canManage)
            <div style="padding:0 16px 12px" x-show="picked.length > 0" x-cloak>
                <x-hc.button variant="secondary" icon="arrow" x-on:click="$wire.openBatch(picked)">{{ __('restored.dispose_selected') }} (<span x-text="picked.length"></span>)</x-hc.button>
            </div>
        @endif
        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty() && ! $this->columnFiltered())
                <x-hc.empty :title="__('restored.none')" icon="cart">{{ __('restored.none_hint') }}</x-hc.empty>
            @else
                <x-hc.data-table :rows="$rows" :table="$table" :filters="$this->columnFilters()" :selectable="$canManage"/>
            @endif
        </div>
        <div class="hc-pagination">
            <span aria-live="polite">{{ __('hc.results', ['count' => number_format($rows->total())]) }}@if($rows->lastPage() > 1) · {{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}@endif</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span><select class="hc-select" wire:model.live="perPage">
                @foreach($table['per_page_choices'] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
            </select></label>
            @if($rows->lastPage() > 1)
                <nav aria-label="pagination">
                    <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                    <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
                </nav>
            @endif
        </div>
    </x-hc.card>
</div>
