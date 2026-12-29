{{--
    The only place of the project file with amounts paid, left and overdue; the amounts come from
    ProjectWorkspace::loan(): everyone who sees the project is told the loan amount, the rest needs finance.manage in the city (MoneyAccess).
--}}
@php
    $loan = $page['loan'];
    $amount = fn (float $n) => $loan['currency'] === 'SYP' ? __('desk.what.syp', ['amount' => number_format($n)]) : \App\Support\ProjectWorkspace::money($n, $loan['currency']);
    $financePage = $page['finance'] ? route('finance.show', ['locale' => app()->getLocale(), 'project' => $project->id]) : null;
    $day = fn (string $day) => "\u{2066}".$day."\u{2069}";
@endphp
<section class="hc-card hc-pf-card hc-pf-loan" aria-labelledby="pf-loan-title" @if(! $financePage && $page['money']) id="installments" @endif>
    <h2 id="pf-loan-title">{{ __('hc.loan') }}</h2>
    @if($loan)
        <dl class="hc-pf-amounts">
            <div><dt>{{ __('hc.amount') }}</dt><dd class="num">{{ $amount($loan['amount']) }}</dd></div>
            @if($loan['paid'] !== null)
            <div><dt>{{ __('hc.paid') }}</dt><dd class="num">{{ $amount($loan['paid']) }}</dd></div>
            <div><dt>{{ __('project_file.loan.left') }}</dt><dd class="num">{{ $loan['left'] === null ? __('hc.not_set') : $amount($loan['left']) }}</dd>
                @if($loan['return'] !== null)<dd class="hc-pf-of">{{ __('project_file.loan.of', ['amount' => $amount($loan['return'])]) }}</dd>@endif</div>
            @endif
            @if($loan['overdue'] > 0)<div class="hc-pf-late"><dt>{{ __('project_file.loan.overdue_amount') }}</dt><dd class="num"><x-hc.icon name="warning" :size="17"/>{{ $amount($loan['overdueAmount']) }}</dd></div>@endif
        </dl>
        @if($loan['percent'] !== null)<div class="hc-progress" role="img" aria-label="{{ __('project_page.tile.paid', ['percent' => $loan['percent']]) }}"><span style="width: {{ $loan['percent'] }}%"></span></div>@endif
    @endif
    <div class="hc-pf-loan-foot">
        @if(! $loan)<p class="muted">{{ __('hc.no_loan') }}</p>
        @elseif($loan['overdue'] > 0)<p class="hc-pf-late" data-attention="overdue">{{ trans_choice('project_file.loan.overdue', $loan['overdue'], ['count' => $loan['overdue'], 'day' => $day($loan['overdueSince'])]) }}</p>
        @elseif($loan['nextDue'])<p>{{ __('project_file.loan.next', ['day' => $day($loan['nextDue'])]) }}</p>@endif
        @if($financePage)
        <div class="hc-pf-loan-actions">
            @if($loan && $page['pays'] && collect($loan['rows'])->contains('paid', false))<x-hc.button variant="secondary" :href="$financePage.'#installments'">{{ __('desk.do.payment') }}</x-hc.button>
            @elseif(! $loan && $page['lends'])<x-hc.button variant="secondary" :href="$financePage">{{ __('desk.do.loan') }}</x-hc.button>@endif
            @if($loan)<a class="hc-pf-link" href="{{ $financePage }}">{{ __('project_file.loan.all') }}</a>@endif
        </div>
        @endif
    </div>
    {{-- Without the finance page this is the only place of the instalments. --}}
    @if(! $financePage && $loan && $loan['rows'] !== [])
    <details class="hc-pj-more">
        <summary>{{ __('project_page.show_installments', ['count' => count($loan['rows'])]) }}<x-hc.icon name="chevron" :size="16"/></summary>
        <div class="hc-table-wrap"><table class="hc-table" data-smart="off">
            <thead><tr><th>#</th><th>{{ __('hc.due_on') }}</th><th class="num">{{ __('hc.amount') }}</th><th>{{ __('hc.state') }}</th></tr></thead>
            <tbody>@foreach($loan['rows'] as $i => $row)
                <tr><td class="num">{{ $i + 1 }}</td><td class="num">{{ $row['due'] ?? __('hc.not_set') }}</td><td class="num">{{ number_format($row['amount']) }}</td>
                    <td>@if($row['paid'])<x-hc.badge tone="ok">{{ __('hc.paid') }}</x-hc.badge>@elseif($row['late'])<x-hc.badge tone="danger">{{ __('hc.unpaid') }}</x-hc.badge>@else<x-hc.badge>{{ __('hc.unpaid') }}</x-hc.badge>@endif</td></tr>
            @endforeach</tbody>
        </table></div>
    </details>
    @endif
</section>
