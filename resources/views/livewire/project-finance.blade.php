@php
    $en = app()->getLocale() === 'en';
    $name = fn ($row) => $row ? ($en && ($row->name_en ?? null) ? $row->name_en : $row->name_ar) : __('hc.not_set');
    $status = \App\Support\ProjectStatus::class;
    $current = $panel['current'];
    $loan = $panel['loan'];
    $model = $panel['model'];
    $manage = $panel['canManage'];
    $money = fn ($v) => $v === null || $v === '' ? '—' : number_format((float) $v, str_contains((string) $v, '.') ? 2 : 0);
    $today = now()->toDateString();
@endphp
<div class="hc-grid hc-finance">
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @error('version')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if(! $manage)<x-hc.alert type="info">{{ __('finance.read_only') }}</x-hc.alert>@endif
    @if($panel['visitNoticesMissing'])<x-hc.alert type="warning">{{ __('finance.visit_notices_missing') }}</x-hc.alert>@endif
    @foreach($panel['completionNotes'] as $note)<x-hc.alert type="warning">{{ __('finance.completion.'.$note) }}</x-hc.alert>@endforeach

    @php
        $cur = $loan->currency ?? '';
        $rate = $model ? \App\Services\Finance\Money::canonical($loan->rate) : null;
        $allCount = $model ? ($model['summary']['all_count'] ?? null) : null;
        $pct = ($model && ! \App\Services\Finance\Money::isZero($model['values']['returned'])) ? min(100, max(0, round((float) $model['summary']['paid_amount'] / (float) $model['values']['returned'] * 100, 1))) : 0;
        $groups = $panel['groups']->where('donor_id', $panel['project']->donor_id);
    @endphp

    {{-- Header: state and donor, read-only (the donor is chosen when the project is accepted) --}}
    <div class="hc-fin-head">
        <div class="hc-fin-head-item"><span>{{ __('finance.state') }}</span>
            @if($current)<x-hc.badge :tone="$status::tone($current->state_en)" :icon="$status::icon($current->state_en)">{{ $en && $current->state_en ? $current->state_en : $current->state_ar }}</x-hc.badge>@else<strong class="muted">{{ __('hc.not_set') }}</strong>@endif
        </div>
        <div class="hc-fin-head-item"><span>{{ __('finance.donor.donor') }}</span><strong>{{ $name($panel['donor']) }}</strong></div>
        @if(! $manage || ! $panel['funded'])
            <div class="hc-fin-head-item"><span>{{ __('finance.donor.group') }}</span><strong>{{ $panel['group'] ? $name($panel['group']) : __('finance.donor.no_group') }}</strong></div>
        @endif
    </div>

    {{-- Summary --}}
    @if($model)
    <div class="hc-card"><div class="hc-card-body">
        <h2 class="hc-fin-title">{{ __('finance.loan.summary') }}</h2>
        <div class="hc-fin-totals">
            <x-hc.stat :label="__('finance.loan.amount')" :value="$money($model['values']['amount']).' '.$cur" :note="$model['opposite'] !== null ? __('finance.loan.opposite', ['currency' => $cur === 'USD' ? 'SYP' : 'USD']).': '.$money($model['opposite']) : null"/>
            <x-hc.stat :label="__('finance.loan.returned_amount')" :value="$money($model['values']['returned']).' '.$cur" :note="$rate !== null ? __('finance.loan.rate_note', ['rate' => $rate]) : null"/>
            <x-hc.stat :label="__('finance.loan.paid')" :value="$money($model['summary']['paid_amount']).' '.$cur" :note="__('finance.loan.paid_count').': '.$model['summary']['paid_count']"/>
            <x-hc.stat :label="__('finance.loan.remaining')" :value="$money($model['summary']['remaining_clamped']).' '.$cur" :note="$model['summary']['near_end'] ? __('finance.loan.near_end') : ($model['summary']['remaining_count'] !== null ? __('finance.loan.remaining_count').': '.$model['summary']['remaining_count'] : null)"/>
        </div>
        <div class="hc-fin-progress">
            <div><span>{{ __('finance.loan.progress') }}</span><span class="num">{{ $pct }}%@if($allCount !== null) · {{ __('finance.loan.progress_of', ['paid' => $model['summary']['paid_count'], 'all' => (int) round((float) $allCount)]) }}@endif</span></div>
            <div class="hc-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}"><span style="width: {{ $pct }}%"></span></div>
        </div>
    </div></div>
    @endif

    {{-- Loan: one card, one save --}}
    <x-hc.card :title="__('finance.loan.title')">
        @error('loan')<x-hc.alert type="danger" style="margin-block-end:12px">{{ $message }}</x-hc.alert>@enderror
        @if($manage)
            @if(! $loan)<p class="muted" style="margin-block-end:12px">{{ __('finance.loan.none_yet') }}</p>@endif
            @if($panel['ineligible'] && ! $loan)
                <x-hc.alert type="warning">{{ __('finance.errors.ineligible_'.$panel['ineligible']) }}</x-hc.alert>
            @else
            <form wire:submit="saveLoan" class="hc-fin-sections">
                @if($panel['funded'])
                <fieldset class="hc-fin-sec">
                    <legend>{{ __('finance.loan.sec_donor') }}</legend>
                    <div class="hc-fin-grid">
                        <x-hc.field :label="__('finance.donor.group')" for="fin-group" :error="$errors->first('loanForm.donor_group_id') ?: $errors->first('donorForm.group_id')" :hint="__('finance.donor.group_hint')">
                            <select class="hc-select" id="fin-group" wire:model="donorForm.group_id">
                                <option value="">{{ __('finance.donor.no_group') }}</option>
                                @foreach($groups as $g)<option value="{{ $g->id }}">{{ $name($g) }}</option>@endforeach
                            </select>
                        </x-hc.field>
                    </div>
                </fieldset>
                @endif
                <fieldset class="hc-fin-sec">
                    <legend>{{ __('finance.loan.sec_amount') }}</legend>
                    <div class="hc-fin-grid">
                        <x-hc.field :label="__('finance.loan.currency')" for="fin-currency" :error="$errors->first('loanForm.currency')" required>
                            <select class="hc-select" id="fin-currency" wire:model="loanForm.currency">
                                @foreach(\App\Services\Finance\FinanceService::CURRENCIES as $c)<option value="{{ $c }}">{{ __('finance.currencies.'.$c) }}</option>@endforeach
                            </select>
                        </x-hc.field>
                        <x-hc.field :label="__('finance.loan.amount')" for="fin-amount" :error="$errors->first('loanForm.amount')" required>
                            <input class="hc-input num ltr" inputmode="decimal" id="fin-amount" wire:model="loanForm.amount" autocomplete="off">
                        </x-hc.field>
                        <x-hc.field :label="__('finance.loan.exchange_rate')" for="fin-rate" :error="$errors->first('loanForm.exchange_rate')">
                            <input class="hc-input num ltr" inputmode="decimal" id="fin-rate" wire:model="loanForm.exchange_rate" autocomplete="off">
                        </x-hc.field>
                    </div>
                </fieldset>
                <fieldset class="hc-fin-sec">
                    <legend>{{ __('finance.loan.sec_repay') }}</legend>
                    <div class="hc-fin-grid">
                        <x-hc.field :label="__('finance.loan.returned_amount')" for="fin-returned" :error="$errors->first('loanForm.returned_amount')">
                            <input class="hc-input num ltr" inputmode="decimal" id="fin-returned" wire:model="loanForm.returned_amount" autocomplete="off">
                        </x-hc.field>
                        <x-hc.field :label="__('finance.loan.installment_amount')" for="fin-payment" :error="$errors->first('loanForm.installment_amount')">
                            <input class="hc-input num ltr" inputmode="decimal" id="fin-payment" wire:model="loanForm.installment_amount" autocomplete="off">
                        </x-hc.field>
                        @if($loan)
                        <div class="hc-field"><span class="hc-label">{{ __('finance.loan.auto') }}</span>
                            <div class="hc-fin-auto num">{{ __('finance.loan.auto_value', ['count' => \App\Services\Finance\Money::canonical($loan->installments_count) ?? '—', 'rate' => \App\Services\Finance\Money::canonical($loan->rate) ?? '—']) }}</div>
                        </div>
                        @endif
                    </div>
                    <p class="hc-hint" style="margin:8px 0 0">{{ __('finance.loan.derived') }}</p>
                </fieldset>
                <fieldset class="hc-fin-sec">
                    <legend>{{ __('finance.loan.sec_docs') }}</legend>
                    <div class="hc-fin-grid">
                        <x-hc.field :label="__('finance.loan.taken_on')" for="fin-date" :error="$errors->first('loanForm.taken_on')" required>
                            <input class="hc-input num ltr" type="date" id="fin-date" wire:model="loanForm.taken_on">
                        </x-hc.field>
                        <x-hc.field :label="__('finance.loan.receipt_number')" for="fin-receipt" :error="$errors->first('loanForm.receipt_number')">
                            <input class="hc-input ltr" id="fin-receipt" wire:model="loanForm.receipt_number" maxlength="50" autocomplete="off">
                        </x-hc.field>
                        <x-hc.field class="hc-fin-wide" :label="__('finance.loan.note')" for="fin-note" :error="$errors->first('loanForm.note')">
                            <textarea class="hc-textarea" id="fin-note" wire:model="loanForm.note" rows="2"></textarea>
                        </x-hc.field>
                    </div>
                </fieldset>
                <div class="hc-fin-actions">
                    <x-hc.button type="submit" icon="check" wire:loading.attr="disabled" wire:target="saveLoan">{{ __('finance.loan.save') }}</x-hc.button>
                    @if($loan && $panel['canDeleteLoan'])
                        <x-hc.button variant="ghost" icon="x" wire:click="deleteLoan" wire:confirm="{{ __('finance.loan.delete_confirm') }}" wire:loading.attr="disabled" wire:target="deleteLoan"
                            :disabled="$panel['installments']->contains(fn ($r) => $r->is_paid)">{{ __('finance.loan.delete') }}</x-hc.button>
                    @endif
                </div>
                @if($loan && $panel['canDeleteLoan'])<p class="hc-hint" style="margin:0">{{ __('finance.loan.delete_hint') }}</p>@endif
                <p class="hc-hint" style="margin:0">{{ __('finance.donor.rules') }}</p>
            </form>
            @endif
        @elseif($loan)
            <dl class="hc-dl">
                <div><dt>{{ __('finance.loan.taken_on') }}</dt><dd class="num">{{ \App\Services\Finance\Fields::day($loan->taken_on) ?: '—' }}</dd></div>
                <div><dt>{{ __('finance.loan.returned_amount') }}</dt><dd class="num">{{ $money($model['values']['returned']) }}</dd></div>
                <div><dt>{{ __('finance.loan.installment_amount') }}</dt><dd class="num">{{ $money($model['values']['payment']) }}</dd></div>
                <div><dt>{{ __('finance.loan.count') }}</dt><dd class="num">{{ \App\Services\Finance\Money::canonical($loan->installments_count) ?? '—' }}</dd></div>
                <div><dt>{{ __('finance.loan.receipt_number') }}</dt><dd class="ltr">{{ $loan->receipt_number ?: '—' }}</dd></div>
                @if($loan->note)<div><dt>{{ __('finance.loan.note') }}</dt><dd>{{ $loan->note }}</dd></div>@endif
            </dl>
        @else
            <p class="muted">{{ __('finance.loan.none') }}</p>
        @endif
    </x-hc.card>

    {{-- Instalments --}}
    @if($loan)
    <x-hc.card :title="__('finance.installments.title')" :flush="true" id="installments">
        @if($manage && $rows === [])
            <x-hc.section :title="__('finance.installments.generate')" :open="true" style="margin:12px 16px">
                <form wire:submit="generateSchedule" class="hc-fin-grid">
                    <x-hc.field :label="__('finance.installments.generate_count')" for="gen-count" :error="$errors->first('generate.count')">
                        <input class="hc-input num ltr" inputmode="numeric" id="gen-count" wire:model="generate.count" autocomplete="off">
                    </x-hc.field>
                    <x-hc.field :label="__('finance.installments.generate_first')" for="gen-first" :error="$errors->first('generate.first_due')">
                        <input class="hc-input num ltr" type="date" id="gen-first" wire:model="generate.first_due">
                    </x-hc.field>
                    <p class="hc-hint hc-fin-wide" style="margin:0">{{ __('finance.installments.generate_hint') }}</p>
                    <div class="hc-fin-wide"><x-hc.button type="submit" variant="secondary" icon="calendar" wire:loading.attr="disabled" wire:target="generateSchedule">{{ __('finance.installments.generate_button') }}</x-hc.button></div>
                </form>
            </x-hc.section>
        @elseif($manage)
            <div class="hc-fin-tools">
                <x-hc.button variant="secondary" size="sm" icon="coins" wire:click="startTool('advance')">{{ __('finance.installments.tool_advance') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" icon="sync" wire:click="startTool('rebuild')">{{ __('finance.installments.tool_rebuild') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" icon="plus" wire:click="startTool('append')">{{ __('finance.installments.tool_append') }}</x-hc.button>
            </div>
            @if($tool['kind'] !== '')
            <div class="hc-fin-panel">
                <h3>{{ __('finance.installments.tool_'.$tool['kind']) }}</h3>
                <p class="hc-hint" style="margin:0 0 10px">{{ __('finance.installments.tool_'.$tool['kind'].'_hint') }}</p>
                <div class="hc-fin-grid">
                    @if($tool['kind'] !== 'advance')
                    <x-hc.field :label="__('finance.installments.generate_count')" for="tool-count" :error="$errors->first('generate.count')">
                        <input class="hc-input num ltr" inputmode="numeric" id="tool-count" wire:model="tool.count" autocomplete="off">
                    </x-hc.field>
                    @endif
                    <x-hc.field :label="$tool['kind'] === 'advance' ? __('finance.installments.advance_amount') : __('finance.loan.installment_amount')" for="tool-amount">
                        <input class="hc-input num ltr" inputmode="decimal" id="tool-amount" wire:model="tool.amount" autocomplete="off">
                    </x-hc.field>
                    <x-hc.field :label="$tool['kind'] === 'advance' ? __('finance.installments.received') : __('finance.installments.generate_first')" for="tool-date" :error="$errors->first('generate.first_due')">
                        <input class="hc-input num ltr" type="date" id="tool-date" wire:model="tool.date">
                    </x-hc.field>
                </div>
                @if($tool['kind'] === 'rebuild' && $preview !== [])
                    <div class="hc-fin-preview">
                        <p>{{ __('finance.installments.preview_summary', ['remaining' => $money($preview['remaining']).' '.$cur, 'old' => $preview['replaces'], 'new' => count($preview['rows'])]) }}</p>
                        <ul>@foreach($preview['rows'] as $p)<li class="num"><span>{{ $p['due_on'] }}</span><strong>{{ $money($p['amount']) }}</strong></li>@endforeach</ul>
                    </div>
                @endif
                <div class="hc-fin-actions" style="border:0;padding-block-start:10px">
                    @if($tool['kind'] === 'rebuild')<x-hc.button variant="secondary" icon="eye" wire:click="previewTool" wire:loading.attr="disabled" wire:target="previewTool">{{ __('finance.installments.preview') }}</x-hc.button>@endif
                    <x-hc.button icon="check" wire:click="runTool" wire:loading.attr="disabled" wire:target="runTool" :disabled="$tool['kind'] === 'rebuild' && $preview === []">{{ __('finance.installments.confirm') }}</x-hc.button>
                    <x-hc.button variant="ghost" wire:click="stopTool">{{ __('finance.installments.abort') }}</x-hc.button>
                </div>
            </div>
            @endif
        @endif
        @error('rows')<x-hc.alert type="danger" style="margin:12px 16px">{{ $message }}</x-hc.alert>@enderror
        @if($rows === [])
            <x-hc.empty :title="__('finance.installments.none')" icon="calendar">{{ $manage ? __('finance.installments.generate_hint') : '' }}</x-hc.empty>
        @else
        <div class="hc-table-wrap">
            <table class="hc-table stack hc-fin-rows">
                <thead><tr><th class="num">{{ __('finance.installments.number') }}</th><th>{{ __('finance.installments.due') }}</th><th class="num">{{ __('finance.installments.amount') }}</th><th>{{ __('finance.installments.status') }}</th><th>{{ __('finance.installments.received') }}</th><th>{{ __('finance.installments.note') }}</th>@if($manage)<th></th>@endif</tr></thead>
                <tbody>
                @php($n = 0)
                @foreach($rows as $i => $row)
                    @php($adj = $row['adjustment'] ?? null)
                    @php($adj === null && $n++)
                    @php($late = $adj === null && ! $row['is_paid'] && $row['due_on'] !== '' && $row['due_on'] < $today)
                    <tr wire:key="row-{{ $row['id'] ?? 'new-'.$i }}" @class(['hc-fin-adjusted' => $adj !== null])>
                        <td data-label="{{ __('finance.installments.number') }}" class="num">{{ $adj === null ? $n : '—' }}@if($row['id'] === null) <span class="muted">· {{ __('finance.installments.unsaved') }}</span>@endif
                            @if(($row['kind'] ?? null) === 'makeup')<x-hc.badge tone="info">{{ __('finance.installments.kind_makeup') }}</x-hc.badge>@elseif(($row['kind'] ?? null) === 'split')<x-hc.badge tone="info">{{ __('finance.installments.kind_split') }}</x-hc.badge>@endif
                        </td>
                        @if($manage && $adj === null)
                            <td data-label="{{ __('finance.installments.due') }}"><input class="hc-input num ltr" type="date" wire:model="rows.{{ $i }}.due_on" aria-label="{{ __('finance.installments.due') }} {{ $n }}">@if(($row['original_due_on'] ?? '') !== '')<p class="hc-hint" style="margin:2px 0 0">{{ __('finance.installments.postponed_from', ['date' => $row['original_due_on']]) }}</p>@endif @error('rows.'.$i.'.due_on')<p class="hc-error">{{ $message }}</p>@enderror</td>
                            <td data-label="{{ __('finance.installments.amount') }}"><input class="hc-input num ltr" inputmode="decimal" wire:model="rows.{{ $i }}.amount" aria-label="{{ __('finance.installments.amount') }} {{ $n }}">@error('rows.'.$i.'.amount')<p class="hc-error">{{ $message }}</p>@enderror</td>
                            <td data-label="{{ __('finance.installments.status') }}"><label class="hc-check"><input type="checkbox" wire:model="rows.{{ $i }}.is_paid"> {{ __('finance.installments.paid') }}</label>@if($late) <x-hc.badge tone="danger">{{ __('finance.installments.overdue') }}</x-hc.badge>@endif</td>
                            <td data-label="{{ __('finance.installments.received') }}"><input class="hc-input num ltr" type="date" wire:model="rows.{{ $i }}.received_on" aria-label="{{ __('finance.installments.received') }} {{ $n }}">@error('rows.'.$i.'.received_on')<p class="hc-error">{{ $message }}</p>@enderror</td>
                            <td data-label="{{ __('finance.installments.note') }}"><input class="hc-input" wire:model="rows.{{ $i }}.note" aria-label="{{ __('finance.installments.note') }} {{ $n }}"></td>
                            <td class="full">
                                @if($row['id'] === null)
                                    <x-hc.button variant="ghost" size="sm" icon="x" wire:click="removeRow({{ $i }})" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('finance.installments.remove') }}</x-hc.button>
                                @elseif(! $row['is_paid'] && ! ($panel['installments']->firstWhere('id', $row['id'])?->is_paid))
                                    <details class="hc-fin-menu"><summary>{{ __('finance.installments.actions') }}</summary>
                                        <div>
                                            <button type="button" wire:click="startAction({{ $row['id'] }}, 'postpone')">{{ __('finance.installments.act_postpone') }}</button>
                                            @if($panel['canWaive'])<button type="button" wire:click="startAction({{ $row['id'] }}, 'waive')">{{ __('finance.installments.act_waive') }}</button>@endif
                                            <button type="button" wire:click="startAction({{ $row['id'] }}, 'cancel')">{{ __('finance.installments.act_cancel') }}</button>
                                            <button type="button" wire:click="startAction({{ $row['id'] }}, 'split')">{{ __('finance.installments.act_split') }}</button>
                                            <button type="button" class="danger" wire:click="deleteInstallment({{ $row['id'] }})" wire:confirm="{{ __('finance.installments.delete_confirm') }}">{{ __('finance.installments.delete') }}</button>
                                        </div>
                                    </details>
                                @endif
                            </td>
                        @else
                            <td data-label="{{ __('finance.installments.due') }}" class="num">{{ $row['due_on'] ?: '—' }}@if(($row['original_due_on'] ?? '') !== '')<p class="hc-hint" style="margin:2px 0 0">{{ __('finance.installments.postponed_from', ['date' => $row['original_due_on']]) }}</p>@endif</td>
                            <td data-label="{{ __('finance.installments.amount') }}" class="num"><span @class(['hc-fin-struck' => $adj !== null])>{{ $money($row['amount']) }}</span></td>
                            <td data-label="{{ __('finance.installments.status') }}">@if($adj === 'waived')<x-hc.badge tone="info">{{ __('finance.installments.waived') }}</x-hc.badge>@elseif($adj === 'canceled')<x-hc.badge>{{ __('finance.installments.canceled') }}</x-hc.badge>@elseif($row['is_paid'])<x-hc.badge tone="ok">{{ __('finance.installments.paid') }}</x-hc.badge>@elseif($late)<x-hc.badge tone="danger">{{ __('finance.installments.overdue') }}</x-hc.badge>@else<x-hc.badge>{{ __('finance.installments.not_paid') }}</x-hc.badge>@endif</td>
                            <td data-label="{{ __('finance.installments.received') }}" class="num">{{ $row['received_on'] ?: '—' }}</td>
                            <td data-label="{{ __('finance.installments.note') }}">{{ $row['note'] ?: '—' }}</td>
                            @if($manage)<td class="full"></td>@endif
                        @endif
                    </tr>
                    @if($manage && $act['id'] === ($row['id'] ?? -1) && $act['kind'] !== '')
                    <tr class="hc-fin-actrow" wire:key="act-{{ $row['id'] }}"><td colspan="7">
                        <div class="hc-fin-panel" style="margin:0">
                            <h3>{{ __('finance.installments.act_'.$act['kind']) }} · #{{ $n }}</h3>
                            @if($act['kind'] === 'postpone')
                                <div class="hc-fin-grid">
                                    <x-hc.field :label="__('finance.installments.new_date')" for="act-date"><input class="hc-input num ltr" type="date" id="act-date" wire:model="act.date"></x-hc.field>
                                    <label class="hc-check"><input type="checkbox" wire:model="act.shift"> {{ __('finance.installments.shift') }}</label>
                                </div>
                            @elseif($act['kind'] === 'waive')
                                <p class="hc-hint" style="margin:0 0 8px">{{ __('finance.installments.waive_hint') }}</p>
                                <x-hc.field :label="__('finance.installments.note')" for="act-note"><input class="hc-input" id="act-note" wire:model="act.note"></x-hc.field>
                            @elseif($act['kind'] === 'cancel')
                                <label class="hc-check"><input type="checkbox" wire:model="act.compensate"> {{ __('finance.installments.compensate') }}</label>
                            @else
                                <div class="hc-fin-grid">
                                    <x-hc.field :label="__('finance.installments.split_amount')" for="act-amount"><input class="hc-input num ltr" inputmode="decimal" id="act-amount" wire:model="act.amount" autocomplete="off"></x-hc.field>
                                    <x-hc.field :label="__('finance.installments.received')" for="act-rdate"><input class="hc-input num ltr" type="date" id="act-rdate" wire:model="act.date"></x-hc.field>
                                </div>
                                <p class="hc-hint" style="margin:8px 0 0">{{ __('finance.installments.split_hint') }}</p>
                            @endif
                            <div class="hc-fin-actions" style="border:0;padding-block-start:10px">
                                <x-hc.button icon="check" wire:click="runAction" wire:loading.attr="disabled" wire:target="runAction">{{ __('finance.installments.confirm') }}</x-hc.button>
                                <x-hc.button variant="ghost" wire:click="stopAction">{{ __('finance.installments.abort') }}</x-hc.button>
                            </div>
                        </div>
                    </td></tr>
                    @endif
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
        @if($manage)
            <div style="display:flex;gap:8px;flex-wrap:wrap;padding:12px 16px">
                <x-hc.button variant="secondary" icon="plus" wire:click="addRow">{{ __('finance.installments.add') }}</x-hc.button>
                <x-hc.button icon="check" wire:click="savePayments" wire:loading.attr="disabled" wire:target="savePayments">{{ __('finance.installments.save') }}</x-hc.button>
            </div>
            <p class="hc-hint" style="margin:0;padding:0 16px 16px">{{ __('finance.installments.hint') }}</p>
        @endif
    </x-hc.card>
    @endif
</div>
