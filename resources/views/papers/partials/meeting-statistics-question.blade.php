@php
    $chart = $entry;
    $L = fn ($key) => __('field.meeting.'.$key);
    $columns = ['label' => [$L('option'), $chart['shareLabel'] ? 60 : 78], 'count' => [$chart['countLabel'], $chart['shareLabel'] ? 18 : 22]];
    if ($chart['shareLabel']) {
        $columns['share'] = [$chart['shareLabel'], 22];
    }
@endphp
<section class="pm-report-question">
    <h2>{{ $chart['title'] }}</h2>
    @if($chart['svg'] !== '')
        <figure>
            @if($chart['showTop'])<figcaption>{{ $L('pdf_top_options') }}</figcaption>@endif
            {!! $chart['svg'] !!}
        </figure>
        <x-paper.grid :columns="$columns" :rows="$chart['rows']" :min="0"
            :fmt="['count' => fn ($row) => number_format($row['count']), 'share' => fn ($row) => $row['share'] === null ? '' : number_format($row['share'], 2).'%']"/>
    @else
        <p class="pm-report-empty">{{ $L('chart_no_answers') }}</p>
    @endif

    @if($chart['details']->isNotEmpty())
        <div class="q">{{ $L('details') }}</div>
        <x-paper.grid :columns="['label' => [$L('option'), 32], 'detail' => [$L('details'), 68]]"
            :rows="$chart['details']->map(fn ($row) => (array) $row)->all()" :min="0"/>
    @endif
</section>
