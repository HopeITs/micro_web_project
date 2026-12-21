{{-- "Fill from the ID image" above the identity fields of a person ($target), with its review under it. --}}
<div style="margin-block-end:12px">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <label class="hc-btn hc-btn-secondary" style="cursor:pointer;margin:0" data-id-scan="{{ $target }}">
            <x-hc.icon name="id" :size="16"/> {{ __('identity.fill') }}
            <input type="file" class="sr-only" wire:model="idUploads.{{ $target }}" accept=".jpg,.jpeg,.png,.pdf">
        </label>
        <span class="muted" wire:loading wire:target="idUploads.{{ $target }}">{{ __('identity.reading') }}</span>
        <span class="muted" style="font-size:.85rem" wire:loading.remove wire:target="idUploads.{{ $target }}">{{ __('identity.fill_hint') }}</span>
    </div>
    @if(($idReading['target'] ?? $idScanTarget) === $target)
        @include('people._id-scan-review')
    @endif
</div>
