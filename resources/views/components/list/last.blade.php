{{-- X17.3.6 one quiet line on return: the last conditions of this list and the button that puts them back (EasesSearching); they are never applied by themselves. --}}
@php($words = method_exists($this, 'lastLine') ? $this->lastLine() : [])
@if($words !== [])
    <p class="hc-l-note hc-l-last" data-last><span>{{ __('lists.last_seen') }} {{ implode(app()->isLocale('en') ? ', ' : '، ', array_map(fn ($w) => __('lists.quoted', ['text' => $w]), $words)) }}</span>
        <button type="button" class="hc-l-link" wire:click="restoreLast" data-restore-last>{{ __('lists.last_restore') }}</button></p>
@endif
