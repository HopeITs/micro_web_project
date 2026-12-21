@php
    $L = fn ($key) => __('field.meeting.'.$key);
    $columns = match ($entry['type']) {
        'season_table' => ['season_count' => [$L('count'), 12], 'from_period' => [$L('from'), 18],
            'to_period' => [$L('to'), 18], 'reason' => [$L('reason'), 52]],
        'brand_table' => ['brand_name' => $L('brand')],
        'equipment_table' => ['specialization' => [$L('spec'), 34], 'equipment' => [$L('items'), 66]],
        default => [],
    };
@endphp
<section class="pm-report-question">
    <h2>{{ $entry['title'] }}</h2>
    @forelse($entry['meetings'] as $meeting)
        <div class="pm-report-meeting">
            <h3><bdi>{{ $meeting['date'] }}</bdi> · {{ $meeting['city'] }}@if($meeting['careers']) · {{ $meeting['careers'] }}@endif</h3>
            @if($entry['type'] === 'text')
                @foreach($meeting['rows'] as $row)
                    <div class="pm-report-text" dir="auto">{{ $row['value_text'] }}</div>
                @endforeach
            @else
                <x-paper.grid :columns="$columns" :rows="$meeting['rows']" :min="0"/>
            @endif
        </div>
    @empty
        <p class="pm-report-empty">{{ $L('chart_no_answers') }}</p>
    @endforelse
</section>
