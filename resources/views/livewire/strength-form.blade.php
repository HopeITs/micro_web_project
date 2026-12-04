<div x-data x-on:form-errors.window="$nextTick(() => document.querySelector('.hc-error')?.scrollIntoView({block: 'center', behavior: 'smooth'}))">
    @php
        $S = \App\Services\Strength\StrengthScoring::class;
        $steps = \App\Livewire\StrengthForm::STEPS;
        $f = $form;
        $filled = collect($choices)->keys()->contains(fn ($k) => ($f[$k] ?? '') !== '');
        $cur = ($f['currency'] ?? 'USD') ?: 'USD';
        $money = fn ($v) => $v === null ? '—' : "\u{2066}".number_format((float) $v, 0).' '.($cur === 'USD' ? '$' : $cur)."\u{2069}";
        $tone = ['excellent' => 'ok', 'good' => 'ok', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'];
        $simple = ($f['profession_type'] ?? '') === config('strength.simple_type');
    @endphp
    <style>
        .st-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; align-items: start; }
        @media (min-width: 960px) { .st-layout { grid-template-columns: minmax(0, 1fr) 340px; } .st-side { position: sticky; top: 16px; } }
        .st-steps { display: flex; flex-wrap: wrap; gap: 6px; margin-block-end: 16px; }
        .st-q { border: 1px solid var(--line); border-radius: var(--radius); padding: 12px 16px; margin-block-end: 12px; }
        .st-q .hc-choice { margin-block-start: 8px; }
        .st-amounts { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
        .st-ring { font-size: 2.2rem; font-weight: 700; line-height: 1; }
        .st-bar { height: 8px; border-radius: 4px; background: var(--line); overflow: hidden; }
        .st-bar > span { display: block; height: 100%; background: var(--brand); }
        .st-nav { display: flex; gap: 8px; flex-wrap: wrap; justify-content: space-between; margin-block-start: 16px; }
        .st-axes { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .st-axes td { padding: 4px 0; border-block-end: 1px solid var(--line); }
        .st-axes td:last-child { text-align: end; white-space: nowrap; font-variant-numeric: tabular-nums; }
    </style>

    <div class="hc-card" style="margin-block-end:16px">
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px 16px;margin:0">
            @foreach(['owner' => 'owner', 'trade' => 'trade', 'number' => 'number', 'neighbourhood' => 'neighbourhood', 'subtype' => 'subtype'] as $key => $label)
                <div><dt class="hc-hint" style="margin:0">{{ __('strength.header.'.$label) }}</dt><dd style="margin:0;font-weight:600">{{ $header[$key] !== '' ? $header[$key] : '—' }}</dd></div>
            @endforeach
        </dl>
    </div>

    @if($message !== '')<x-hc.alert type="success" style="margin-block-end:16px">{{ $message }}</x-hc.alert>@endif
    @if($errors->has('form.lock_version'))
        <x-hc.alert type="danger" style="margin-block-end:16px">{{ $errors->first('form.lock_version') }}
            <button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" wire:click="reload" style="margin-inline-start:8px">{{ __('strength.ui.reload') }}</button>
        </x-hc.alert>
    @elseif($errors->any())
        <x-hc.alert type="danger" style="margin-block-end:16px">{{ __('applications.errors.fix', ['count' => count($errors->all())]) }}</x-hc.alert>
    @endif
    @unless($editable)<x-hc.alert type="info" style="margin-block-end:16px">{{ __('strength.ui.read_only') }}</x-hc.alert>@endunless
    @if($editable && ! $exists)<x-hc.alert type="info" style="margin-block-end:16px">{{ __('strength.ui.suggested') }}</x-hc.alert>@endif

    <div class="st-layout">
        <form wire:submit="save">
            <nav class="st-steps" aria-label="{{ __('strength.ui.steps') }}">
                @foreach($steps as $n => $fields)
                    <button type="button" wire:click="go({{ $n }})" class="hc-btn hc-btn-sm {{ $step === $n ? 'hc-btn-primary' : 'hc-btn-secondary' }}" @if($step === $n) aria-current="step" @endif>
                        {{ $n }} · {{ __('strength.steps.'.$n) }}@if(collect($fields)->contains(fn ($k) => $errors->has('form.'.$k))) <x-hc.icon name="warning" :size="14"/>@endif
                    </button>
                @endforeach
            </nav>

            <fieldset @disabled(! $editable) style="border:0;padding:0;margin:0;min-width:0">
            <x-hc.section :title="$step.' · '.__('strength.steps.'.$step)" :step="$step" wire:key="st-step-{{ $step }}">
                @foreach($steps[$step] as $field)
                    @if(isset($choices[$field]))
                        <div class="st-q" wire:key="q-{{ $field }}">
                            <span class="hc-label" style="margin:0">{{ __('strength.fields.'.$field) }}</span>
                            <div class="hc-choice" role="radiogroup" aria-label="{{ __('strength.fields.'.$field) }}">
                                @foreach($choices[$field] as $value)
                                    <label><input type="radio" value="{{ $value }}" wire:model.live="form.{{ $field }}">{{ __('strength.options.'.($field === 'profession_type' ? 'profession' : $field).'.'.$value) }}</label>
                                @endforeach
                            </div>
                            @if($field === 'profession_type' && $simple)<p class="hc-hint" style="margin-block:8px 0">{{ __('strength.ui.simple_note', ['simple' => config('strength.experience.max_simple'), 'bonus' => config('strength.simple_bonus_marks')]) }}</p>@endif
                            @if($errors->has('form.'.$field))<p class="hc-error" role="alert">{{ $errors->first('form.'.$field) }}</p>@endif
                        </div>
                    @endif
                @endforeach

                @if($step === 2)
                    <div class="st-amounts">
                        <x-hc.field :label="__('strength.fields.currency')" for="st-currency" :error="$errors->first('form.currency')" required>
                            <select class="hc-select" id="st-currency" wire:model.live="form.currency">
                                @foreach(\App\Services\Finance\FinanceService::CURRENCIES as $c)<option value="{{ $c }}">{{ __('finance.currencies.'.$c) }}</option>@endforeach
                            </select>
                        </x-hc.field>
                        @if($cur !== 'USD')
                            <x-hc.field :label="__('strength.fields.exchange_rate', ['currency' => $cur])" for="st-rate" :error="$errors->first('form.exchange_rate')" :hint="__('strength.ui.rate_hint', ['currency' => $cur])" required>
                                <input class="hc-input num ltr" inputmode="decimal" id="st-rate" wire:model.live.debounce.500ms="form.exchange_rate" autocomplete="off">
                            </x-hc.field>
                        @endif
                        @foreach(\App\Models\ProjectStrengthAssessment::AMOUNTS as $field)
                            @continue($field === 'debt_amount')
                            <x-hc.field :label="__('strength.fields.'.$field)" :for="'st-'.$field" :error="$errors->first('form.'.$field)" required>
                                <input class="hc-input num ltr" inputmode="decimal" id="st-{{ $field }}" wire:model.live.debounce.500ms="form.{{ $field }}" autocomplete="off">
                            </x-hc.field>
                        @endforeach
                    </div>
                    @if($result)
                        <div class="hc-card" style="margin-block-start:12px">
                            <strong>{{ __('strength.ui.live_summary') }}</strong>
                            <div class="st-amounts" style="margin-block-start:8px">
                                <x-hc.stat :label="__('strength.summary.annual_revenue')" :value="$money($result['financials']['annualRevenue'])"/>
                                <x-hc.stat :label="__('strength.summary.annual_expenses')" :value="$money($result['financials']['annualExpenses'])"/>
                                <x-hc.stat :label="__('strength.summary.net_annual_profit')" :value="$money($result['financials']['netAnnualProfit'])"/>
                                <x-hc.stat :label="__('strength.summary.payback')" :value="$result['financials']['paybackMonths'] === null ? __('strength.summary.never') : $S::fixed((float) $result['financials']['paybackMonths'], 1).' '.__('strength.summary.months')"/>
                            </div>
                            @if(($result['financials']['breakEvenMonthly'] ?? 0) > 0)
                                <p class="hc-hint" style="margin-block:8px 0 0">{{ __('strength.summary.break_even', ['monthly' => $money($result['financials']['breakEvenMonthly']), 'ratio' => $S::fixed((float) ($result['financials']['breakEvenRatio'] ?? 0), 2)]) }}</p>
                            @endif
                        </div>
                    @endif
                @endif

                @if($step === 3 && ($f['place_status'] ?? '') === 'rent' && $result)
                    <p class="hc-hint">{{ __('strength.summary.rent_burden', ['pct' => $S::fixed(((float) ($result['financials']['rentBurden'] ?? 0)) * 100, 1)]) }}</p>
                @endif

                @if($step === 5 && ($f['debt'] ?? '') !== '')
                    <x-hc.field :label="__('strength.fields.debt_amount')" for="st-debt_amount" :error="$errors->first('form.debt_amount')" :required="$f['debt'] === 'needs'">
                        <input class="hc-input num ltr" inputmode="decimal" id="st-debt_amount" wire:model.live.debounce.500ms="form.debt_amount" autocomplete="off" @disabled($f['debt'] === 'no_need')>
                    </x-hc.field>
                    @if($result && ($result['financials']['debtToProfit'] ?? 0) > 0)
                        <p class="hc-hint">{{ __('strength.summary.debt_years', ['years' => $S::fixed((float) $result['financials']['debtToProfit'], 2)]) }}</p>
                    @endif
                @endif
            </x-hc.section>
            </fieldset>

            <div class="st-nav">
                <div style="display:flex;gap:8px">
                    @if($step > 1)<button type="button" class="hc-btn hc-btn-secondary" wire:click="go({{ $step - 1 }})">{{ __('strength.ui.previous') }}</button>@endif
                    @if($step < count($steps))<button type="button" class="hc-btn hc-btn-secondary" wire:click="go({{ $step + 1 }})">{{ __('strength.ui.next') }}</button>@endif
                </div>
                @if($editable)
                    <button type="submit" class="hc-btn hc-btn-primary" wire:loading.attr="disabled" wire:target="save">{{ __('strength.ui.save') }}</button>
                @endif
            </div>
        </form>

        <aside class="st-side hc-card" aria-live="polite" aria-label="{{ __('strength.ui.live_score') }}">
            <strong>{{ __('strength.ui.live_score') }}</strong>
            @if(! $filled)
                <p class="hc-hint">{{ __('strength.ui.nothing_yet') }}</p>
            @elseif($result === null)
                <p class="hc-hint">{{ __('strength.errors.rate') }}</p>
            @else
                <div style="display:flex;align-items:center;gap:12px;margin-block:8px">
                    <span class="st-ring">{{ $S::fixed((float) $result['total'], 1) }}<small style="font-size:1rem"> / 100</small></span>
                    <x-hc.badge :tone="$tone[$result['status']] ?? null">{{ __('strength.status.'.$result['status']) }}</x-hc.badge>
                </div>
                <div class="st-bar" role="presentation"><span style="width:{{ max(0, min(100, $result['total'])) }}%"></span></div>
                @if($result['status'] === 'rejected')
                    <p class="hc-error" style="margin-block-start:8px"><strong>{{ __('strength.report.risks') }}</strong></p>
                    <ul style="margin:0;padding-inline-start:18px">@foreach($result['reject_reasons'] as $r)<li>{{ $S::render($r) }}</li>@endforeach</ul>
                @endif
                <table class="st-axes" style="margin-block-start:12px">
                    @foreach($result['axes'] as $axis)
                        <tr><td>{{ __('strength.axes.'.$axis['key']) }}</td><td>{{ $S::fixed((float) $axis['score'], 1) }} / {{ $S::fixed((float) $axis['max'], 1) }}</td></tr>
                    @endforeach
                </table>
                <p class="hc-hint" style="margin-block:8px 0 0">{{ __('strength.report.similar') }}: {{ trans_choice('strength.report.similar_count', $similar, ['count' => $similar]) }}</p>
                @if($exists)
                    <p style="margin-block:12px 0 0;display:flex;gap:8px;flex-wrap:wrap">
                        <a class="hc-btn hc-btn-secondary hc-btn-sm" href="{{ route('strength.print', ['locale' => app()->getLocale(), 'project' => $projectId]) }}">{{ __('strength.ui.print') }}</a>
                        <a class="hc-btn hc-btn-ghost hc-btn-sm" href="{{ route('strength.appendix', ['locale' => app()->getLocale(), 'project' => $projectId]) }}">{{ __('strength.ui.appendix') }}</a>
                    </p>
                @endif
            @endif
        </aside>
    </div>
</div>
