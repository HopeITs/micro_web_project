{{-- X17.3.2: the funding tranches in the new list look (<x-list.plain>); a tranche opens its window, and is deleted from there. --}}
@php
    $icons = ['ok' => 'check', 'near' => 'warning', 'empty' => 'warning', 'expired' => 'clock'];
    $num = fn ($v) => number_format((float) $v, 2);
    $one = fn (string $words) => "\u{2068}".$words."\u{2069}"; // a number beside a word keeps its place in Arabic
    $columns = ['number' => ['label' => __('funding.number'), 'kind' => 'text'], 'donor' => ['label' => __('funding.donor'), 'kind' => 'text', 'filter' => $picks['donor']], 'city' => ['label' => __('funding.city'), 'kind' => 'text'],
        'amount' => ['label' => __('funding.amount'), 'kind' => 'number'], 'committed' => ['label' => __('funding.committed'), 'kind' => 'number'], 'balance' => ['label' => __('funding.balance'), 'kind' => 'number'],
        'currency' => ['label' => __('funding.currency'), 'filter' => $picks['currency']], 'to' => ['label' => __('funding.validity'), 'kind' => 'date'], 'state' => ['label' => __('funding.state')]];
@endphp
<div class="mo-page" data-funding>
    @if($notice !== '')<x-hc.alert type="success" role="status" data-funding-notice>{{ $notice }}</x-hc.alert>@endif

    @php $ticks = $listBar['can_export']; @endphp
