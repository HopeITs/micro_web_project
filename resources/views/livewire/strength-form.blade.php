{{--
    X9.3 the strength assessment in the look of X17.5: its five steps as a list with one open at a time, the live score and one save bar.
    Fields, order and rules are those of StrengthService. An account that may not write reads every value as text.
--}}
<div x-data="formPage()" class="fm-form st-page">
    @php
        $S = \App\Services\Strength\StrengthScoring::class;
        $steps = \App\Livewire\StrengthForm::STEPS;
        $locale = app()->getLocale();
        $f = $form;
        $filled = collect($choices)->keys()->contains(fn ($k) => ($f[$k] ?? '') !== '');
        $cur = ($f['currency'] ?? 'USD') ?: 'USD';
        $money = fn ($v) => $v === null ? '—' : "\u{2066}".number_format((float) $v, 0).' '.($cur === 'USD' ? '$' : $cur)."\u{2069}";
        $simple = ($f['profession_type'] ?? '') === config('strength.simple_type');
        $complete = $progress['missing'] === 0;
        $icon = ['excellent' => 'check', 'good' => 'check', 'fair' => 'info', 'weak' => 'warning', 'rejected' => 'warning'];
        $option = fn (string $field, $value) => __('strength.options.'.($field === 'profession_type' ? 'profession' : $field).'.'.$value);
        $list = [];
        foreach ($steps as $n => $fields) {
            $missing = [];
            foreach ($fields as $field) {
                $needed = match ($field) { 'exchange_rate' => $cur !== 'USD', 'debt_amount' => ($f['debt'] ?? '') === 'needs', default => true };
                if ($needed && trim((string) ($f[$field] ?? '')) === '') {
                    $missing[] = __('strength.fields.'.$field, ['currency' => $cur]);
                }
            }
            $list[] = ['key' => (string) $n, 'anchor' => 'step-'.$n, 'title' => __('strength.steps.'.$n), 'filled' => $progress['steps'][$n]['filled'], 'total' => $progress['steps'][$n]['total'],
                'missing' => $editable ? $missing : [], 'errors' => collect($fields)->filter(fn ($k) => $errors->has('form.'.$k))->count()];
        }
    @endphp

    <x-form.head :title="__('strength.title')" :project="$projectId">
        <x-slot:facts>
            {{-- The shared fact line (never the national number or the mobile). --}}
            @foreach(['trade', 'neighbourhood', 'subtype'] as $key)
                <li><span class="fm-of">{{ __('strength.header.'.$key) }}:</span> {{ $header[$key] !== '' ? $header[$key] : '—' }}</li>
            @endforeach
        </x-slot:facts>
        @if($exists)
            <a class="hc-btn hc-btn-secondary" href="{{ route('strength.print', ['locale' => $locale, 'project' => $projectId]) }}" target="_blank" rel="noopener"><x-hc.icon name="printer" :size="18"/>{{ __('strength.ui.print') }}</a>
            <a class="hc-btn hc-btn-ghost" href="{{ route('strength.appendix', ['locale' => $locale, 'project' => $projectId]) }}"><x-hc.icon name="info" :size="18"/>{{ __('strength.ui.appendix') }}</a>
        @endif
    </x-form.head>

    @if($errors->has('form.lock_version'))
        <x-hc.alert type="danger">{{ $errors->first('form.lock_version') }}
            <x-hc.button variant="secondary" size="sm" wire:click="reload" style="margin-inline-start:8px">{{ __('strength.ui.reload') }}</x-hc.button>
        </x-hc.alert>
    @endif
    @unless($editable)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('strength.ui.read_only') }}</p>@endunless
    @if($editable && ! $exists)<p class="fm-note"><x-hc.icon name="info" :size="17"/> {{ __('strength.ui.suggested') }}</p>@endif

    <div class="fm-body">
    <div class="st-side">
        <x-form.steps :steps="$list" :label="__('strength.ui.steps')"/>
        <section class="hc-card st-score" aria-live="polite" aria-label="{{ __('strength.ui.live_score') }}">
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
                        <span class="st-state is-{{ $result['status'] }}"><x-hc.icon :name="$icon[$result['status']] ?? 'info'" :size="16"/>{{ __('strength.status.'.$result['status']) }}</span>
                    @else
                        <span class="st-state">{{ __('strength.ui.provisional') }}</span>
                    @endif
                </div>
                <div class="hc-progress st-meter is-{{ $complete ? ['excellent' => 'ok', 'rejected' => 'danger'][$result['status']] ?? 'plain' : 'provisional' }}" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $total }}" aria-label="{{ __('strength.ui.meter', ['score' => $total]) }}">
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
    </div>

    <form wire:submit="save" class="fm-main">
        @if($errors->any() && ! $errors->has('form.lock_version'))<x-form.errors :count="count($errors->all())"/>@endif
        @foreach($steps as $n => $fields)
        <x-form.section :id="'step-'.$n" :title="__('strength.steps.'.$n)" :first="$loop->first" wire:key="st-step-{{ $n }}">
            <div>
            @foreach($fields as $field)
                @continue(! isset($choices[$field]))
                <fieldset class="fm-q fm-ques" wire:key="q-{{ $field }}" @if($errors->has('form.'.$field)) aria-describedby="st-{{ $field }}-error" @endif>
                    <legend class="fm-q-label">{{ __('strength.fields.'.$field) }}@if($editable)<span class="req" aria-hidden="true">*</span>@endif</legend>
                    @if($editable)
                        <div class="hc-choice st-choice">
                            @foreach($choices[$field] as $value)
                                <label><input type="radio" name="st-{{ $field }}" value="{{ $value }}" wire:model.live="form.{{ $field }}">{{ $option($field, $value) }}</label>
                            @endforeach
                        </div>
                    @else
                        <span class="fm-value">{{ ($f[$field] ?? '') !== '' ? $option($field, $f[$field]) : '—' }}</span>
                    @endif
                    @if($field === 'profession_type' && $simple)<p class="hc-hint">{{ __('strength.ui.simple_note', ['simple' => config('strength.experience.max_simple'), 'bonus' => config('strength.simple_bonus_marks')]) }}</p>@endif
                    @if($errors->has('form.'.$field))<p class="hc-error" id="st-{{ $field }}-error" role="alert">{{ $errors->first('form.'.$field) }}</p>@endif
                    @if($field === 'place_status' && ($f['place_status'] ?? '') === 'rent' && $result)
                        <p class="hc-hint">{{ __('strength.summary.rent_burden', ['pct' => $S::fixed(((float) ($result['financials']['rentBurden'] ?? 0)) * 100, 1)]) }}</p>
                    @endif
                </fieldset>
            @endforeach
            </div>

            @if($n === 2)
                <div class="fm-grid">
                    <x-form.field :label="__('strength.fields.currency')" for="st-currency" size="s" :error="$errors->first('form.currency')" required :read="! $editable" :value="__('finance.currencies.'.$cur)">
                        <select class="hc-select" id="st-currency" wire:model.live="form.currency">
                            @foreach(\App\Services\Finance\FinanceService::CURRENCIES as $c)<option value="{{ $c }}">{{ __('finance.currencies.'.$c) }}</option>@endforeach
                        </select>
                    </x-form.field>
                    @if($cur !== 'USD')
                        <x-form.field :label="__('strength.fields.exchange_rate', ['currency' => $cur])" for="st-rate" size="s" :error="$errors->first('form.exchange_rate')" :hint="__('strength.ui.rate_hint', ['currency' => $cur])" required :read="! $editable" :value="$f['exchange_rate'] ?? ''">
                            <input class="hc-input num ltr" inputmode="decimal" id="st-rate" wire:model.live.debounce.500ms="form.exchange_rate" autocomplete="off">
                        </x-form.field>
                    @endif
                    @foreach(\App\Models\ProjectStrengthAssessment::AMOUNTS as $field)
                        @continue($field === 'debt_amount')
                        <x-form.field :label="__('strength.fields.'.$field)" :for="'st-'.$field" size="s" :error="$errors->first('form.'.$field)" required :read="! $editable" :value="$f[$field] ?? ''">
                            <input class="hc-input num ltr" inputmode="decimal" id="st-{{ $field }}" wire:model.live.debounce.500ms="form.{{ $field }}" autocomplete="off">
                        </x-form.field>
                    @endforeach
                </div>
                @if($result)
                    <h3>{{ __('strength.ui.live_summary') }}</h3>
                    <dl class="fm-figures">
                        <div><dt>{{ __('strength.summary.annual_revenue') }}</dt><dd class="num">{{ $money($result['financials']['annualRevenue']) }}</dd></div>
                        <div><dt>{{ __('strength.summary.annual_expenses') }}</dt><dd class="num">{{ $money($result['financials']['annualExpenses']) }}</dd></div>
                        <div><dt>{{ __('strength.summary.net_annual_profit') }}</dt><dd class="num">{{ $money($result['financials']['netAnnualProfit']) }}</dd></div>
                        <div><dt>{{ __('strength.summary.payback') }}</dt><dd class="num">{{ $result['financials']['paybackMonths'] === null ? __('strength.summary.never') : $S::fixed((float) $result['financials']['paybackMonths'], 1).' '.__('strength.summary.months') }}</dd></div>
                    </dl>
                    @if(($result['financials']['breakEvenMonthly'] ?? 0) > 0)
                        <p class="hc-hint">{{ __('strength.summary.break_even', ['monthly' => $money($result['financials']['breakEvenMonthly']), 'ratio' => $S::fixed((float) ($result['financials']['breakEvenRatio'] ?? 0), 2)]) }}</p>
                    @endif
                @endif
            @endif

            @if($n === 5 && ($f['debt'] ?? '') !== '')
                <div class="fm-grid">
                    <x-form.field :label="__('strength.fields.debt_amount')" for="st-debt_amount" size="m" :error="$errors->first('form.debt_amount')" :required="$f['debt'] === 'needs'" :read="! $editable" :value="$f['debt_amount'] ?? ''"
                        :hint="$result && ($result['financials']['debtToProfit'] ?? 0) > 0 ? __('strength.summary.debt_years', ['years' => $S::fixed((float) $result['financials']['debtToProfit'], 2)]) : null">
                        <input class="hc-input num ltr" inputmode="decimal" id="st-debt_amount" wire:model.live.debounce.500ms="form.debt_amount" autocomplete="off" @disabled($f['debt'] === 'no_need')>
                    </x-form.field>
                </div>
            @endif
        </x-form.section>
        @endforeach
        <x-form.pager/>

        @if($editable || $canDelete)
        <x-form.bar>
            <x-slot:state>@if($message !== '')<x-hc.icon name="check" :size="16"/>{{ $message }}@elseif($exists){{ __('forms.page.saved') }}@endif</x-slot:state>
            @if($canDelete)
                <x-slot:more>
                    <x-hc.button variant="ghost" class="fm-danger" wire:click="delete" wire:confirm="{{ __('strength.ui.delete_confirm') }}" wire:loading.attr="disabled" wire:target="delete" data-delete>{{ __('strength.ui.delete') }}</x-hc.button>
                </x-slot:more>
            @endif
            @if($editable)
                <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save"><span wire:loading.remove wire:target="save">{{ __('strength.ui.save') }}</span><span wire:loading wire:target="save">{{ __('people.saving') }}</span></x-hc.button>
            @endif
        </x-form.bar>
        @endif
    </form>
    </div>
</div>
