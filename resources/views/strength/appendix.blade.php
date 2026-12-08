@php
    // Every number below is read from config/strength.php, so the page can never differ from the engine.
    $c = config('strength');
    $A = fn ($key, $params = []) => __('strength.appendix.'.$key, $params);
    $n = fn ($x) => rtrim(rtrim(number_format((float) $x, 2, '.', ''), '0'), '.');
    $pct = fn ($x) => $n($x * 100).'%';
    $opt = fn ($group, $key) => __('strength.options.'.$group.'.'.$key);
    $mark = fn ($label, $m, $max = null) => $label.': '.$n($m).($max !== null ? ' / '.$n($max) : '');
    $axes = [];

    // 1. Experience
    $lines = [];
    foreach (array_reverse(array_keys($c['experience']['specialized'])) as $level) {
        $lines[] = $A('exp_line', ['label' => $opt('experience', $level), 'specialized' => $n($c['experience']['specialized'][$level]), 'simple' => $n($c['experience']['simple'][$level])]);
    }
    $axes[] = ['key' => 'experience', 'max' => $A('exp_weight', ['specialized' => $n($c['experience']['max_specialized']), 'simple' => $n($c['experience']['max_simple'])]), 'lines' => $lines,
        'note' => $A('simple_note', ['bonus' => $n($c['simple_bonus_marks'])])];

    // 2. Profit margin
    $lines = [$A('margin_none')];
    $prev = null;
    foreach (array_reverse($c['financial']['bands']) as [$min, $m]) {
        $lines[] = $A('margin_from', ['min' => $pct($min), 'mark' => $n($m)]);
    }
    array_splice($lines, 1, 0, [$A('margin_below', ['min' => $pct(end($c['financial']['bands'])[0]), 'mark' => $n($c['financial']['fallback'])])]);
    $axes[] = ['key' => 'financial', 'max' => $A('weight', ['max' => $n($c['financial']['max'])]), 'lines' => $lines];

    // 3. Break-even
    $lines = [$A('below_breakeven', ['mark' => $n($c['breakeven']['below_mark'])])];
    foreach (array_reverse($c['breakeven']['bands']) as $band) {
        $lines[] = $A('breakeven_'.$band['key'], ['min' => $n($band['min']), 'mark' => $n($band['mark'])]);
    }
    $lines[] = $A('no_expenses', ['mark' => $n($c['breakeven']['no_expenses_mark'])]);
    $axes[] = ['key' => 'breakeven', 'max' => $A('weight', ['max' => $n($c['breakeven']['max'])]), 'lines' => $lines];

    // 4. Payback
    $lines = [];
    foreach ($c['payback']['bands'] as $band) {
        $lines[] = $A('payback_upto', ['months' => $n($band['max_months']), 'mark' => $n($band['mark'])]);
    }
    $lines[] = $A('payback_long', ['months' => $n(end($c['payback']['bands'])['max_months']), 'mark' => $n($c['payback']['long_mark'])]);
    $lines[] = $A('payback_never');
    $axes[] = ['key' => 'payback', 'max' => $A('weight', ['max' => $n($c['payback']['max'])]), 'lines' => $lines];

    // 5. Food basket
    $lines = [];
    $upper = null;
    foreach ($c['food_basket']['bands'] as $band) {
        $lines[] = $band['split'] === null
            ? $A('basket_top', ['min' => $n($band['min']), 'mark' => $n($band['high'])])
            : $A('basket_band', ['min' => $n($band['min']), 'upto' => $n($upper), 'split' => $n($band['split']), 'high' => $n($band['high']), 'low' => $n($band['low'])]);
        $upper = $band['min'];
    }
    $lines[] = $A('basket_none');
    $axes[] = ['key' => 'food_basket_profit', 'max' => $A('basket_weight', ['max' => $n($c['food_basket']['max'])]), 'lines' => $lines, 'note' => $A('basket_note')];

    // 6. Place
    $lines = [];
    foreach ($c['place']['fixed'] as $key => $m) {
        $lines[] = $mark($opt('place_status', $key), $m);
    }
    $lines[] = $A('rent_low', ['below' => $pct($c['place']['rent_low_below']), 'mark' => $n($c['place']['rent_marks']['low'])]);
    $lines[] = $A('rent_medium', ['from' => $pct($c['place']['rent_low_below']), 'upto' => $pct($c['place']['rent_medium_up_to']), 'mark' => $n($c['place']['rent_marks']['medium'])]);
    $lines[] = $A('rent_high', ['above' => $pct($c['place']['rent_medium_up_to']), 'mark' => $n($c['place']['rent_marks']['high'])]);
    $lines[] = $A('rent_no_revenue', ['mark' => $n($c['place']['rent_no_revenue_mark'])]);
    $axes[] = ['key' => 'place', 'max' => $A('weight', ['max' => $n($c['place']['max'])]), 'lines' => $lines];

    // 7-12. Simple axes: the answers by their mark, best first.
    foreach (['market' => 'market_demand', 'dedication' => 'dedication', 'employment' => 'employment', 'marketing' => 'marketing', 'license' => 'license', 'competition' => 'competition'] as $axis => $group) {
        $marks = $c[$axis]['marks'];
        arsort($marks);
        $axes[] = ['key' => $axis, 'max' => $A('weight', ['max' => $n($c[$axis]['max'])]), 'lines' => array_map(fn ($key, $m) => $mark($opt($group, $key), $m), array_keys($marks), $marks)];
    }

    // 13. Debt
    $d = $c['debt'];
    $lines = [$mark($opt('debt', 'no_need'), $d['no_need_mark'])];
    $before = 0;
    foreach ($d['bands'] as $band) {
        $lines[] = $A('debt_upto', ['from' => $n($before), 'years' => $n($band['max_years']), 'mark' => $n($band['mark'])]);
        $before = $band['max_years'];
    }
    $lines[] = $A('debt_huge', ['years' => $n($before), 'mark' => $n($d['huge_mark'])]);
    $axes[] = ['key' => 'debt', 'max' => $A('weight', ['max' => $n($d['max'])]), 'lines' => $lines,
        'note' => $A('debt_note', ['penalty' => $n($d['capital_penalty']), 'ratio' => $pct($d['capital_ratio_limit']), 'floor' => $n($d['capital_floor'])])];

    $band = [];
    $upper = null;
    foreach ($c['status']['bands'] as [$min, $status]) {
        $band[] = ['status' => $status, 'text' => $upper === null ? $A('level_from', ['min' => $n($min)]) : $A('level_between', ['min' => $n($min), 'max' => $n($upper)])];
        $upper = $min;
    }
    $band[] = ['status' => $c['status']['fallback'], 'text' => $A('level_below', ['max' => $n($upper)])];
    $risks = ['license', 'dedication', 'experience', 'loss', 'below_breakeven'];
