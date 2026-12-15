<div class="hc-grid">
    @if($notice)<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @if($errors->any())<x-hc.alert type="danger"><ul>@foreach(array_unique($errors->all()) as $error)<li>{{ $error }}</li>@endforeach</ul></x-hc.alert>@endif
    <x-hc.alert type="info">{{ __('restored_editor.tracking_only') }}</x-hc.alert>

    @if(!$panel && $batch->isEmpty())
        <x-hc.card>
            <h2>{{ __('restored_editor.choose_project') }}</h2>
            <x-hc.field :label="__('restored_editor.search_project')" for="search"><input class="hc-input" id="search" wire:model.live.debounce.300ms="search" autocomplete="off"></x-hc.field>
            @foreach($projectResults as $result)
                <x-hc.button variant="secondary" wire:click="chooseProject({{ $result['project'] }})">{{ $result['title'] }} · {{ $result['meta'] }}</x-hc.button>
            @endforeach
            @if($project)<p class="hc-label">{{ $project->display_number }} · {{ $project->beneficiary }} · {{ $project->name ?? '' }}</p>@endif
        </x-hc.card>
        @if($project)
            <form wire:submit="saveRecovery" class="hc-grid">
                @foreach($rows as $i => $row)
                    <x-hc.card wire:key="recovery-row-{{ $i }}">
                        <div class="hc-page-head"><h2>{{ __('restored_editor.material') }} {{ $i + 1 }}</h2><x-hc.button type="button" variant="ghost" wire:click="removeRow({{ $i }})">{{ __('restored_editor.remove') }}</x-hc.button></div>
                        <x-hc.field :label="__('restored_editor.purchase')" :for="'rows.'.$i.'.selection'">
                            <select id="rows.{{ $i }}.selection" class="hc-select" wire:model.live="rows.{{ $i }}.selection">
                                <option value="">{{ __('restored_editor.missing_purchase') }}</option>
                                @foreach($options as $option)<option value="{{ $option->source_disposition_id ? 'd:'.$option->source_disposition_id : 'p:'.$option->purchase_id }}" @disabled($option->available_quantity === null || $option->available_quantity <= 0)>{{ $option->item_name }} · {{ __('restored_editor.available') }} {{ $option->available_quantity ?? '—' }}@if($option->source_disposition_id) · {{ __('restored_editor.received') }}@endif</option>@endforeach
                            </select>
                        </x-hc.field>
                        @if(($row['selection'] ?? '') === '')
                            <div class="hc-form-grid">
                                <x-hc.field :label="__('restored_editor.name')" :for="'rows.'.$i.'.item_name'"><input id="rows.{{ $i }}.item_name" class="hc-input" wire:model="rows.{{ $i }}.item_name" maxlength="255"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.category')" :for="'rows.'.$i.'.category_id'"><select id="rows.{{ $i }}.category_id" class="hc-select" wire:model="rows.{{ $i }}.category_id"><option value="">—</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ app()->isLocale('en') && $category->name_en ? $category->name_en : $category->name_ar }}</option>@endforeach</select></x-hc.field>
                                <x-hc.field :label="__('restored_editor.purchase_quantity')" :for="'rows.'.$i.'.purchase_quantity'"><input id="rows.{{ $i }}.purchase_quantity" class="hc-input" inputmode="numeric" wire:model="rows.{{ $i }}.purchase_quantity"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.purchase_price')" :for="'rows.'.$i.'.purchase_price'" :hint="__('restored_editor.unknown_price')"><input id="rows.{{ $i }}.purchase_price" class="hc-input" inputmode="decimal" wire:model="rows.{{ $i }}.purchase_price"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.currency')" :for="'rows.'.$i.'.purchase_currency'"><select id="rows.{{ $i }}.purchase_currency" class="hc-select" wire:model="rows.{{ $i }}.purchase_currency"><option value="SYP">SYP</option><option value="USD">USD</option></select></x-hc.field>
                                <x-hc.field :label="__('restored_editor.invoice_number')" :for="'rows.'.$i.'.invoice_number'"><input id="rows.{{ $i }}.invoice_number" class="hc-input" wire:model="rows.{{ $i }}.invoice_number"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.invoice_date')" :for="'rows.'.$i.'.invoice_date'"><input id="rows.{{ $i }}.invoice_date" class="hc-input" type="date" wire:model="rows.{{ $i }}.invoice_date"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.trader')" :for="'rows.'.$i.'.trader_name'"><input id="rows.{{ $i }}.trader_name" class="hc-input" wire:model="rows.{{ $i }}.trader_name"></x-hc.field>
                            </div>
                        @endif
                        <div class="hc-form-grid">
                            <x-hc.field :label="__('restored_editor.recovery_quantity')" :for="'rows.'.$i.'.quantity'"><input id="rows.{{ $i }}.quantity" class="hc-input" inputmode="numeric" wire:model="rows.{{ $i }}.quantity"></x-hc.field>
                            <x-hc.field :label="__('restored_editor.recovered_on')" :for="'rows.'.$i.'.recovered_on'"><input id="rows.{{ $i }}.recovered_on" class="hc-input" type="date" wire:model="rows.{{ $i }}.recovered_on"></x-hc.field>
                        </div>
                        @include('restored-items.valuation-fields', ['path' => 'rows.'.$i])
                    </x-hc.card>
                @endforeach
                <div><x-hc.button type="button" variant="secondary" icon="plus" wire:click="addRow">{{ __('restored_editor.add_material') }}</x-hc.button>
                @if($rows !== [])<x-hc.button type="submit" wire:loading.attr="disabled">{{ __('restored_editor.save_recovery') }}</x-hc.button>@endif</div>
            </form>
        @endif
    @else
        @if($panel)
            <x-hc.card>
                <h2>{{ $panel['item']->item_name }}</h2>
                <p>{{ $panel['item']->source_city_code ?? '' }}-{{ $panel['item']->source_project_number ?? '' }} · {{ $panel['item']->source_beneficiary }} · {{ __('restored_editor.available') }}: {{ $panel['balance'] }} / {{ $panel['item']->quantity }}</p>
                <div class="hc-form-grid">
                    <p>{{ __('restored_editor.category') }}: {{ app()->isLocale('en') && $panel['item']->category_en ? $panel['item']->category_en : ($panel['item']->category_ar ?? '—') }}</p>
                    <p>{{ __('restored_editor.purchase_price') }}: {{ $panel['item']->purchase_price ?? '—' }} {{ $panel['item']->purchase_currency }}</p>
                    <p>{{ __('restored_editor.invoice_number') }}: {{ $panel['item']->invoice_number ?? '—' }} · {{ $panel['item']->invoice_date ?: '—' }}</p>
                </div>
                @if($panel['item']->source_disposition_id)<p class="hc-hint">{{ __('restored_editor.rerecovered') }}</p>@endif
                @if($panel['previous_item_id'])<p><a href="{{ route('restored.show', ['locale' => app()->getLocale(), 'item' => $panel['previous_item_id']]) }}">{{ __('restored_editor.previous_lot') }} · {{ $panel['previous_project']->number ?? '' }}</a></p>@endif
                @if($panel['canManage'])
                    <form wire:submit="saveValuation">@include('restored-items.valuation-fields', ['path' => 'valuation'])<x-hc.button type="submit" wire:loading.attr="disabled">{{ __('restored_editor.save_valuation') }}</x-hc.button></form>
                @else
                    <p>{{ $panel['item']->description }}</p><p>{{ __('restored_editor.new_price') }}: {{ $panel['item']->current_new_price ?? '—' }} · {{ __('restored_editor.used_price') }}: {{ $panel['item']->current_used_price ?? '—' }} {{ $panel['item']->currency }}</p>
                @endif
            </x-hc.card>
            <x-hc.card>
                <h2>{{ __('restored_editor.history') }}</h2>
                <div class="hc-table-wrap"><table class="hc-table"><thead><tr><th>{{ __('restored_editor.date') }}</th><th>{{ __('restored_editor.kind') }}</th><th>{{ __('restored_editor.quantity') }}</th><th>{{ __('restored_editor.recipient') }}</th><th>{{ __('restored_editor.amount') }}</th></tr></thead><tbody>
                @foreach($panel['dispositions'] as $movement)<tr><td>{{ $movement->occurred_on ?? '—' }}</td><td>{{ __('restored_editor.'.$movement->kind) }}</td><td>{{ $movement->quantity }}</td><td>@if($movement->target_project){{ $movement->target_city_code }}-{{ $movement->target_project_number }} · {{ $movement->target_beneficiary }}@else{{ $movement->recipient_name ?? '—' }}@endif</td><td>{{ $movement->amount ?? '—' }} {{ $movement->currency }}</td></tr>@endforeach
                </tbody></table></div>
                @foreach($panel['returned_lots'] as $returned)<p><a href="{{ route('restored.show', ['locale' => app()->getLocale(), 'item' => $returned->id]) }}">{{ __('restored_editor.next_lot') }} · {{ $returned->source_city_code }}-{{ $returned->source_project_number }} · {{ $returned->quantity }} · {{ $returned->recovered_on ?? '—' }}</a></p>@endforeach
            </x-hc.card>
        @endif
        @if(($panel && $panel['canManage'] && $panel['balance'] > 0) || $batch->isNotEmpty())
            <x-hc.card>
                <h2>{{ __('restored_editor.dispose') }}</h2>
                <form wire:submit="saveDisposition">
                    <div class="hc-form-grid">
                        <x-hc.field :label="__('restored_editor.kind')" for="disposition.kind"><select id="disposition.kind" class="hc-select" wire:model.live="disposition.kind">@foreach(['sale','free','destroy'] as $kind)<option value="{{ $kind }}">{{ __('restored_editor.'.$kind) }}</option>@endforeach</select></x-hc.field>
                        <x-hc.field :label="__('restored_editor.date')" for="disposition.occurred_on"><input id="disposition.occurred_on" class="hc-input" type="date" wire:model="disposition.occurred_on"></x-hc.field>
                        @if($disposition['kind'] !== 'destroy')
                            <x-hc.field :label="__('restored_editor.target_project')" for="targetSearch"><input class="hc-input" id="targetSearch" wire:model.live.debounce.300ms="targetSearch" autocomplete="off"></x-hc.field>
                            @if($targetProjectId)<p>{{ $targetLabel }} <x-hc.button type="button" variant="ghost" wire:click="clearTarget">{{ __('restored_editor.remove') }}</x-hc.button></p>@endif
                            @foreach($targetResults as $result)<x-hc.button type="button" variant="secondary" wire:click="chooseTarget({{ $result['project'] }})">{{ $result['title'] }} · {{ $result['meta'] }}</x-hc.button>@endforeach
                            @if(!$targetProjectId)<x-hc.field :label="__('restored_editor.recipient')" for="disposition.recipient_name"><input id="disposition.recipient_name" class="hc-input" wire:model="disposition.recipient_name"></x-hc.field>@endif
                        @endif
                        @if($disposition['kind'] === 'sale')<x-hc.field :label="__('restored_editor.currency')" for="disposition.currency"><select id="disposition.currency" class="hc-select" wire:model="disposition.currency"><option value="SYP">SYP</option><option value="USD">USD</option></select></x-hc.field>@endif
                    </div>
                    @foreach($panel ? [$panel] : $batch as $entry)
                        @php($lotId = $entry['item']->id)
                        <div class="hc-form-grid"><p>{{ $entry['item']->item_name }} · {{ __('restored_editor.available') }} {{ $entry['balance'] }}</p>
                        <x-hc.field :label="__('restored_editor.quantity')" :for="'quantities.'.$lotId.'.quantity'"><input id="quantities.{{ $lotId }}.quantity" class="hc-input" inputmode="numeric" wire:model="quantities.{{ $lotId }}.quantity"></x-hc.field>
                        @if($disposition['kind'] === 'sale')<x-hc.field :label="__('restored_editor.amount')" :for="'quantities.'.$lotId.'.amount'"><input id="quantities.{{ $lotId }}.amount" class="hc-input" inputmode="decimal" wire:model="quantities.{{ $lotId }}.amount"></x-hc.field>@endif</div>
                    @endforeach
                    <x-hc.field :label="__('restored_editor.notes')" for="disposition.notes"><textarea id="disposition.notes" class="hc-input" wire:model="disposition.notes" rows="2"></textarea></x-hc.field>
                    <x-hc.button type="submit" wire:loading.attr="disabled" :wire:confirm="__('restored_editor.confirm_dispose')">{{ __('restored_editor.save_disposition') }}</x-hc.button>
                </form>
            </x-hc.card>
        @endif
    @endif
</div>
