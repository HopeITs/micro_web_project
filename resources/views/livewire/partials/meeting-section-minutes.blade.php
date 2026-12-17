<div class="hc-field">
    <label class="hc-label" for="{{ $fieldId }}">{{ $section->label }}</label>
    <textarea id="{{ $fieldId }}" class="hc-input" rows="3"
        wire:model="state.minutes.{{ $section->id }}" @disabled($dis)></textarea>
</div>
