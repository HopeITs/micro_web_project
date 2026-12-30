@php
    $id = 'k-'.str_replace('.', '-', $model);
    $kind = $field['kind'];
    $rule = \App\Services\Kobo\KoboRules::for($uid, $field['path']);
    $required = ($rule['required'] ?? false) && $kind !== 'geopoint';
    $appearance = (string) ($rule['appearance'] ?? '');
    $multiline = $kind === 'text' && str_contains($appearance, 'multiline');
    $likert = $kind === 'select_one' && str_contains($appearance, 'likert');
    $live = ($field['role'] === 'stage' || isset(\App\Services\Kobo\KoboRules::controlling($uid)[$field['path']])) && in_array($kind, ['select_one', 'select_multiple', 'date'], true);
    $fixed = $auto !== null && $auto['locked'];
    $bind = $live ? 'wire:model.live' : 'wire:model';
    $digits = $kind === 'text' && str_contains($appearance, 'numbers');
    // X17.5 a width that fits the answer (a long question takes more); lists of choices and long texts take the whole line.
    $size = match (true) {
        $kind === 'select_multiple' || $likert || $multiline => 'w',
        $kind === 'geopoint' || mb_strlen($field['label']) > 70 => 'l',
        in_array($kind, ['integer', 'decimal', 'date'], true) && mb_strlen($field['label']) <= 35 => 's',
        default => 'm',
    };
    // Without $manage the stored answer is text.
    $said = '';
    if (! $manage) {
        $given = data_get(['a' => $a, 'r' => $r], $model);
        $word = fn ($code) => (string) (collect($field['choices'])->firstWhere('code', $code)['label'] ?? $code);
        $said = match (true) {
            $fixed => (string) $auto['text'],
            is_array($given) => implode('، ', array_map($word, $given)),
            $kind === 'select_one' && trim((string) $given) !== '' => $word($given),
            default => trim((string) $given),
        };
    }
@endphp
<div class="hc-field fm-{{ $size }}{{ $manage ? '' : ' fm-read' }}" wire:key="{{ $id }}">
    @if(! $manage)
        <span class="hc-label">{{ $field['label'] }}</span>
        <span class="fm-value" dir="auto">{{ $said !== '' ? $said : '—' }}</span>
        @if($fixed)<p class="hc-hint">{{ __('kobo.visit.from_file') }}</p>@endif
    @elseif($fixed)
        <label class="hc-label" for="{{ $id }}">{{ $field['label'] }}</label>
        <input class="hc-input" id="{{ $id }}" value="{{ $auto['text'] }}" readonly>
        <p class="hc-hint">{{ __('kobo.visit.from_file') }}</p>
    @elseif($kind === 'select_multiple')
        <span class="hc-label">{{ $field['label'] }}@if($required)<span class="req" aria-hidden="true">*</span>@endif</span>
        <div class="fm-checks">
            @foreach($field['choices'] as $c)
                <label class="hc-check"><input type="checkbox" value="{{ $c['code'] }}" {{ $bind }}="{{ $model }}"> {{ $c['label'] }}</label>
            @endforeach
        </div>
    @elseif($likert && $field['choices'] !== [])
        <span class="hc-label">{{ $field['label'] }}@if($required)<span class="req" aria-hidden="true">*</span>@endif</span>
        <div class="hc-choice" role="radiogroup">
            @foreach($field['choices'] as $c)
                <label><input type="radio" name="{{ $id }}" value="{{ $c['code'] }}" {{ $bind }}="{{ $model }}"> {{ $c['label'] }}</label>
            @endforeach
        </div>
    @else
        <label class="hc-label" for="{{ $id }}">{{ $field['label'] }}@if($required)<span class="req" aria-hidden="true">*</span>@endif</label>
        @if($kind === 'select_one' && $field['choices'] !== [])
            <select class="hc-select" id="{{ $id }}" {{ $bind }}="{{ $model }}">
                <option value="">—</option>
                @foreach($field['choices'] as $c)<option value="{{ $c['code'] }}">{{ $c['label'] }}</option>@endforeach
            </select>
        @elseif($kind === 'integer' || $kind === 'decimal')
            <input class="hc-input num ltr" id="{{ $id }}" inputmode="{{ $kind === 'integer' ? 'numeric' : 'decimal' }}" data-numeric="{{ $kind }}" wire:model="{{ $model }}" autocomplete="off">
            <p class="hc-error" data-numeric-hint role="status" hidden>{{ __('kobo.visit.digits_only') }}</p>
        @elseif($kind === 'date')
            <input class="hc-input num ltr" type="date" id="{{ $id }}" {{ $bind }}="{{ $model }}">
        @elseif($kind === 'geopoint')
            <div class="fm-geo" x-data="{ busy: false, failed: false, locate() { this.busy = true; this.failed = false; navigator.geolocation ? navigator.geolocation.getCurrentPosition(p => { $wire.set('{{ $model }}', p.coords.latitude.toFixed(6) + ' ' + p.coords.longitude.toFixed(6)); this.busy = false; }, () => { this.failed = true; this.busy = false; }, { enableHighAccuracy: true, timeout: 15000 }) : (this.failed = true, this.busy = false); } }">
                <input class="hc-input ltr" id="{{ $id }}" wire:model="{{ $model }}" placeholder="{{ __('kobo.visit.geopoint') }}">
                <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" data-changes @click="locate()" :disabled="busy">{{ __('kobo.visit.locate') }}</button>
                <span class="hc-error" x-show="failed" x-cloak>{{ __('kobo.visit.locate_failed') }}</span>
            </div>
        @elseif($multiline)
            <textarea class="hc-textarea" id="{{ $id }}" rows="3" wire:model="{{ $model }}"></textarea>
        @else
            <input class="hc-input" id="{{ $id }}" wire:model="{{ $model }}" @if($digits) inputmode="numeric" @endif autocomplete="off">
        @endif
    @endif
    @if($auto !== null && ! $fixed && $manage)<p class="hc-hint">{{ __('kobo.visit.prefilled') }}</p>@endif
    @if(isset($rule['hint']))<p class="hc-hint">{{ $rule['hint'] }}</p>@endif
    @error($model)<p class="hc-error" role="alert">{{ $message }}</p>@enderror
</div>