@endphp
<x-layouts.hc :title="$A('title')">
    {{-- X9.4 print check: on paper the appendix is an A4 sheet with the centre's letterhead, without the site's back button or notices,
         every part open, and no rule box cut between two pages. --}}
    <style>
        .st-print-head { display: none; }
        @media print {
            @page { size: A4; margin: 8mm 12mm 12mm; }
            .st-print-head { display: block; width: 100%; margin-block-end: 3mm; }
            .hc-main > .hc-alert, .st-appendix-print .hc-back-row, .hc-section > summary .chev { display: none !important; }
            .hc-section::details-content { content-visibility: visible; display: block; }
            .st-appendix-print .hc-page-head { margin-block-end: 2mm; }
            .st-appendix-print .hc-section { break-inside: auto; box-shadow: none; }
            .st-appendix-print .hc-section > summary { break-after: avoid; }
            .st-appendix-print .st-axis, .st-appendix-print .st-levels li, .st-appendix-print .st-list li { break-inside: avoid; }
            /* The dark theme would print light text on white paper: paper always takes the light tokens. */
            :root { --brand: #be1f24 !important; --brand-hover: #9c171b !important; --brand-soft: #fbe3e4 !important; --ink: #262628 !important; --ink-2: #4d4e52 !important; --muted: #6d6e71 !important; --line: #e4e4e7 !important; --line-strong: #cfcfd4 !important; --surface: #ffffff !important; --surface-2: #f7f7f8 !important; --canvas: #f2f2f4 !important; --ok: #1d7a43 !important; --ok-soft: #e5f4ea !important; --warn: #8f5b00 !important; --warn-soft: #fff3d6 !important; --info: #1f5aa6 !important; --info-soft: #e6effb !important; --danger: #b3261e !important; --danger-soft: #fde8e7 !important; color-scheme: light !important; }
        }
    </style>
    <div class="st-appendix-print">
    <img class="st-print-head" src="{{ asset('assets/brand/checklist-header.png') }}" alt="Hope Center">
    <div class="hc-back-row"><x-hc.back :to="route('strength.show', ['locale' => app()->getLocale(), 'project' => $project->id])" :label="__('hc.back_to.strength_show')"/></div>
    @php($tones = ['excellent' => 'ok', 'good' => 'info', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'])
    {{-- X9.11: the page head of the site, then the four parts as its sections (their titles already carry "First", "Second"..., so no step number). --}}
    <div class="hc-page-head"><div><h1>{{ $A('title') }}</h1><p>{{ $A('intro') }}</p></div></div>

    <div class="hc-grid">
        <x-hc.section :title="$A('s1')">
            <ul class="st-list">
                @foreach(['annual_revenue', 'monthly_expenses', 'annual_expenses', 'net_annual_profit', 'monthly_net_profit', 'margin', 'rent_burden', 'break_even', 'break_even_ratio', 'payback', 'debt_ratio'] as $key)
                    <li><strong>{{ $A('f.'.$key.'.name') }}:</strong> {{ $A('f.'.$key.'.text') }}</li>
                @endforeach
            </ul>
        </x-hc.section>

        <x-hc.section :title="$A('s2')">
            <div class="st-appendix-axes">
                @foreach($axes as $i => $axis)
                    <article class="st-axis">
                        <h3><span class="num">{{ $i + 1 }}.</span> {{ __('strength.axes.'.$axis['key']) }}</h3>
                        <p class="hc-hint">{{ $axis['max'] }}</p>
                        <ul class="st-list">@foreach($axis['lines'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                        @isset($axis['note'])<p class="st-axis-note">{{ $axis['note'] }}</p>@endisset
                    </article>
                @endforeach
            </div>
        </x-hc.section>

        <x-hc.section :title="$A('s3')">
            <p style="margin-block:0 10px">{{ $A('risk_intro') }}</p>
            <ul class="st-list">
                @foreach($risks as $key)<li>{{ $A('risk.'.$key) }}</li>@endforeach
                <li>{{ $A('risk.payback', ['months' => $n($c['reject']['payback_months'])]) }}</li>
                <li>{{ $A('risk.debt', ['years' => $n($c['reject']['debt_to_profit'])]) }}</li>
            </ul>
        </x-hc.section>

        <x-hc.section :title="$A('s4')">
            <ul class="st-levels">
                @foreach($band as $b)<li><x-hc.badge :tone="$tones[$b['status']] ?? null">{{ __('strength.status.'.$b['status']) }}</x-hc.badge><span>{{ $b['text'] }}</span></li>@endforeach
                <li><x-hc.badge tone="danger">{{ __('strength.status.rejected') }}</x-hc.badge><span>{{ $A('level_risk') }}</span></li>
            </ul>
        </x-hc.section>
    </div>
    </div>
</x-layouts.hc>
