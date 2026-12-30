{{-- One survey answer as text, for a person who only reads. $q the question, $state the meeting. --}}
@php
    $words = fn (array $parts) => implode(' · ', array_filter(array_map(fn ($v) => is_array($v) ? '' : trim((string) $v), $parts), fn ($v) => $v !== ''));
    $name = fn ($o) => app()->isLocale('en') && $o->name_en ? $o->name_en : $o->name_ar;
    $rows = fn (string $table, array $keys) => collect($state[$table] ?? [])->map(fn ($row) => $words(array_map(fn ($key) => $row[$key] ?? '', $keys)))->all();
    $lines = collect(match ($q->answer_type) {
        'option_number' => collect($q->options)->map(function ($o) use ($state, $name, $words) {
            $said = $words([$state['opt'][$o->id]['n'] ?? '', $state['opt'][$o->id]['text'] ?? '']);

            return $said === '' ? '' : $name($o).': '.$said;
        })->all(),
        'multi_option' => collect($q->options)->filter(fn ($o) => (bool) ($state['opt'][$o->id]['on'] ?? false))->map(fn ($o) => $words([$name($o), $state['opt'][$o->id]['text'] ?? '']))->all(),
        'text' => [(string) ($state['tx'][$q->id] ?? '')],
        'competition' => collect($levels)->keys()->map(function ($order) use ($state, $words) {
            $said = $words([$state['comp'][$order]['n'] ?? '', $state['comp'][$order]['reason'] ?? '']);

            return $said === '' ? '' : __('field.meeting.level.'.$order).': '.$said;
        })->all(),
        'season_table' => $rows('seasons', ['n', 'from', 'to', 'reason']),
        'brand_table' => [(string) ($state['brands'] ?? '')],
        'equipment_table' => $rows('equipment', ['spec', 'items']),
        'challenge_table' => $rows('challenges', ['name', 'n', 'solution']),
        'participant_table' => collect($state['part'][$q->id] ?? [])->map(fn ($row) => $words([$row['project'] ?? '', $row['name'] ?? '', $row['speciality'] ?? '']))->all(),
        default => [],
    })->filter(fn ($line) => trim((string) $line) !== '');
@endphp
<p class="fm-value" dir="auto">{{ $lines->isEmpty() ? '—' : $lines->implode("\n") }}</p>
