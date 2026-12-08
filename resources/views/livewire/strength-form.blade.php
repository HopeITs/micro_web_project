<div class="st-page" x-data x-on:form-errors.window="$nextTick(() => document.querySelector('.hc-error')?.scrollIntoView({block: 'center', behavior: 'smooth'}))">
    @php
        $S = \App\Services\Strength\StrengthScoring::class;
        $steps = \App\Livewire\StrengthForm::STEPS;
        $locale = app()->getLocale();
        $f = $form;
        $filled = collect($choices)->keys()->contains(fn ($k) => ($f[$k] ?? '') !== '');
        $cur = ($f['currency'] ?? 'USD') ?: 'USD';
        $money = fn ($v) => $v === null ? '—' : "\u{2066}".number_format((float) $v, 0).' '.($cur === 'USD' ? '$' : $cur)."\u{2069}";
        // The same tones as the strength list.
        $tone = ['excellent' => 'ok', 'good' => 'info', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'];
        $simple = ($f['profession_type'] ?? '') === config('strength.simple_type');
        $complete = $progress['missing'] === 0;
        $stepErrors = fn (int $n) => collect($steps[$n])->contains(fn ($k) => $errors->has('form.'.$k));
    @endphp

    {{-- X9.11: the site's page head; once saved, the report and the appendix are its action buttons. --}}
    <div class="hc-page-head">
        <div><h1>{{ __('strength.title') }}</h1><p>{{ __('strength.intro') }}</p></div>
        @if($exists)
            <div class="st-head-actions">
                <x-hc.button variant="secondary" icon="printer" :href="route('strength.print', ['locale' => $locale, 'project' => $projectId])" target="_blank" rel="noopener">{{ __('strength.ui.print') }}</x-hc.button>
                <x-hc.button variant="ghost" icon="info" :href="route('strength.appendix', ['locale' => $locale, 'project' => $projectId])">{{ __('strength.ui.appendix') }}</x-hc.button>
            </div>
        @endif
    </div>

    {{-- The project in one card: the shared fact grid (never the national number or the mobile). --}}
    <x-hc.card>
        <dl class="hc-dl">
            <div><dt>{{ __('strength.header.number') }}</dt><dd><span class="ltr num">{{ $header['number'] }}</span></dd></div>
            @foreach(['owner', 'trade', 'neighbourhood', 'subtype'] as $key)
                <div><dt>{{ __('strength.header.'.$key) }}</dt><dd>@if($header[$key] !== ''){{ $header[$key] }}@else<span class="muted">—</span>@endif</dd></div>
            @endforeach
        </dl>
    </x-hc.card>

    @if($message !== '')<x-hc.alert type="success">{{ $message }}</x-hc.alert>@endif
    @if($errors->has('form.lock_version'))
        <x-hc.alert type="danger">{{ $errors->first('form.lock_version') }}
            <x-hc.button variant="secondary" size="sm" wire:click="reload" style="margin-inline-start:8px">{{ __('strength.ui.reload') }}</x-hc.button>
        </x-hc.alert>
    @elseif($errors->any())
        <x-hc.alert type="danger">{{ __('applications.errors.fix', ['count' => count($errors->all())]) }}</x-hc.alert>
    @endif
    @unless($editable)<x-hc.alert type="info">{{ __('strength.ui.read_only') }}</x-hc.alert>@endunless
    @if($editable && ! $exists)<x-hc.alert type="info">{{ __('strength.ui.suggested') }}</x-hc.alert>@endif

    {{-- The guided form of X7 T2: the steps and the live score beside the form on a desktop; on phones and tablets the steps are one row under the header and the score follows the form. --}}
    <div class="hc-guided">
        <aside class="hc-guided-rail" aria-label="{{ __('strength.ui.steps') }}">
            <p class="hc-guided-head">{{ __('strength.ui.steps') }}</p>
            <ol class="hc-guided-steps">
                @foreach($steps as $n => $fields)
                    @php($p = $progress['steps'][$n])
                    <li wire:key="st-nav-{{ $n }}">
                        <button type="button" wire:click="go({{ $n }})" data-step="{{ $n }}" @if($step === $n) aria-current="step" @endif
                            @class(['hc-guided-step', 'has-error' => $stepErrors($n), 'is-done' => ! $stepErrors($n) && $p['filled'] === $p['total']])>
                            <span class="n num">{{ $n }}</span><span class="t">{{ __('strength.steps.'.$n) }}</span>
                            <span class="c num" title="{{ __('strength.ui.step_count', $p) }}">{{ $p['filled'] }}/{{ $p['total'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ol>

            <section class="hc-guided-review st-score" aria-live="polite" aria-label="{{ __('strength.ui.live_score') }}">
                <h2>{{ __('strength.ui.live_score') }}</h2>
                @if(! $filled)
                    <p class="muted">{{ __('strength.ui.nothing_yet') }}</p>
                @elseif($result === null)
                    <p class="muted">{{ __('strength.errors.rate') }}</p>
                @else
                    @php($total = $S::fixed((float) $result['total'], 1))
                    <div @class(['st-total', 'is-provisional' => ! $complete])>
                        <strong>{{ $total }}</strong><span class="of">/ 100</span>
                        @if($complete)
                            <x-hc.badge :tone="$tone[$result['status']] ?? null">{{ __('strength.status.'.$result['status']) }}</x-hc.badge>
                        @else
                            <x-hc.badge>{{ __('strength.ui.provisional') }}</x-hc.badge>
                        @endif
                    </div>
                    <div class="hc-progress st-meter is-{{ $complete ? ($tone[$result['status']] ?? 'ok') : 'provisional' }}" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $total }}" aria-label="{{ __('strength.ui.meter', ['score' => $total]) }}">
                        <span style="width: {{ max(0, min(100, (float) $result['total'])) }}%"></span>
                    </div>
                    @if(! $complete)
                        <p class="st-pending">{{ __('strength.ui.pending') }} <b>{{ trans_choice('strength.ui.pending_count', $progress['missing'], ['count' => $progress['missing']]) }}</b></p>
                    @elseif($result['status'] === 'rejected')
                        <div class="st-risks" role="note">
                            <strong>{{ __('strength.report.risks') }}</strong>
                            <ul>@foreach($result['reject_reasons'] as $r)<li>{{ $S::display($r) }}</li>@endforeach</ul>
                        </div>
                    @endif
                    <dl class="st-axes">
                        @foreach($result['axes'] as $axis)
                            @php($answered = $progress['axes'][$axis['key']] ?? true)
                            <div @class(['is-open' => ! $answered]) wire:key="st-axis-{{ $axis['key'] }}">
                                <dt>{{ __('strength.axes.'.$axis['key']) }}</dt>
                                <dd>{{ $answered ? $S::fixed((float) $axis['score'], 1) : '—' }} <small>/ {{ $S::fixed((float) $axis['max'], 1) }}</small></dd>
                            </div>
                        @endforeach
                    </dl>
                    <p class="st-similar">{{ __('strength.report.similar') }}: {{ trans_choice('strength.report.similar_count', $similar, ['count' => $similar]) }}</p>
                @endif
            </section>
        </aside>

        <form wire:submit="save" class="hc-guided-form">
            <fieldset @disabled(! $editable) style="border:0;padding:0;margin:0;min-width:0">
            <x-hc.section :title="__('strength.steps.'.$step)" :step="$step" wire:key="st-step-{{ $step }}">
                <div class="st-questions">
                @foreach($steps[$step] as $field)
                    @if(isset($choices[$field]))
                        <fieldset @class(['st-q', 'has-error' => $errors->has('form.'.$field)]) wire:key="q-{{ $field }}" @if($errors->has('form.'.$field)) aria-describedby="st-{{ $field }}-error" @endif>
                            <legend class="hc-label">{{ __('strength.fields.'.$field) }}<span class="req" aria-hidden="true">*</span></legend>
                            <div class="hc-choice st-choice">
                                @foreach($choices[$field] as $value)
                                    <label><input type="radio" name="st-{{ $field }}" value="{{ $value }}" wire:model.live="form.{{ $field }}">{{ __('strength.options.'.($field === 'profession_type' ? 'profession' : $field).'.'.$value) }}</label>
                                @endforeach
                            </div>
                            @if($field === 'profession_type' && $simple)<p class="hc-hint">{{ __('strength.ui.simple_note', ['simple' => config('strength.experience.max_simple'), 'bonus' => config('strength.simple_bonus_marks')]) }}</p>@endif
                            @if($errors->has('form.'.$field))<p class="hc-error" id="st-{{ $field }}-error" role="alert">{{ $errors->first('form.'.$field) }}</p>@endif
                            @if($field === 'place_status' && ($f['place_status'] ?? '') === 'rent' && $result)
                                <p class="hc-hint">{{ __('strength.summary.rent_burden', ['pct' => $S::fixed(((float) ($result['financials']['rentBurden'] ?? 0)) * 100, 1)]) }}</p>
                            @endif
                        </fieldset>
                    @endif
                @endforeach
                </div>

                @if($step === 2)
                    <div class="hc-form-grid">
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
                        <h3 class="st-subhead">{{ __('strength.ui.live_summary') }}</h3>
                        <div class="hc-grid hc-grid-stats hc-fin-totals">
                            <x-hc.stat :label="__('strength.summary.annual_revenue')" :value="$money($result['financials']['annualRevenue'])"/>
                            <x-hc.stat :label="__('strength.summary.annual_expenses')" :value="$money($result['financials']['annualExpenses'])"/>
                            <x-hc.stat :label="__('strength.summary.net_annual_profit')" :value="$money($result['financials']['netAnnualProfit'])"/>
                            <x-hc.stat :label="__('strength.summary.payback')" :value="$result['financials']['paybackMonths'] === null ? __('strength.summary.never') : $S::fixed((float) $result['financials']['paybackMonths'], 1).' '.__('strength.summary.months')"/>
                        </div>
                        @if(($result['financials']['breakEvenMonthly'] ?? 0) > 0)
                            <p class="hc-hint st-note">{{ __('strength.summary.break_even', ['monthly' => $money($result['financials']['breakEvenMonthly']), 'ratio' => $S::fixed((float) ($result['financials']['breakEvenRatio'] ?? 0), 2)]) }}</p>
                        @endif
                    @endif
                @endif

                @if($step === 5 && ($f['debt'] ?? '') !== '')
                    <div class="hc-form-grid" style="margin-block-start:16px">
                        <x-hc.field :label="__('strength.fields.debt_amount')" for="st-debt_amount" :error="$errors->first('form.debt_amount')" :required="$f['debt'] === 'needs'"
                            :hint="$result && ($result['financials']['debtToProfit'] ?? 0) > 0 ? __('strength.summary.debt_years', ['years' => $S::fixed((float) $result['financials']['debtToProfit'], 2)]) : null">
                            <input class="hc-input num ltr" inputmode="decimal" id="st-debt_amount" wire:model.live.debounce.500ms="form.debt_amount" autocomplete="off" @disabled($f['debt'] === 'no_need')>
                        </x-hc.field>
                    </div>
                @endif
            </x-hc.section>
            </fieldset>

            <x-hc.action-bar>
                @if($step > 1)<x-hc.button variant="secondary" wire:click="go({{ $step - 1 }})">{{ __('strength.ui.previous') }}</x-hc.button>@endif
                @if($step < count($steps))<x-hc.button variant="secondary" wire:click="go({{ $step + 1 }})">{{ __('strength.ui.next') }}</x-hc.button>@endif
                <span class="spacer"></span>
                @if($canDelete)
                    <x-hc.button variant="ghost" icon="x" wire:click="delete" wire:confirm="{{ __('strength.ui.delete_confirm') }}" wire:loading.attr="disabled" wire:target="delete" style="color:var(--danger)" data-delete>{{ __('strength.ui.delete') }}</x-hc.button>
                @endif
                @if($editable)
                    <span wire:loading wire:target="save" class="muted">{{ __('people.saving') }}</span>
                    <x-hc.button type="submit" icon="check" wire:loading.attr="disabled" wire:target="save">{{ __('strength.ui.save') }}</x-hc.button>
                @endif
            </x-hc.action-bar>
        </form>
    </div>
</div>
