{{-- "Fill from the ID image" above the identity fields of a person ($target), with its review under it. --}}
@php($canReadId = app(\App\Services\Identity\IdentityReviewService::class)->enabled())
<div style="margin-block-end:12px">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <label class="hc-btn hc-btn-secondary" style="cursor:{{ $canReadId ? 'pointer' : 'not-allowed' }};margin:0;{{ $canReadId ? '' : 'opacity:.55' }}" data-id-scan="{{ $target }}">
            <x-hc.icon name="id" :size="16"/> {{ ($idFiles[$target] ?? []) === [] ? __('identity.fill') : __('identity.add_side') }}
            <input type="file" class="sr-only" wire:model="idUploads.{{ $target }}" multiple accept=".jpg,.jpeg,.png,.pdf" @disabled(! $canReadId)>
        </label>
        <span class="muted" wire:loading wire:target="idUploads.{{ $target }}">{{ __('identity.reading') }}</span>
        <span class="muted" style="font-size:.85rem" wire:loading.remove wire:target="idUploads.{{ $target }}">{{ $canReadId ? __('identity.fill_hint') : __('identity.errors.disabled') }}</span>
    </div>
    @if(($idReading['target'] ?? $idScanTarget) === $target)
        @include('people._id-scan-review')
    @endif
</div>
