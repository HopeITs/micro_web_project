@php
    $L = fn ($key) => __('field.meeting.'.$key);
    $totals = $report['totals'];
    $totalRows = [[
        'meetings' => number_format($totals->meetings),
        'invited' => number_format($totals->invited),
        'attending' => number_format($totals->attending),
        'absent' => number_format($totals->absent),
    ]];
    $careerRows = $report['perCareer']->map(fn ($row) => [
        'name' => $row->label, 'meetings' => number_format($row->meetings), 'attending' => number_format($row->attending),
    ])->all();
    $includeInterests = ($question === null || ($question['metric'] ?? null) === 'participants') && $report['interests'] !== [];
@endphp
<x-paper.document :title="$title" :back="$back" :print-label="$L('pdf_save')">
    <x-slot:styles>
        <style>
            .pm-report-scope { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 2mm 6mm; margin: 3mm 0 5mm; }
            .pm-report-scope div { padding: 1mm 0; border-bottom: 1px solid var(--grey); overflow-wrap: anywhere; }
            .pm-report-scope dt { font-weight: 700; }
            .pm-report-scope dd { margin: 0; }
            .pm-report-question { margin-block: 4mm; }
            .pm-report-question + .pm-report-question { margin-block-start: 8mm; }
            .pm-report-question h2 { margin: 0 0 1.5mm; font-size: 11pt; break-after: avoid; }
            .pm-report-question figure { margin: 1.5mm 0 2.5mm; break-inside: avoid; }
            .pm-report-question svg { display: block; width: 100%; height: auto; }
            .pm-report-question figcaption { margin-block-end: 1mm; font-weight: 700; }
            .pm-report-empty { padding: 2mm 0; color: var(--hint); }
            .pm-report-meeting { margin: 3mm 0; }
            .pm-report-meeting h3 { margin: 0 0 1mm; color: var(--hint); font-size: 9pt; break-after: avoid; }
            .pm-report-meeting .pm-report-text { white-space: pre-wrap; overflow-wrap: anywhere; margin: 1mm 0; }
        </style>
    </x-slot:styles>

    <x-paper.page :contact-footer="false">
        <h1 class="p-title">{{ $title }}</h1>
        <div class="bar">{{ $L('pdf_scope') }}</div>
        <dl class="pm-report-scope">
            @foreach($scope as $label => $value)
                <div><dt>{{ $label }}</dt><dd><bdi>{{ $value }}</bdi></dd></div>
            @endforeach
        </dl>
        <div class="bar">{{ $L('pdf_overview') }}</div>
        <x-paper.grid :columns="['meetings' => $L('stat_meeting_count'), 'invited' => $L('invited'), 'attending' => $L('attendance'), 'absent' => $L('absent')]"
            :rows="$totalRows" :min="0"/>
        @if($question)
            @include($question['kind'] === 'chart' ? 'papers.partials.meeting-statistics-question' : 'papers.partials.meeting-statistics-written', ['entry' => $question])
        @elseif($careerRows !== [])
            <div class="bar">{{ $L('per_career') }}</div>
            <x-paper.grid :columns="['name' => [$L('career'), 60], 'meetings' => [$L('stat_meeting_count'), 20], 'attending' => [$L('stat_total_attendance'), 20]]"
                :rows="$careerRows" :min="0"/>
        @else
            <p class="pm-report-empty">{{ $L('report_none') }}</p>
        @endif
    </x-paper.page>

    @if($question === null && $totals->meetings > 0)
        @foreach($sections as $section)
            <x-paper.page :contact-footer="false">
                <div class="bar">{{ $section['label'] }}</div>
                @foreach($section['blocks'] as $block)
                    @include($block['kind'] === 'chart' ? 'papers.partials.meeting-statistics-question' : 'papers.partials.meeting-statistics-written', ['entry' => $block])
                @endforeach
            </x-paper.page>
        @endforeach
    @endif

    @if($includeInterests)
        <x-paper.page :contact-footer="false">
            <div class="bar">{{ $L('pdf_participant_details') }}</div>
            @foreach($report['interests'] as $interest)
                <div class="q">{{ $interest->number }}. {{ $interest->label }}</div>
                <x-paper.grid :columns="['name' => [$L('name'), 31], 'speciality' => [$L('speciality'), 26], 'project' => [$L('project'), 13], 'city' => [__('staff.tasks.city'), 14], 'date' => [$L('date'), 16]]"
                    :rows="array_map(fn ($person) => (array) $person, $interest->people)" :min="0"/>
            @endforeach
        </x-paper.page>
    @endif
</x-paper.document>
