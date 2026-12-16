@php
    $tone = ['ok' => 'ok', 'near' => 'warn', 'empty' => 'danger', 'expired' => 'info'];
    $num = fn ($v) => number_format((float) $v, 2);
@endphp
<div data-funding>
    @include('partials.filters-style')
    @if($notice !== '')<x-hc.alert type="success" role="status" data-funding-notice>{{ $notice }}</x-hc.alert>@endif
    @if($errors->has('delete'))<x-hc.alert type="danger" data-funding-error>{{ $errors->first('delete') }}</x-hc.alert>@endif
    @if($nearCount > 0)
        {{-- Warning to the project manager: balances at or under 10% of the amount, or used up. --}}
        <x-hc.alert type="warning" data-funding-near>{{ __('funding.near_banner', ['n' => $nearCount]) }}</x-hc.alert>
    @endif

    <x-hc.card :flush="true">
        <x-hc.list-bar :bar="$listBar" search-model="q" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>
        <div class="hc-agenda-head">
            <span class="muted">{{ __('funding.intro') }}</span>
            <x-hc.button size="sm" icon="plus" wire:click="add" data-funding-add>{{ __('funding.add') }}</x-hc.button>
        </div>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
        @if($rows === [])
            <x-hc.empty :title="__('funding.none')" icon="clipboard">{{ __('funding.none_hint') }}</x-hc.empty>
        @else
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    <th scope="col">{{ __('funding.number') }}</th>
                    <th scope="col">{{ __('funding.donor') }}</th>
                    <th scope="col">{{ __('funding.city') }}</th>
                    <th scope="col">{{ __('funding.amount') }}</th>
                    <th scope="col">{{ __('funding.committed') }}</th>
                    <th scope="col">{{ __('funding.balance') }}</th>
                    <th scope="col">{{ __('funding.validity') }}</th>
                    <th scope="col">{{ __('funding.state') }}</th>
                    <th scope="col"><span class="sr-only">{{ __('queues.actions') }}</span></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr wire:key="f-{{ $r['id'] }}" data-funding-row="{{ $r['id'] }}" data-status="{{ $r['status'] }}">
                        <td data-label="{{ __('funding.number') }}"><strong class="num">{{ $r['number'] }}</strong>@if($r['note'])<div class="muted">{{ $r['note'] }}</div>@endif</td>
                        <td data-label="{{ __('funding.donor') }}">{{ $r['donor'] }}@if($r['group'])<div class="muted">{{ $r['group'] }}</div>@endif</td>
                        <td data-label="{{ __('funding.city') }}">{{ $r['city'] }}</td>
                        <td data-label="{{ __('funding.amount') }}"><span class="num">{{ $num($r['amount']) }}</span> {{ $r['currency'] }}</td>
                        <td data-label="{{ __('funding.committed') }}"><span class="num">{{ $num($r['spent']) }}</span> {{ $r['currency'] }}<div class="muted">{{ __('funding.projects', ['n' => $r['projects']]) }}</div></td>
                        <td data-label="{{ __('funding.balance') }}"><strong class="num" data-balance>{{ $num($r['balance']) }}</strong> {{ $r['currency'] }}</td>
                        <td data-label="{{ __('funding.validity') }}"><span class="ltr num">{{ $r['from'] ?? '…' }} → {{ $r['to'] ?? '…' }}</span></td>
                        <td data-label="{{ __('funding.state') }}"><x-hc.badge :tone="$tone[$r['status']]">{{ __('funding.status.'.$r['status']) }}</x-hc.badge></td>
                        <td class="hc-queue-actions">
                            @if($confirmDelete === $r['id'])
                                <span class="muted">{{ __('funding.confirm_delete', ['tranche' => $r['number']]) }}</span>
                                <x-hc.button size="sm" variant="danger" wire:click="delete" data-funding-delete-yes>{{ __('funding.delete_yes') }}</x-hc.button>
                                <x-hc.button size="sm" variant="ghost" wire:click="close">{{ __('agenda.cancel') }}</x-hc.button>
                            @else
                                <x-hc.button size="sm" variant="secondary" wire:click="edit({{ $r['id'] }})" data-funding-edit>{{ __('funding.edit') }}</x-hc.button>
                                <x-hc.button size="sm" variant="ghost" wire:click="askDelete({{ $r['id'] }})" data-funding-delete>{{ __('queues.delete') }}</x-hc.button>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        </div>
    </x-hc.card>

    @if($editing !== null)
        <x-hc.drawer id="funding-form" :title="__($editing ? 'funding.edit_title' : 'funding.add')" close="close">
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
                </div>
            </form>
        </x-hc.drawer>
    @endif
</div>
