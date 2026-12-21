{{-- One "fill from the ID image" control: choosing a file reads it (App\Livewire\Concerns\ReadsIdScan). $target names the fields to fill. --}}
<label class="hc-btn hc-btn-secondary hc-btn-sm" title="{{ __('identity.fill_row') }}" style="cursor:pointer;margin:0">
    <x-hc.icon name="id" :size="16"/><span>{{ __('identity.fill_short') }}</span>
    <input type="file" class="sr-only" wire:model="idUploads.{{ $target }}" multiple accept=".jpg,.jpeg,.png,.pdf">
</label>
