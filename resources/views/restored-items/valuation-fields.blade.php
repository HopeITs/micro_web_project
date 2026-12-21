<div class="ri-detail-grid">
    @unless($skipDescription ?? false)<x-hc.field class="ri-full-field" :label="__('restored_editor.description')" :for="$path.'.description'"><textarea id="{{ $path }}.description" class="hc-input" wire:model="{{ $path }}.description" rows="2"></textarea></x-hc.field>@endunless
    <x-hc.field :label="__('restored_editor.new_price')" :for="$path.'.current_new_price'"><input id="{{ $path }}.current_new_price" class="hc-input" inputmode="decimal" wire:model="{{ $path }}.current_new_price"></x-hc.field>
    <x-hc.field :label="__('restored_editor.used_price')" :for="$path.'.current_used_price'"><input id="{{ $path }}.current_used_price" class="hc-input" inputmode="decimal" wire:model="{{ $path }}.current_used_price"></x-hc.field>
    <x-hc.field :label="__('restored_editor.currency')" :for="$path.'.currency'"><select id="{{ $path }}.currency" class="hc-select" wire:model="{{ $path }}.currency"><option value="">{{ __('restored_editor.choose_currency') }}</option><option value="SYP">SYP</option><option value="USD">USD</option></select></x-hc.field>
    <x-hc.field :label="__('restored_editor.priced_on')" :for="$path.'.priced_on'"><input id="{{ $path }}.priced_on" class="hc-input" type="date" wire:model="{{ $path }}.priced_on"></x-hc.field>
    <x-hc.field :label="__('restored_editor.notes')" :for="$path.'.notes'"><textarea id="{{ $path }}.notes" class="hc-input" wire:model="{{ $path }}.notes" rows="2"></textarea></x-hc.field>
</div>
