{{--
    The finance page of a project (M4.9) as a record page of X17.5: the figures of the loan, what was agreed (its form is folded once the loan is
    recorded), then the instalments with the one save bar. A paid instalment is a line of text until "Edit"; an unpaid one is ready to fill.
    Paid, left and the instalments stay for everyone with finance.view on this page (owner's decision 8). FinanceService rechecks every write.
--}}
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
<div class="fm-form">
    <x-form.head :title="__('finance.title')" :project="$projectId">
        <x-slot:facts>
            <li>{{ __('finance.donor.donor') }}: {{ $name($panel['donor']) }}</li>
            @if($panel['group'] || ! $manage || ! $panel['funded'])<li>{{ __('finance.donor.group') }}: {{ $panel['group'] ? $name($panel['group']) : __('finance.donor.no_group') }}</li>@endif
        </x-slot:facts>
    </x-form.head>
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @error('version')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if(! $manage)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('finance.read_only') }}</p>@endif
    @if($panel['visitNoticesMissing'])<x-hc.alert type="warning">{{ __('finance.visit_notices_missing') }}</x-hc.alert>@endif
    @foreach($panel['completionNotes'] as $note)<x-hc.alert type="warning">{{ __('finance.completion.'.$note) }}</x-hc.alert>@endforeach

    @php
        $cur = $loan->currency ?? '';
        $rate = $model ? \App\Services\Finance\Money::canonical($loan->rate) : null;
        $allCount = $model ? ($model['summary']['all_count'] ?? null) : null;
        $pct = ($model && ! \App\Services\Finance\Money::isZero($model['values']['returned'])) ? min(100, max(0, round((float) $model['summary']['paid_amount'] / (float) $model['values']['returned'] * 100, 1))) : 0;
        $groups = $panel['groups']->where('donor_id', $panel['project']->donor_id);
    @endphp

    {{-- The loan: its figures, what was agreed, and the form (open until there is a loan; one save for all of it) --}}
    <section class="hc-card fm-section" aria-labelledby="fin-loan-title">
        <h2 id="fin-loan-title">{{ __('finance.loan.title') }}</h2>
        @if($model)
        <dl class="fm-figures">
            <div><dt>{{ __('finance.loan.amount') }}</dt><dd class="num"><bdi>{{ $money($model['values']['amount']).' '.$cur }}</bdi></dd>
                @if($model['opposite'] !== null)<dd class="fm-of">{{ __('finance.loan.opposite', ['currency' => $cur === 'USD' ? 'SYP' : 'USD']) }}: <bdi>{{ $money($model['opposite']) }}</bdi></dd>@endif</div>
            <div><dt>{{ __('finance.loan.returned_amount') }}</dt><dd class="num"><bdi>{{ $money($model['values']['returned']).' '.$cur }}</bdi></dd>
                @if($rate !== null)<dd class="fm-of">{{ __('finance.loan.rate_note', ['rate' => $rate]) }}</dd>@endif</div>
            <div><dt>{{ __('finance.loan.paid') }}</dt><dd class="num"><bdi>{{ $money($model['summary']['paid_amount']).' '.$cur }}</bdi></dd>
                <dd class="fm-of">{{ __('finance.loan.paid_count') }}: {{ $model['summary']['paid_count'] }}</dd></div>
            <div><dt>{{ __('finance.loan.remaining') }}</dt><dd class="num"><bdi>{{ $money($model['summary']['remaining_clamped']).' '.$cur }}</bdi></dd>
                @if($model['summary']['near_end'])<dd class="fm-of">{{ __('finance.loan.near_end') }}</dd>@elseif($model['summary']['remaining_count'] !== null)<dd class="fm-of">{{ __('finance.loan.remaining_count') }}: {{ $model['summary']['remaining_count'] }}</dd>@endif</div>
        </dl>
        <div class="fm-progress">
            <div class="hc-progress" role="progressbar" aria-label="{{ __('finance.loan.progress') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}"><span style="width: {{ $pct }}%"></span></div>
            <p><span>{{ __('finance.loan.progress') }}</span> <span class="num">{{ $pct }}%@if($allCount !== null) · {{ __('finance.loan.progress_of', ['paid' => $model['summary']['paid_count'], 'all' => (int) round((float) $allCount)]) }}@endif</span></p>
        </div>
        <dl class="fm-facts">
            <div><dt>{{ __('finance.loan.taken_on') }}</dt><dd class="num">{{ \App\Services\Finance\Fields::day($loan->taken_on) ?: '—' }}</dd></div>
            <div><dt>{{ __('finance.loan.installment_amount') }}</dt><dd class="num">{{ $money($model['values']['payment']) }}</dd></div>
            <div><dt>{{ __('finance.loan.count') }}</dt><dd class="num">{{ \App\Services\Finance\Money::canonical($loan->installments_count) ?? '—' }}</dd></div>
            <div><dt>{{ __('finance.loan.receipt_number') }}</dt><dd class="ltr">{{ $loan->receipt_number ?: '—' }}</dd></div>
            @if($loan->note)<div class="is-wide"><dt>{{ __('finance.loan.note') }}</dt><dd>{{ $loan->note }}</dd></div>@endif
        </dl>
        @endif
        @error('loan')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
        @if(! $manage)
            @if(! $loan)<p class="muted">{{ __('finance.loan.none') }}</p>@endif
        @elseif($panel['ineligible'] && ! $loan)
            <p class="muted">{{ __('finance.loan.none_yet') }}</p>
            <x-hc.alert type="warning">{{ __('finance.errors.ineligible_'.$panel['ineligible']) }}</x-hc.alert>
        @elseif(! $loan)
            <p class="muted">{{ __('finance.loan.none_yet') }}</p>
            @include('finance._loan-form')
        @else
            <x-form.fold wire:key="loan-fold" :title="__('finance.loan.edit')" data-loan-form>@include('finance._loan-form')</x-form.fold>
        @endif
    </section>

    {{-- Instalments --}}
    @if($loan)
    @php($paidRows = $panel['installments']->where('is_paid', true)->pluck('id')->map(fn ($id) => (int) $id)->all())
    <div class="fm-with-bar" id="installments" x-data="formPage()">
    <section class="hc-card fm-section" aria-labelledby="fin-rows-title">
        <h2 id="fin-rows-title">{{ __('finance.installments.title') }}@if($rows !== []) <span class="muted num">({{ count($rows) }})</span>@endif</h2>
        @if($manage && $rows === [])
            <div>
                <h3>{{ __('finance.installments.generate') }}</h3>
                <form wire:submit="generateSchedule" class="fm-grid" data-form-skip>
                    <x-form.field size="s" :label="__('finance.installments.generate_count')" for="gen-count" :error="$errors->first('generate.count')">
                        <input class="hc-input num ltr" inputmode="numeric" id="gen-count" wire:model="generate.count" autocomplete="off">
                    </x-form.field>
                    <x-form.field size="s" :label="__('finance.installments.generate_first')" for="gen-first" :error="$errors->first('generate.first_due')">
                        <input class="hc-input num ltr" type="date" id="gen-first" wire:model="generate.first_due">
                    </x-form.field>
                    <p class="hc-hint fm-w">{{ __('finance.installments.generate_hint') }}</p>
                    <div class="fm-w"><x-hc.button type="submit" variant="secondary" icon="calendar" wire:loading.attr="disabled" wire:target="generateSchedule" data-changes>{{ __('finance.installments.generate_button') }}</x-hc.button></div>
                </form>
            </div>
        @elseif($manage)
            <div class="fm-inline">
                <x-hc.button variant="secondary" size="sm" icon="coins" wire:click="startTool('advance')">{{ __('finance.installments.tool_advance') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" icon="sync" wire:click="startTool('rebuild')">{{ __('finance.installments.tool_rebuild') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" icon="plus" wire:click="startTool('append')">{{ __('finance.installments.tool_append') }}</x-hc.button>
            </div>
            @if($tool['kind'] !== '')
            <div class="fm-inset" data-form-skip>
                <h3>{{ __('finance.installments.tool_'.$tool['kind']) }}</h3>
                <p class="hc-hint">{{ __('finance.installments.tool_'.$tool['kind'].'_hint') }}</p>
                <div class="fm-grid">
                    @if($tool['kind'] !== 'advance')
                    <x-form.field size="s" :label="__('finance.installments.generate_count')" for="tool-count" :error="$errors->first('generate.count')">
                        <input class="hc-input num ltr" inputmode="numeric" id="tool-count" wire:model="tool.count" autocomplete="off">
                    </x-form.field>
                    @endif
                    <x-form.field size="s" :label="$tool['kind'] === 'advance' ? __('finance.installments.advance_amount') : __('finance.loan.installment_amount')" for="tool-amount">
                        <input class="hc-input num ltr" inputmode="decimal" id="tool-amount" wire:model="tool.amount" autocomplete="off">
                    </x-form.field>
                    <x-form.field size="s" :label="$tool['kind'] === 'advance' ? __('finance.installments.received') : __('finance.installments.generate_first')" for="tool-date" :error="$errors->first('generate.first_due')">
                        <input class="hc-input num ltr" type="date" id="tool-date" wire:model="tool.date">
                    </x-form.field>
                </div>
                @if($tool['kind'] === 'rebuild' && $preview !== [])
                    <div class="hc-fin-preview">
                        <p>{{ __('finance.installments.preview_summary', ['remaining' => $money($preview['remaining']).' '.$cur, 'old' => $preview['replaces'], 'new' => count($preview['rows'])]) }}</p>
                        <ul>@foreach($preview['rows'] as $p)<li class="num"><span>{{ $p['due_on'] }}</span><strong>{{ $money($p['amount']) }}</strong></li>@endforeach</ul>
                    </div>
                @endif
                <div class="fm-inline">
                    @if($tool['kind'] === 'rebuild')<x-hc.button variant="secondary" icon="eye" wire:click="previewTool" wire:loading.attr="disabled" wire:target="previewTool">{{ __('finance.installments.preview') }}</x-hc.button>@endif
                    <x-hc.button variant="secondary" icon="check" wire:click="runTool" wire:loading.attr="disabled" wire:target="runTool" :disabled="$tool['kind'] === 'rebuild' && $preview === []">{{ __('finance.installments.confirm') }}</x-hc.button>
                    <x-hc.button variant="ghost" wire:click="stopTool">{{ __('finance.installments.abort') }}</x-hc.button>
                </div>
            </div>
            @endif
        @endif
        @error('rows')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
        @if($rows === [])
            <x-hc.empty :title="__('finance.installments.none')" icon="calendar">{{ $manage ? __('finance.installments.generate_hint') : '' }}</x-hc.empty>
        @else
        <div class="hc-table-wrap">
            <table class="hc-table fm-inst" data-smart="off">
                <thead><tr><th>{{ __('finance.installments.number') }}</th><th>{{ __('finance.installments.due') }}</th><th>{{ __('finance.installments.amount') }}</th><th>{{ __('finance.installments.state') }}</th><th>{{ __('finance.installments.received') }}</th><th>{{ __('finance.installments.note') }}</th>@if($manage)<th></th>@endif</tr></thead>
                <tbody>
                @php($n = 0)
                @foreach($rows as $i => $row)
                    @php($adj = $row['adjustment'] ?? null)
                    @php($adj === null && $n++)
                    @php($late = $adj === null && ! $row['is_paid'] && $row['due_on'] !== '' && $row['due_on'] < $today)
                    @php($writes = $manage && $adj === null)
                    @php($settled = $writes && in_array($row['id'], $paidRows, true))
                    <tr wire:key="row-{{ $row['id'] ?? 'new-'.$i }}" data-row x-data="{ edit: false }" x-on:form-saved.window="edit = false" :class="{ 'is-edit': edit }" @class(['is-off' => $adj !== null, 'is-text' => ! $writes || $settled])>
                        <td class="fm-i-n num">{{ $adj === null ? $n : '—' }}@if($row['id'] === null) <span class="muted">· {{ __('finance.installments.unsaved') }}</span>@endif
                            @if(($row['kind'] ?? null) === 'makeup')<small>{{ __('finance.installments.kind_makeup') }}</small>@elseif(($row['kind'] ?? null) === 'split')<small>{{ __('finance.installments.kind_split') }}</small>@endif
                        </td>
                        <td class="fm-i-due num" data-label="{{ __('finance.installments.due') }}"><span class="v">{{ $row['due_on'] ?: '—' }}</span>
                            @if($writes)<input class="hc-input num ltr" type="date" wire:model="rows.{{ $i }}.due_on" aria-label="{{ __('finance.installments.due') }} {{ $n }}">@endif
                            @if(($row['original_due_on'] ?? '') !== '')<p class="hc-hint">{{ __('finance.installments.postponed_from', ['date' => $row['original_due_on']]) }}</p>@endif
                            @error('rows.'.$i.'.due_on')<p class="hc-error">{{ $message }}</p>@enderror</td>
                        <td class="fm-i-amount num" data-label="{{ __('finance.installments.amount') }}"><span class="v">{{ $money($row['amount']) }}</span>
                            @if($writes)<input class="hc-input num ltr" inputmode="decimal" wire:model="rows.{{ $i }}.amount" aria-label="{{ __('finance.installments.amount') }} {{ $n }}">@endif
                            @error('rows.'.$i.'.amount')<p class="hc-error">{{ $message }}</p>@enderror</td>
                        <td class="fm-i-state" data-label="{{ __('finance.installments.state') }}">
                            <span class="v">@if($adj === 'waived'){{ __('finance.installments.waived') }}@elseif($adj === 'canceled'){{ __('finance.installments.canceled') }}@elseif($row['is_paid'])<span class="fm-ok"><x-hc.icon name="check" :size="16"/>{{ __('finance.installments.paid') }}</span>@elseif($late)<span class="hc-pf-late fm-late"><x-hc.icon name="warning" :size="16"/>{{ __('finance.installments.overdue') }}</span>@else{{ __('finance.installments.not_paid') }}@endif</span>
                            @if($writes)<label class="hc-check"><input type="checkbox" wire:model="rows.{{ $i }}.is_paid"> {{ __('finance.installments.paid') }}</label>@if($late) <span class="hc-pf-late fm-late"><x-hc.icon name="warning" :size="16"/>{{ __('finance.installments.overdue') }}</span>@endif @endif</td>
                        <td class="fm-i-received num" data-label="{{ __('finance.installments.received') }}"><span class="v">{{ $row['received_on'] ?: '—' }}</span>
                            @if($writes)<input class="hc-input num ltr" type="date" wire:model="rows.{{ $i }}.received_on" aria-label="{{ __('finance.installments.received') }} {{ $n }}">@endif
                            @error('rows.'.$i.'.received_on')<p class="hc-error">{{ $message }}</p>@enderror</td>
                        <td @class(['fm-i-note', 'is-none' => ! $row['note']]) data-label="{{ __('finance.installments.note') }}"><span class="v">{{ $row['note'] ?: '—' }}</span>
                            @if($writes)<input class="hc-input" wire:model="rows.{{ $i }}.note" aria-label="{{ __('finance.installments.note') }} {{ $n }}">@endif</td>
                        @if($manage)<td class="fm-i-acts">
                            @if($settled)
                                <button type="button" class="hc-pf-link" @click="edit = ! edit" :aria-expanded="edit" aria-expanded="false" aria-label="{{ __('forms.page.edit') }} {{ $n }}" x-text="edit ? @js(__('forms.page.done')) : @js(__('forms.page.edit'))">{{ __('forms.page.edit') }}</button>
                            @elseif($row['id'] === null)
                                <button type="button" class="hc-pf-link" data-changes wire:click="removeRow({{ $i }})" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('finance.installments.remove') }}</button>
                            @elseif($writes && ! $row['is_paid'])
                                <details class="fm-menu"><summary>{{ __('finance.installments.actions') }}</summary>
                                    <div>
                                        <button type="button" wire:click="startAction({{ $row['id'] }}, 'postpone')">{{ __('finance.installments.act_postpone') }}</button>
                                        @if($panel['canWaive'])<button type="button" wire:click="startAction({{ $row['id'] }}, 'waive')">{{ __('finance.installments.act_waive') }}</button>@endif
                                        <button type="button" wire:click="startAction({{ $row['id'] }}, 'cancel')">{{ __('finance.installments.act_cancel') }}</button>
                                        <button type="button" wire:click="startAction({{ $row['id'] }}, 'split')">{{ __('finance.installments.act_split') }}</button>
                                        <button type="button" class="fm-danger" wire:click="deleteInstallment({{ $row['id'] }})" wire:confirm="{{ __('finance.installments.delete_confirm') }}">{{ __('finance.installments.delete') }}</button>
                                    </div>
                                </details>
                            @endif
                        </td>@endif
                    </tr>
                    @if($manage && $act['id'] === ($row['id'] ?? -1) && $act['kind'] !== '')
                    <tr class="fm-actrow" wire:key="act-{{ $row['id'] }}"><td colspan="7">
                        <div class="fm-inset" data-form-skip>
                            <h3>{{ __('finance.installments.act_'.$act['kind']) }} · #{{ $n }}</h3>
                            @if($act['kind'] === 'postpone')
                                <div class="fm-grid">
                                    <x-form.field size="s" :label="__('finance.installments.new_date')" for="act-date"><input class="hc-input num ltr" type="date" id="act-date" wire:model="act.date"></x-form.field>
                                    <label class="hc-check"><input type="checkbox" wire:model="act.shift"> {{ __('finance.installments.shift') }}</label>
                                </div>
                            @elseif($act['kind'] === 'waive')
                                <p class="hc-hint">{{ __('finance.installments.waive_hint') }}</p>
                                <x-form.field size="s" :label="__('finance.installments.note')" for="act-note"><input class="hc-input" id="act-note" wire:model="act.note"></x-form.field>
                            @elseif($act['kind'] === 'cancel')
                                <label class="hc-check"><input type="checkbox" wire:model="act.compensate"> {{ __('finance.installments.compensate') }}</label>
                            @else
                                <div class="fm-grid">
                                    <x-form.field size="s" :label="__('finance.installments.split_amount')" for="act-amount"><input class="hc-input num ltr" inputmode="decimal" id="act-amount" wire:model="act.amount" autocomplete="off"></x-form.field>
                                    <x-form.field size="s" :label="__('finance.installments.received')" for="act-rdate"><input class="hc-input num ltr" type="date" id="act-rdate" wire:model="act.date"></x-form.field>
                                </div>
                                <p class="hc-hint">{{ __('finance.installments.split_hint') }}</p>
                            @endif
                            <div class="fm-inline">
                                <x-hc.button variant="secondary" icon="check" wire:click="runAction" wire:loading.attr="disabled" wire:target="runAction">{{ __('finance.installments.confirm') }}</x-hc.button>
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
        @if($manage)<p class="hc-hint">{{ __('finance.installments.hint') }}</p>@endif
    </section>
    @if($manage)
    <x-form.bar>
        <x-slot:state>@if($rows !== []){{ collect($rows)->contains('id', null) ? __('forms.page.unsaved') : __('forms.page.saved') }}@endif</x-slot:state>
        <x-hc.button variant="secondary" icon="plus" wire:click="addRow" data-changes>{{ __('finance.installments.add') }}</x-hc.button>
        <x-hc.button wire:click="savePayments" wire:loading.attr="disabled" wire:target="savePayments">{{ __('finance.installments.save') }}</x-hc.button>
    </x-form.bar>
    @endif
    </div>
    @endif
</div>
