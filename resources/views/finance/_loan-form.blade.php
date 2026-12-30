{{-- The one form of the loan on the finance page: the donor's group, the amount, the return and the papers (FinanceService::saveLoan). --}}
<form wire:submit="saveLoan" class="fm-sets" x-data="formPage()">
    @if($panel['funded'])
    <fieldset class="fm-set">
        <legend>{{ __('finance.loan.sec_donor') }}</legend>
        <div class="fm-grid">
            <x-form.field size="l" :label="__('finance.donor.group')" for="fin-group" :error="$errors->first('loanForm.donor_group_id') ?: $errors->first('donorForm.group_id')" :hint="__('finance.donor.group_hint')">
                <select class="hc-select" id="fin-group" wire:model="donorForm.group_id">
                    <option value="">{{ __('finance.donor.no_group') }}</option>
                    @foreach($groups as $g)<option value="{{ $g->id }}">{{ $name($g) }}</option>@endforeach
                </select>
            </x-form.field>
        </div>
    </fieldset>
    @endif
    <fieldset class="fm-set">
        <legend>{{ __('finance.loan.sec_amount') }}</legend>
        <div class="fm-grid">
            <x-form.field size="s" :label="__('finance.loan.currency')" for="fin-currency" :error="$errors->first('loanForm.currency')" required>
                <select class="hc-select" id="fin-currency" wire:model="loanForm.currency">
                    @foreach(\App\Services\Finance\FinanceService::CURRENCIES as $c)<option value="{{ $c }}">{{ __('finance.currencies.'.$c) }}</option>@endforeach
                </select>
            </x-form.field>
            <x-form.field size="s" :label="__('finance.loan.amount')" for="fin-amount" :error="$errors->first('loanForm.amount')" required>
                <input class="hc-input num ltr" inputmode="decimal" id="fin-amount" wire:model="loanForm.amount" autocomplete="off">
            </x-form.field>
            <x-form.field size="s" :label="__('finance.loan.exchange_rate')" for="fin-rate" :error="$errors->first('loanForm.exchange_rate')">
                <input class="hc-input num ltr" inputmode="decimal" id="fin-rate" wire:model="loanForm.exchange_rate" autocomplete="off">
            </x-form.field>
        </div>
    </fieldset>
    <fieldset class="fm-set">
        <legend>{{ __('finance.loan.sec_repay') }}</legend>
        <div class="fm-grid">
            <x-form.field size="s" :label="__('finance.loan.returned_amount')" for="fin-returned" :error="$errors->first('loanForm.returned_amount')">
                <input class="hc-input num ltr" inputmode="decimal" id="fin-returned" wire:model="loanForm.returned_amount" autocomplete="off">
            </x-form.field>
            <x-form.field size="s" :label="__('finance.loan.installment_amount')" for="fin-payment" :error="$errors->first('loanForm.installment_amount')">
                <input class="hc-input num ltr" inputmode="decimal" id="fin-payment" wire:model="loanForm.installment_amount" autocomplete="off">
            </x-form.field>
            @if($loan)
            <div class="hc-field fm-s fm-read"><span class="hc-label">{{ __('finance.loan.auto') }}</span>
                <div class="fm-value num">{{ __('finance.loan.auto_value', ['count' => \App\Services\Finance\Money::canonical($loan->installments_count) ?? '—', 'rate' => \App\Services\Finance\Money::canonical($loan->rate) ?? '—']) }}</div>
            </div>
            @endif
        </div>
        <p class="hc-hint">{{ __('finance.loan.derived') }}</p>
    </fieldset>
    <fieldset class="fm-set">
        <legend>{{ __('finance.loan.sec_docs') }}</legend>
        <div class="fm-grid">
            <x-form.field size="s" :label="__('finance.loan.taken_on')" for="fin-date" :error="$errors->first('loanForm.taken_on')" required>
                <input class="hc-input num ltr" type="date" id="fin-date" wire:model="loanForm.taken_on">
            </x-form.field>
            <x-form.field size="s" :label="__('finance.loan.receipt_number')" for="fin-receipt" :error="$errors->first('loanForm.receipt_number')">
                <input class="hc-input ltr" id="fin-receipt" wire:model="loanForm.receipt_number" maxlength="50" autocomplete="off">
            </x-form.field>
            <x-form.field size="w" :label="__('finance.loan.note')" for="fin-note" :error="$errors->first('loanForm.note')">
                <textarea class="hc-textarea" id="fin-note" wire:model="loanForm.note" rows="2"></textarea>
            </x-form.field>
        </div>
    </fieldset>
    <div class="fm-inline">
        {{-- Red only while there is no loan yet; afterwards the red button of the page saves the instalments. --}}
        <x-hc.button type="submit" :variant="$loan ? 'secondary' : 'primary'" wire:loading.attr="disabled" wire:target="saveLoan">{{ __('finance.loan.save') }}</x-hc.button>
        <span class="fm-state" x-show="touched" x-cloak role="status"><span class="is-open"><i></i>{{ __('forms.page.unsaved') }}</span></span>
        @if($loan && $panel['canDeleteLoan'])
            <x-hc.button variant="ghost" class="fm-danger" wire:click="deleteLoan" wire:confirm="{{ __('finance.loan.delete_confirm') }}" wire:loading.attr="disabled" wire:target="deleteLoan"
                :disabled="$panel['installments']->contains(fn ($r) => $r->is_paid)">{{ __('finance.loan.delete') }}</x-hc.button>
        @endif
    </div>
    @if($loan && $panel['canDeleteLoan'])<p class="hc-hint">{{ __('finance.loan.delete_hint') }}</p>@endif
    <p class="hc-hint">{{ __('finance.donor.rules') }}</p>
</form>
