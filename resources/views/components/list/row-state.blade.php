{{-- X17.2 a state in a list row: a grey icon and its word. Finished or paid is green, late or refused by its own date is red; the word always says it. $cell: Field::cell(). --}}
@props(['cell'])
@php
    $project = $cell['state_en'] ?? null;
    $look = match (true) {
        $project === 'Finished', $project === null && $cell['tone'] === 'ok' => 'is-done',
        $project === null && $cell['tone'] === 'danger' => 'is-late',
        default => '',
    };
    $icon = $cell['icon'] ?? ['is-done' => 'check', 'is-late' => 'clock'][$look] ?? null;
@endphp
<span class="hc-l-state {{ $look }}" @if($project) data-state="{{ $project }}" @endif>@if($icon)<x-hc.icon :name="$icon" :size="18"/>@endif<span>{{ $cell['text'] }}</span></span>
