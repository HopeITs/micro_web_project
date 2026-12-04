{{-- X7 T10d: from / to date inputs for a drawer; live (wire:model.live on `from` and `to` of the list). --}}
<fieldset class="hc-filter-editor" style="border:0;margin-block-end:12px">
    <legend class="hc-label">{{ __('audit.from') }} / {{ __('audit.to') }}</legend>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
        <label class="hc-field"><span class="hc-label">{{ __('audit.from') }}</span><input type="date" class="hc-input" wire:model.live="from" min="2000-01-01" max="2100-12-31"></label>
        <label class="hc-field"><span class="hc-label">{{ __('audit.to') }}</span><input type="date" class="hc-input" wire:model.live="to" min="2000-01-01" max="2100-12-31"></label>
    </div>
</fieldset>
