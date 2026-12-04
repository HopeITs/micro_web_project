{{-- "Add here" at a place of page $p ($at = the index the new block takes); $full: shown open (end of the page), else behind "+ add here". --}}
<div class="rpb-add" wire:key="add-{{ $p }}-{{ $at }}" x-data="{ open: {{ $full ? 'true' : 'false' }} }">
    @if(! $full)
        <button type="button" class="rpb-add-toggle" x-show="! open" x-on:click="open = true" aria-expanded="false">+ {{ __('reports_page.add_here_toggle') }}</button>
    @endif
    <div class="rpb-add-row" x-show="open" @if(! $full) x-cloak @endif role="group" aria-label="{{ $first ? __('reports_page.start_with') : __('reports_page.add_here_label') }}">
        <span>{{ $first ? __('reports_page.start_with') : __('reports_page.add_here_label') }}</span>
        <button type="button" class="hc-chip" wire:click="addItem('text', {{ $p }}, {{ $at }})">{{ __('reports_page.add_text_block') }}</button>
        <button type="button" class="hc-chip" wire:click="openAsk({{ $p }}, {{ $at }})">{{ __('reports_page.add_table_block') }}</button>
        <button type="button" class="hc-chip" wire:click="chooseFromData" title="{{ __('reports_page.add_from_data_hint') }}">{{ __('reports_page.add_from_data') }}</button>
    </div>
    @if($askPage === $p && $askIndex === $at)
        @include('livewire.reports-page.askbox')
    @endif
</div>
