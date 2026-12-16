<x-hc.card>
    @if($project)
        <div class="ri-selected-project">
            <div><strong>{{ $project->display_number }}</strong><p>{{ $project->beneficiary }} · {{ $project->name ?? '' }}</p></div>
            <x-hc.button type="button" variant="ghost" wire:click="changeProject">{{ __('restored_editor.change_project') }}</x-hc.button>
        </div>
    @else
        <h2>{{ __('restored_editor.choose_project') }}</h2>
        <x-hc.field :label="__('restored_editor.search_project')" for="search"><input class="hc-input" id="search" wire:model.live.debounce.300ms="search" autocomplete="off" autofocus></x-hc.field>
        @if($projectResults !== [])
            <div class="ri-project-results" aria-label="{{ __('restored_editor.search_project') }}">
                @foreach($projectResults as $result)
                    <button type="button" class="ri-project-option" wire:click="chooseProject({{ $result['project'] }})"><strong>{{ $result['title'] }}</strong><small>{{ $result['meta'] }}</small></button>
                @endforeach
            </div>
        @endif
    @endif
</x-hc.card>
@if($project)
    <form wire:submit="saveRecovery">
        <p class="hc-hint">{{ __('restored_editor.quick_entry_hint') }}</p>
        @foreach($rows as $i => $row)
            <section class="ri-entry-row" wire:key="recovery-row-{{ $i }}" aria-label="{{ __('restored_editor.material') }} {{ $i + 1 }}">
                <div class="ri-row-head"><h2>{{ __('restored_editor.material') }} {{ $i + 1 }}</h2><x-hc.button type="button" variant="ghost" wire:click="removeRow({{ $i }})">{{ __('restored_editor.remove') }}</x-hc.button></div>
                @if($options->isNotEmpty())
                    <x-hc.field class="ri-entry-source" :label="__('restored_editor.purchase')" :for="'rows.'.$i.'.selection'">
                        <select id="rows.{{ $i }}.selection" class="hc-select" wire:model.live="rows.{{ $i }}.selection">
                            <option value="">{{ __('restored_editor.missing_purchase') }}</option>
                            @foreach($options as $option)<option value="{{ $option->source_disposition_id ? 'd:'.$option->source_disposition_id : 'p:'.$option->purchase_id }}" @disabled($option->available_quantity === null || $option->available_quantity <= 0)>{{ $option->item_name }} · {{ __('restored_editor.available') }} {{ $option->available_quantity ?? '—' }}@if($option->source_disposition_id) · {{ __('restored_editor.received') }}@endif</option>@endforeach
                        </select>
                    </x-hc.field>
                @endif
                <div class="ri-entry-core">
                    @if(($row['selection'] ?? '') === '')
                        <x-hc.field :label="__('restored_editor.name')" :for="'rows.'.$i.'.item_name'" :required="true"><input id="rows.{{ $i }}.item_name" class="hc-input" wire:model="rows.{{ $i }}.item_name" autocomplete="off"></x-hc.field>
                        <x-hc.field :label="__('restored_editor.category')" :for="'rows.'.$i.'.category_id'"><select id="rows.{{ $i }}.category_id" class="hc-select" wire:model="rows.{{ $i }}.category_id"><option value="">{{ __('restored_editor.choose_category') }}</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ app()->isLocale('en') && $category->name_en ? $category->name_en : $category->name_ar }}</option>@endforeach</select></x-hc.field>
                    @else
                        @php($chosen = $options->first(fn ($option) => ($option->source_disposition_id ? 'd:'.$option->source_disposition_id : 'p:'.$option->purchase_id) === $row['selection']))
                        <div class="ri-full-field"><strong>{{ $chosen?->item_name }}</strong><p class="hc-hint">{{ __('restored_editor.available') }} {{ $chosen?->available_quantity ?? '—' }}</p></div>
                    @endif
                    <x-hc.field :label="__('restored_editor.recovery_quantity')" :for="'rows.'.$i.'.quantity'" :required="true"><input id="rows.{{ $i }}.quantity" class="hc-input" type="number" min="1" step="1" wire:model="rows.{{ $i }}.quantity"></x-hc.field>
                    <x-hc.field :label="__('restored_editor.recovered_on')" :for="'rows.'.$i.'.recovered_on'"><input id="rows.{{ $i }}.recovered_on" class="hc-input" type="date" wire:model="rows.{{ $i }}.recovered_on"></x-hc.field>
                    <x-hc.field class="ri-entry-description" :label="__('restored_editor.description')" :for="'rows.'.$i.'.description'"><input id="rows.{{ $i }}.description" class="hc-input" wire:model="rows.{{ $i }}.description"></x-hc.field>
                </div>
                <details class="ri-entry-extra" wire:key="recovery-extra-{{ $i }}" @if($errors->has('rows.'.$i.'.purchase*') || $errors->has('rows.'.$i.'.current*')) open @endif>
                    <summary>{{ __('restored_editor.optional_details') }}</summary>
                    @if(($row['selection'] ?? '') === '')
                        <div class="ri-detail-grid">
                            <x-hc.field :label="__('restored_editor.purchase_quantity')" :for="'rows.'.$i.'.purchase_quantity'" :hint="__('restored_editor.purchase_quantity_hint')"><input id="rows.{{ $i }}.purchase_quantity" class="hc-input" type="number" min="1" wire:model="rows.{{ $i }}.purchase_quantity"></x-hc.field>
                            <x-hc.field :label="__('restored_editor.purchase_price')" :for="'rows.'.$i.'.purchase_price'" :hint="__('restored_editor.unknown_price')"><input id="rows.{{ $i }}.purchase_price" class="hc-input" inputmode="decimal" wire:model="rows.{{ $i }}.purchase_price"></x-hc.field>
                            <x-hc.field :label="__('restored_editor.currency')" :for="'rows.'.$i.'.purchase_currency'"><select id="rows.{{ $i }}.purchase_currency" class="hc-select" wire:model="rows.{{ $i }}.purchase_currency"><option value="SYP">SYP</option><option value="USD">USD</option></select></x-hc.field>
                            <x-hc.field :label="__('restored_editor.invoice_number')" :for="'rows.'.$i.'.invoice_number'"><input id="rows.{{ $i }}.invoice_number" class="hc-input" wire:model="rows.{{ $i }}.invoice_number"></x-hc.field>
                            <x-hc.field :label="__('restored_editor.invoice_date')" :for="'rows.'.$i.'.invoice_date'"><input id="rows.{{ $i }}.invoice_date" class="hc-input" type="date" wire:model="rows.{{ $i }}.invoice_date"></x-hc.field>
                            <x-hc.field :label="__('restored_editor.trader')" :for="'rows.'.$i.'.trader_name'"><input id="rows.{{ $i }}.trader_name" class="hc-input" wire:model="rows.{{ $i }}.trader_name"></x-hc.field>
                        </div>
                    @endif
                    @include('restored-items.valuation-fields', ['path' => 'rows.'.$i, 'skipDescription' => true])
                </details>
            </section>
        @endforeach
        <div class="ri-entry-actions"><x-hc.button type="button" variant="secondary" icon="plus" wire:click="addRow">{{ __('restored_editor.add_material') }}</x-hc.button>@if($rows !== [])<x-hc.button type="submit" wire:loading.attr="disabled">{{ __('restored_editor.save_and_view') }}</x-hc.button>@endif</div>
    </form>
@endif
