{{--
    A state in a list row: the approved outline chip (owner, 19-21 Dec 2026; back in the lists on 30 Dec 2026): one hue per state, always with its icon
    and its word. A project state takes the hue of App\Support\ProjectStatus; any other state takes its own tone, or the one its icon means.
    $cell: Field::cell(), or ['text', 'tone', 'icon', 'state_en']. The hues are the --c-* tokens of resources/css/modules/identity.css.
--}}
@props(['cell'])
@php
    $project = $cell['state_en'] ?? null;
    $icon = $cell['icon'] ?? ($project !== null ? \App\Support\ProjectStatus::icon($project) : ['ok' => 'check', 'danger' => 'clock', 'wait' => 'clock', 'warn' => 'warning'][$cell['tone'] ?? ''] ?? null);
    $tone = ($project !== null ? \App\Support\ProjectStatus::tone($project) : null) ?? $cell['tone'] ?? null;
    $tone = $tone === 'brand' ? 'info' : ($tone ?? ['check' => 'ok', 'clock' => 'wait', 'calendar' => 'wait', 'sync' => 'review', 'pause' => 'warn', 'warning' => 'warn', 'x' => 'danger',
        'flag' => 'info', 'printer' => 'info', 'truck' => 'accepted', 'return' => 'withdrawn', 'pencil' => 'draft', 'copy' => 'review'][$icon] ?? 'draft');
@endphp
<span class="hc-l-state is-chip hc-tone-{{ $tone }}" @if($project) data-state="{{ $project }}" @endif>@if($icon)<x-hc.icon :name="$icon" :size="16"/>@endif<span>{{ $cell['text'] }}</span></span>
