{{-- The attendees as a list, for a person who only reads. --}}
<ul class="fm-lines">
    @forelse($rows as $row)
        <li><span dir="auto">{{ implode(' · ', array_filter([$row['project'] ?? '', $row['name'] ?? '', $row['speciality'] ?? ''], fn ($v) => trim((string) $v) !== '')) ?: '—' }}</span></li>
    @empty
        <li>—</li>
    @endforelse
</ul>
