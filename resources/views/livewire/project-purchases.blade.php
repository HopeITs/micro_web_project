{{--
    The purchases of a project (M4.10) in the look of X17.5: what the project is, then the items. Who records them gets one line per item
    ("who it is", then what tells it apart) that opens its fields, a new one open; who only reads gets a table of plain text. One save bar.
    PurchasingService rechecks every write.
--}}
@php
    $en = app()->getLocale() === 'en';
    $name = fn ($row) => $row ? ($en && ($row->name_en ?? null) ? $row->name_en : $row->name_ar) : '—';
    $project = $panel['project'];
    $manage = $panel['canManage'] && $panel['eligible'];
    $loan = $panel['loan'];
    $career = $panel['career'];
    $money = fn ($v) => number_format((float) $v, str_contains((string) $v, '.') ? 2 : 0);
    // A closed line shows the price as typed until it is a number.
    $price = fn ($v) => is_numeric($v) ? $money($v) : (string) $v;
    $category = fn ($id) => $id !== '' ? $name($panel['categories']->firstWhere('id', (int) $id)) : '';
@endphp
<div class="fm-form" x-data="formPage()">
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @error('version')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @error('rows')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if($errors->has('rows.*'))<x-form.errors :count="count($errors->get('rows.*'))"/>@endif
    @if(! $panel['eligible'])<x-hc.alert type="warning">{{ __('purchasing.not_funded') }}</x-hc.alert>
    @elseif(! $panel['canManage'])<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('purchasing.read_only') }}</p>@endif

    <section class="hc-card fm-section" aria-labelledby="pur-project-title">
        <h2 id="pur-project-title">{{ __('purchasing.project') }}</h2>
        <dl class="fm-figures">
            <div><dt>{{ __('purchasing.loan_amount') }}</dt><dd class="num"><bdi>{{ $loan ? $money($loan->amount).' '.$loan->currency : '—' }}</bdi></dd></div>
            <div><dt>{{ __('purchasing.loan_date') }}</dt><dd class="num">{{ $loan ? \App\Services\Finance\Fields::day($loan->taken_on) : '—' }}</dd></div>
        </dl>
        <dl class="fm-facts">
            <div><dt>{{ __('purchasing.beneficiary') }}</dt><dd dir="auto">{{ $panel['beneficiary'] !== '' ? $panel['beneficiary'] : __('hc.not_set') }}</dd></div>
            <div><dt>{{ __('purchasing.profession') }}</dt><dd>{{ $career ? trim(($en && $career->profession_en ? $career->profession_en : $career->profession_ar).' '.($en && $career->career_en ? $career->career_en : $career->career_ar)) ?: '—' : '—' }}</dd></div>
            <div class="is-wide"><dt>{{ __('purchasing.project_name') }}</dt><dd dir="auto">{{ $project->name ?: __('hc.not_set') }}</dd></div>
        </dl>
        @if(! $loan)<p class="hc-hint">{{ __('purchasing.no_loan') }}</p>@endif
    </section>

    <div class="fm-with-bar">
    <section class="hc-card fm-section" aria-labelledby="pur-items-title">
        <h2 id="pur-items-title">{{ __('purchasing.items') }}@if($rows !== []) <span class="muted num">({{ count($rows) }})</span>@endif</h2>
        @if($rows === [])
            <x-hc.empty :title="__('purchasing.none')" icon="clipboard">{{ $manage ? __('purchasing.none_hint') : '' }}</x-hc.empty>
        @elseif($manage)
        <div class="fm-rows">
            @foreach($rows as $i => $row)
            @php
                $key = $row['id'] ?? 'new-'.$i;
                $title = ($i + 1).'. '.(implode(' · ', array_filter([trim($row['item_name']), trim($row['brand'])])) ?: __('forms.page.empty'));
                $note = implode(' · ', array_filter([
                    $row['price'] !== '' ? "\u{2066}".$row['quantity'].' × '.$price($row['price']).' '.$row['currency']."\u{2069}" : '',
                    $category($row['category_id']), $row['invoice_date'], ($row['is_historical'] ?? false) ? __('restored_editor.historical') : '',
                ]));
            @endphp
            <x-form.fold class="fm-row" wire:key="purchase-{{ $key }}" data-purchase="{{ $key }}" :title="$title" :note="$note" :open="$row['id'] === null || $errors->has('rows.'.$i.'.*')">
                <div class="fm-grid">
                    <x-form.field size="m" :label="__('purchasing.name')" :for="'pur-'.$i.'-name'" :error="$errors->first('rows.'.$i.'.item_name')" :hint="($row['is_historical'] ?? false) ? __('restored_editor.historical') : null">
                        <input class="hc-input" id="pur-{{ $i }}-name" wire:model.live.debounce.400ms="rows.{{ $i }}.item_name" maxlength="255">
                    </x-form.field>
                    <x-form.field size="m" :label="__('purchasing.brand')" :for="'pur-'.$i.'-brand'" :error="$errors->first('rows.'.$i.'.brand')">
                        <input class="hc-input" id="pur-{{ $i }}-brand" wire:model="rows.{{ $i }}.brand" maxlength="255">
                    </x-form.field>
                    <x-form.field size="m" :label="__('purchasing.category')" :for="'pur-'.$i.'-category'" :error="$errors->first('rows.'.$i.'.category_id')">
                        <select class="hc-select" id="pur-{{ $i }}-category" wire:model="rows.{{ $i }}.category_id">
                            <option value="">—</option>
                            @foreach($panel['categories'] as $c)<option value="{{ $c->id }}">{{ $name($c) }}</option>@endforeach
                        </select>
                    </x-form.field>
                    <x-form.field size="s" :label="__('purchasing.quantity')" :for="'pur-'.$i.'-quantity'" :error="$errors->first('rows.'.$i.'.quantity')">
                        <input class="hc-input num ltr" id="pur-{{ $i }}-quantity" inputmode="numeric" wire:model.live.debounce.400ms="rows.{{ $i }}.quantity">
                    </x-form.field>
                    <x-form.field size="s" :label="__('purchasing.price')" :for="'pur-'.$i.'-price'" :error="$errors->first('rows.'.$i.'.price')">
                        <input class="hc-input num ltr" id="pur-{{ $i }}-price" inputmode="decimal" wire:model.live.debounce.400ms="rows.{{ $i }}.price">
                    </x-form.field>
                    <x-form.field size="s" :label="__('purchasing.currency')" :for="'pur-'.$i.'-currency'" :error="$errors->first('rows.'.$i.'.currency')">
                        <select class="hc-select" id="pur-{{ $i }}-currency" wire:model.live="rows.{{ $i }}.currency">
                            @foreach(\App\Services\Finance\PurchasingService::CURRENCIES as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
                        </select>
                    </x-form.field>
                    <x-form.field size="s" :label="__('purchasing.invoice_date')" :for="'pur-'.$i.'-date'" :error="$errors->first('rows.'.$i.'.invoice_date')">
                        <input class="hc-input num ltr" id="pur-{{ $i }}-date" type="date" wire:model="rows.{{ $i }}.invoice_date">
                    </x-form.field>
                    <x-form.field size="s" :label="__('purchasing.invoice_number')" :for="'pur-'.$i.'-invoice'" :error="$errors->first('rows.'.$i.'.invoice_number')">
                        <input class="hc-input ltr" id="pur-{{ $i }}-invoice" wire:model="rows.{{ $i }}.invoice_number" maxlength="100">
                    </x-form.field>
                    <x-form.field size="l" :label="__('purchasing.trader')" :for="'pur-'.$i.'-trader'" :error="$errors->first('rows.'.$i.'.trader_name')">
                        <input class="hc-input" id="pur-{{ $i }}-trader" wire:model="rows.{{ $i }}.trader_name" maxlength="255">
                    </x-form.field>
                </div>
                <div class="fm-row-acts">
                    @if($row['id'] === null)
                        <x-hc.button variant="ghost" size="sm" icon="x" wire:click="removeRow({{ $i }})" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('purchasing.remove') }}</x-hc.button>
                    @else
                        <x-hc.button variant="ghost" size="sm" icon="x" class="fm-danger" wire:click="deleteItem({{ $i }})" wire:confirm="{{ __('purchasing.delete_confirm') }}">{{ __('purchasing.delete') }}</x-hc.button>
                    @endif
                </div>
            </x-form.fold>
            @endforeach
        </div>
        @else
        <div class="hc-table-wrap">
            <table class="hc-table stack fm-table fm-read-table" data-smart="off">
                <thead><tr>
                    <th>{{ __('purchasing.name') }}</th><th>{{ __('purchasing.brand') }}</th><th>{{ __('purchasing.category') }}</th><th class="num">{{ __('purchasing.quantity') }}</th>
                    <th class="num">{{ __('purchasing.price') }}</th><th>{{ __('purchasing.currency') }}</th><th>{{ __('purchasing.invoice_date') }}</th><th>{{ __('purchasing.invoice_number') }}</th><th>{{ __('purchasing.trader') }}</th>
                </tr></thead>
                <tbody>
                @foreach($rows as $i => $row)
                    <tr wire:key="purchase-{{ $row['id'] ?? 'new-'.$i }}">
                        <td class="fm-wide is-title" data-label="{{ __('purchasing.name') }}">{{ $row['item_name'] }}@if($row['is_historical'] ?? false)<span class="hc-hint"> · {{ __('restored_editor.historical') }}</span>@endif</td>
                        <td data-label="{{ __('purchasing.brand') }}">{{ $row['brand'] ?: '—' }}</td>
                        <td data-label="{{ __('purchasing.category') }}">{{ $category($row['category_id']) ?: '—' }}</td>
                        <td data-label="{{ __('purchasing.quantity') }}" class="num">{{ $row['quantity'] }}</td>
                        <td data-label="{{ __('purchasing.price') }}" class="num">{{ $money($row['price']) }}</td>
                        <td data-label="{{ __('purchasing.currency') }}">{{ $row['currency'] }}</td>
                        <td data-label="{{ __('purchasing.invoice_date') }}" class="num">{{ $row['invoice_date'] ?: '—' }}</td>
                        <td data-label="{{ __('purchasing.invoice_number') }}"><bdi>{{ $row['invoice_number'] ?: '—' }}</bdi></td>
                        <td data-label="{{ __('purchasing.trader') }}">{{ $row['trader_name'] ?: '—' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
        <div>
            <h3>{{ __('purchasing.totals') }}</h3>
            @if($totals === [])
                <p class="muted">{{ __('purchasing.totals_none') }}</p>
            @else
                <dl class="fm-figures">
                    @foreach($totals as $currency => $total)<div><dt>{{ $currency }}</dt><dd class="num"><bdi>{{ $money($total) }}</bdi></dd></div>@endforeach
                </dl>
            @endif
            <p class="hc-hint">{{ __('purchasing.totals_hint') }}</p>
        </div>
        @if($manage)<p class="hc-hint">{{ __('purchasing.hint') }}</p>@endif
    </section>
    @if($manage)
    <x-form.bar>
        <x-slot:state>@if($rows !== []){{ collect($rows)->contains('id', null) ? __('forms.page.unsaved') : __('forms.page.saved') }}@endif</x-slot:state>
        <x-hc.button variant="secondary" icon="plus" wire:click="addRow" data-changes>{{ __('purchasing.add') }}</x-hc.button>
        <x-hc.button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ __('purchasing.save') }}</x-hc.button>
    </x-form.bar>
    @endif
    </div>
</div>
