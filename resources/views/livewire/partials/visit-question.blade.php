{{-- One visit question: the label, the stored choice as radio pills (none for a text-only question) and its note. Without $manage both are text. --}}
@php
    $key = $model.'.'.$slot;
    $given = data_get(['q' => $q, 'office' => $office], $key) ?? ['value' => '', 'text' => ''];
@endphp
<div class="fm-q fm-ques" wire:key="{{ $key }}">
    @if($label)<span class="fm-q-label">{{ $label }}</span>@endif
    @if(! $manage)
        @if($domain !== null)<span class="fm-value">{{ isset($domain[$given['value']]) ? __('visits.choice.'.$domain[$given['value']]) : '—' }}</span>@endif
        @if(trim($given['text']) !== '' || $domain === null)<span class="fm-value" dir="auto">{{ trim($given['text']) !== '' ? $given['text'] : '—' }}</span>@endif
    @else
        @if($domain !== null)
            <div class="hc-choice" role="radiogroup" @if($label) aria-label="{{ $label }}" @endif>
                @foreach($domain as $value => $choice)
                    <label><input type="radio" name="{{ $key }}" value="{{ $value }}" wire:model="{{ $key }}.value"> {{ __('visits.choice.'.$choice) }}</label>
                @endforeach
            </div>
            @error($key.'.value')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
        @endif
        <input class="hc-input" aria-label="{{ __('visits.fields.note') }}" placeholder="{{ $domain === null ? __('visits.fields.answer') : __('visits.fields.note') }}" wire:model="{{ $key }}.text">
        @error($key.'.text')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
    @endif
</div>
