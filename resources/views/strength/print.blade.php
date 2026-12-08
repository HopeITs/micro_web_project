@php
    $S = \App\Services\Strength\StrengthScoring::class;
    $L = fn ($key, $params = []) => __('strength.report.'.$key, $params);
    $f = $result['financials'];
    $cur = $currency === 'USD' ? '$' : $currency;
    $money = fn ($v) => $v === null ? '—' : "\u{2066}".number_format((float) $v, 0).' '.$cur."\u{2069}";
    $date = \Illuminate\Support\Carbon::parse($row->updated_at, 'UTC')->setTimezone(\App\Services\Staff\AuditLogService::TIMEZONE)->format('d/m/Y');
    $back = route('strength.show', ['locale' => app()->getLocale(), 'project' => $project->id]);
    $title = $L('title').' · '.$header['number'];
    $risk = $result['status'] === 'rejected';
@endphp
<x-paper.document :title="$title" :back="$back">
<style>
    .st-score { display: flex; align-items: center; justify-content: center; gap: 6mm; border: 1px solid var(--line); border-radius: 2mm; padding: 2mm; margin: 2mm 0; }
    .st-score .n { font-size: 22pt; font-weight: 700; color: var(--red); }
    .st-score .s { background: var(--bar); color: #fff; border-radius: 4mm; padding: .6mm 4mm; font-weight: 700; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .st-fin { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1.5mm; margin: 2mm 0; }
    .st-fin div { border: 1px solid var(--line); padding: 1mm 2mm; break-inside: avoid; }
    .st-fin small { display: block; color: var(--hint); font-size: 7pt; }
    .st-fin b { font-size: 10pt; }
    table.g td.reason { text-align: start; }
    .st-risk { border: 2px solid var(--red); padding: 1.5mm 3mm; margin: 2mm 0; break-inside: avoid; }
    .st-risk b { color: var(--red); }
    .st-list { margin: 1mm 0; padding-inline-start: 5mm; break-inside: avoid; }
    .st-foot { display: flex; justify-content: space-between; gap: 6mm; font-size: 8pt; margin-top: 3mm; }
    /* X9.4 print check: the rows are a little lower than on the other papers and the signatures stay with the "prepared by" line,
       so a full report fits one A4 sheet and the signatures never land alone on a second one. */
    table.g.st-axes td { height: 5mm; padding-block: .3mm; }
    .st-end { break-inside: avoid; }
    .st-end .sigs { margin-top: 4mm; }
    .st-end .sigs div { padding-bottom: 6mm; }
    .np a { color: var(--red); }
    @media print { .np { display: none; } }
</style>
<x-paper.page :city="$header['city_code']">
    <div class="p-title">{{ $L('title') }}</div>
    <div class="row" style="--c:3">
        <x-paper.field :label="$L('number')" :value="$header['number']"/>
        <x-paper.field :label="$L('owner')" :value="$header['owner']"/>
        <x-paper.field :label="$L('date')" :value="$date"/>
    </div>
    <div class="row" style="--c:3">
        <x-paper.field :label="$L('trade')" :value="$header['trade']"/>
        <x-paper.field :label="$L('neighbourhood')" :value="$header['neighbourhood']"/>
        <x-paper.field :label="$L('subtype')" :value="$header['subtype']"/>
    </div>

    <div class="st-score"><span class="n">{{ $S::fixed((float) $result['total'], 1) }} / 100</span><span class="s">{{ __('strength.status.'.$result['status']) }}</span></div>

    <div class="bar">{{ $L('financials') }}</div>
    <div class="st-fin">
        <div><small>{{ __('strength.summary.annual_revenue') }}</small><b>{{ $money($f['annualRevenue']) }}</b></div>
        <div><small>{{ __('strength.fields.setup_cost') }}</small><b>{{ $money($row->setup_cost) }}</b></div>
        <div><small>{{ __('strength.summary.net_annual_profit') }}</small><b>{{ $money($f['netAnnualProfit']) }}</b></div>
        <div><small>{{ $L('margin') }}</small><b>{{ $f['profitMargin'] === null ? '—' : $S::fixed($f['profitMargin'] * 100, 1).'%' }}</b></div>
        <div><small>{{ $L('break_even') }}</small><b>{{ $money($f['breakEvenMonthly']) }}</b></div>
        <div><small>{{ __('strength.summary.payback') }}</small><b>{{ $f['paybackMonths'] === null ? __('strength.summary.never') : $S::fixed($f['paybackMonths'], 1).' '.__('strength.summary.months') }}</b></div>
    </div>

    @if($risk)
        <div class="st-risk"><b>{{ $L('risks') }}</b><ul class="st-list">@foreach($result['reject_reasons'] as $r)<li>{{ $S::display($r) }}</li>@endforeach</ul></div>
    @endif

    <div class="bar">{{ $L('axes') }}</div>
    <table class="g st-axes">
        <thead><tr><th style="width:28%">{{ $L('axis') }}</th><th style="width:14%">{{ $L('mark') }}</th><th>{{ $L('reason') }}</th></tr></thead>
        <tbody>
        @foreach($result['axes'] as $axis)
            <tr><td>{{ __('strength.axes.'.$axis['key']) }}</td><td>{{ $S::fixed((float) $axis['score'], 1) }} / {{ $S::fixed((float) $axis['max'], 1) }}</td><td class="reason">{{ $S::display($axis['reason']) }}</td></tr>
        @endforeach
            <tr><td><b>{{ $L('total') }}</b></td><td><b>{{ $S::fixed((float) $result['total'], 1) }} / 100</b></td><td class="reason"><b>{{ $L('overall') }}: {{ __('strength.status.'.$result['status']) }}</b></td></tr>
        </tbody>
    </table>

    @if($result['recommendations'] !== [])
        <div class="bar">{{ $L('recommendations') }}</div>
        <ul class="st-list">@foreach($result['recommendations'] as $r)<li>{{ $S::display($r) }}</li>@endforeach</ul>
    @endif

    <div class="st-risk" style="border-width:1px;text-align:center"><span>{{ $L('similar') }}: </span><b>{{ trans_choice('strength.report.similar_count', $similar, ['count' => $similar]) }}</b></div>

    <div class="st-end">
    <div class="st-foot">
        <span>{{ $L('prepared_by') }}: <b>{{ $createdBy !== '' ? $createdBy : '—' }}</b></span>
        @if($updatedBy !== '' && $updatedBy !== $createdBy)<span>{{ $L('updated_by') }}: <b>{{ $updatedBy }}</b></span>@endif
        <span>{{ $L('date') }}: <b>{{ $date }}</b></span>
    </div>
    <div class="sigs" style="--c:2"><div>{{ $L('manager') }}</div><div>{{ $L('signature') }}</div></div>
    </div>
    <p class="np" style="text-align:center;margin-top:3mm"><a href="{{ route('strength.appendix', ['locale' => app()->getLocale(), 'project' => $project->id]) }}">{{ $L('appendix_link') }}</a></p>
</x-paper.page>
</x-paper.document>