<x-list.plain :picks="$ticks" :bar="$listBar" search-model="q" :all="__('funding.all_title')" :noun="__('hc.nav_funding')" :count="trans_choice('funding.count', count($rows), ['count' => number_format(count($rows))])" :total="count($rows)"
        :columns="$columns" :sort="ltrim($sort, '-')" :dir="str_starts_with($sort, '-') ? 'desc' : 'asc'" table="mo-table is-funding" empty-icon="clipboard" :empty-title="__('funding.none')" :empty-text="__('funding.none_hint')">
        <x-slot:actions><x-hc.button size="sm" icon="plus" wire:click="add" data-funding-add><span>{{ __('funding.add') }}</span></x-hc.button></x-slot:actions>
        <x-slot:notes>
            {{-- Warning to the project manager: balances at or under 10% of the amount, or used up. --}}
            @if($nearCount > 0)<x-hc.alert type="warning" data-funding-near>{{ __('funding.near_banner', ['n' => $nearCount]) }}</x-hc.alert>@endif
        </x-slot:notes>
        <x-slot:last><th scope="col"><span class="sr-only">{{ __('queues.actions') }}</span></th></x-slot:last>

        <tbody>
        @foreach($rows as $r)
            <tr wire:key="f-{{ $r['id'] }}" data-funding-row="{{ $r['id'] }}" data-status="{{ $r['status'] }}" @class(['is-late' => $r['status'] === 'expired']) data-row="{{ $r['id'] }}" :class="{ 'is-picked': isOn('{{ $r['id'] }}') }">
                @if($ticks)<x-list.tick :id="$r['id']" :name="$r['number']"/>@endif
                <td class="is-title" data-label="{{ $columns['number']['label'] }}">
                    <button type="button" class="row-link" wire:click="edit({{ $r['id'] }})"><span class="mo-one num">{{ $r['number'] }}</span></button>
                    @if($r['note'])<span class="mo-sub" title="{{ $r['note'] }}">{{ $r['note'] }}</span>@endif
                    <x-list.phone-card :words="[$one($num($r['balance']).' '.$r['currency']), $r['donor']]" click="edit({{ $r['id'] }})"/>
                </td>
                <td data-label="{{ $columns['donor']['label'] }}"><x-list.value :filter="$picks['donor']" :value="$r['donor_id']"><span class="mo-one" title="{{ $r['donor'] }}">{{ $r['donor'] }}</span></x-list.value>@if($r['group'])<span class="mo-sub" title="{{ $r['group'] }}">{{ $r['group'] }}</span>@endif</td>
                <td data-label="{{ $columns['city']['label'] }}">{{ $r['city'] }}</td>
                <td class="num" data-label="{{ $columns['amount']['label'] }}">{{ $num($r['amount']) }}</td>
                <td class="num" data-label="{{ $columns['committed']['label'] }}"><span class="mo-one">{{ $num($r['spent']) }}</span><span class="mo-sub">{{ __('funding.projects', ['n' => $r['projects']]) }}</span></td>
                <td class="num" data-label="{{ $columns['balance']['label'] }}"><strong data-balance>{{ $num($r['balance']) }}</strong></td>
                <td data-label="{{ $columns['currency']['label'] }}"><x-list.value :filter="$picks['currency']" :value="$r['currency']">{{ $r['currency'] }}</x-list.value></td>
                <td data-label="{{ $columns['to']['label'] }}"><span class="mo-one num">{{ $r['from'] ?? '…' }}</span><span class="mo-sub num">{{ __('funding.until', ['date' => $r['to'] ?? '…']) }}</span></td>
                <td class="is-state" data-label="{{ $columns['state']['label'] }}"><x-list.row-state :cell="['text' => __('funding.status.'.$r['status']), 'tone' => $r['status'] === 'expired' ? 'danger' : null, 'icon' => $icons[$r['status']]]"/></td>
                <td class="mo-act"><x-hc.button size="sm" variant="secondary" wire:click="edit({{ $r['id'] }})" data-funding-edit>{{ __('funding.edit') }}</x-hc.button></td>
            </tr>
        @endforeach
        </tbody>

        <x-slot:foot><div class="mo-notes"><p class="hc-l-note">{{ __('funding.page_intro') }}</p><p class="hc-l-note">{{ __('funding.intro') }}</p></div></x-slot:foot>
    </x-list.plain>

    @if($editing !== null)
        <x-hc.drawer id="funding-form" class="mo-window" :title="__($editing ? 'funding.edit_title' : 'funding.add')" close="close">
            <form wire:submit="save" class="hc-agenda-decision" data-funding-form>
                <x-hc.field :label="__('funding.city')" for="ff-city" :error="$errors->first('form.city_id')" required>
                    <select id="ff-city" class="hc-select" wire:model="form.city_id" @disabled($editing > 0)>
                        <option value="">—</option>@foreach($cityMenu as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('funding.donor')" for="ff-donor" :error="$errors->first('form.donor_id')" required>
                    <select id="ff-donor" class="hc-select" wire:model.live="form.donor_id">
                        <option value="">—</option>@foreach($donors as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('funding.group')" for="ff-group" :error="$errors->first('form.donor_group_id')">
                    <select id="ff-group" class="hc-select" wire:model="form.donor_group_id">
                        <option value="">—</option>@foreach($groups as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                </x-hc.field>
                <x-hc.field :label="__('funding.number')" for="ff-number" :error="$errors->first('form.tranche_number')" required>
                    <input id="ff-number" class="hc-input ltr" wire:model="form.tranche_number" maxlength="50" data-ff-number>
                </x-hc.field>
                <x-hc.field :label="__('funding.amount')" for="ff-amount" :error="$errors->first('form.amount')" required>
                    <input id="ff-amount" class="hc-input num" inputmode="decimal" wire:model="form.amount" data-ff-amount>
                </x-hc.field>
                <x-hc.field :label="__('funding.currency')" for="ff-cur" :error="$errors->first('form.currency')" required>
                    <select id="ff-cur" class="hc-select" wire:model="form.currency">@foreach(\App\Services\Queues\FundingTranches::CURRENCIES as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select>
                </x-hc.field>
                <x-hc.field :label="__('funding.from')" for="ff-from" :error="$errors->first('form.valid_from')"><input id="ff-from" type="date" class="hc-input" wire:model="form.valid_from"></x-hc.field>
                <x-hc.field :label="__('funding.to')" for="ff-to" :error="$errors->first('form.valid_to')"><input id="ff-to" type="date" class="hc-input" wire:model="form.valid_to"></x-hc.field>
                <x-hc.field :label="__('funding.note')" for="ff-note"><textarea id="ff-note" class="hc-input" rows="2" wire:model="form.note"></textarea></x-hc.field>
                <div class="hc-form-actions">
                    <x-hc.button type="submit" wire:loading.attr="disabled" data-funding-save>{{ __('queues.save') }}</x-hc.button>
                    <x-hc.button type="button" variant="ghost" wire:click="close">{{ __('agenda.cancel') }}</x-hc.button>
                    @if($editing > 0)<x-hc.button type="button" variant="ghost" wire:click="askDelete({{ $editing }})" data-funding-delete>{{ __('queues.delete') }}</x-hc.button>@endif
                </div>
            </form>
        </x-hc.drawer>
    @endif

    @if($deleting !== null)
        <x-hc.drawer id="funding-delete" class="mo-window" :title="__('queues.delete')" close="close">
            <div class="hc-agenda-decision">
                <p>{{ __('funding.confirm_delete', ['tranche' => $deleting['number']]) }}</p>
                @if($errors->has('delete'))<x-hc.alert type="danger" data-funding-error>{{ $errors->first('delete') }}</x-hc.alert>@endif
                <div class="hc-form-actions">
                    <x-hc.button variant="danger" wire:click="delete" data-funding-delete-yes>{{ __('funding.delete_yes') }}</x-hc.button>
                    <x-hc.button variant="ghost" wire:click="close">{{ __('agenda.cancel') }}</x-hc.button>
                </div>
            </div>
        </x-hc.drawer>
    @endif
</div>
