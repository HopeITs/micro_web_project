{{--
    X17.5 a yes/no question on one line, with what the answer opens right under it (the slot; the caller draws it only when it is open).
    :model the Livewire path · :live answers go at once (they open something) · :id for the first answer · :read shows the answer as text (:value).
--}}
@props(['label', 'model', 'live' => true, 'id' => null, 'error' => null, 'read' => false, 'value' => ''])
<div {{ $attributes->class('fm-q hc-question') }}>
    <div class="fm-q-line">
        <span class="fm-q-label">{{ $label }}</span>
        @if($read)<span class="fm-value">{{ ['1' => __('people.yes'), '0' => __('people.no')][(string) $value] ?? '—' }}</span>
        @else
        <div class="hc-choice" role="radiogroup" aria-label="{{ $label }}">
            @foreach(['1' => 'yes', '0' => 'no'] as $code => $word)
            <label><input type="radio" value="{{ $code }}" @if($id && $code === 1) id="{{ $id }}" @endif @if($live) wire:model.live="{{ $model }}" @else wire:model="{{ $model }}" @endif>{{ __('people.'.$word) }}</label>
            @endforeach
        </div>
        @endif
    </div>
    @if($error)<p class="hc-error" role="alert">{{ $error }}</p>@endif
    @if($slot->isNotEmpty())<div class="fm-q-open">{{ $slot }}</div>@endif
</div>
