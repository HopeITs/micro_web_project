{{-- Adding: the project first (the head then says which it is), then one row per material and one save bar; saving returns to the list. --}}
@if(! $project)
    <section class="hc-card fm-section" aria-labelledby="ri-choose-title" data-form-skip>
        <h2 id="ri-choose-title">{{ __('restored_editor.choose_project') }}</h2>
        <div class="fm-pick"><x-hc.field :label="__('restored_editor.search_project')" for="search"><input class="hc-input" id="search" wire:model.live.debounce.300ms="search" autocomplete="off" autofocus></x-hc.field></div>
        @if($projectResults !== [])
            <div class="ri-project-results" aria-label="{{ __('restored_editor.search_project') }}">
                @foreach($projectResults as $result)
                    <button type="button" class="ri-project-option" wire:click="chooseProject({{ $result['project'] }})"><strong>{{ $result['title'] }}</strong><small>{{ $result['meta'] }}</small></button>
                @endforeach
            </div>
        @endif
    </section>
@else
    <div x-data="formPage()" x-on:recovery-cleared.window="touched = false">
    <form wire:submit="saveRecovery" class="fm-with-bar">
        <section class="hc-card fm-section" aria-labelledby="ri-rows-title">
            <h2 id="ri-rows-title">{{ __('restored_editor.material') }}@if($rows !== []) <span class="muted num">({{ count($rows) }})</span>@endif</h2>
            {{-- the head shortens a long project name --}}
            @if(mb_strlen((string) ($project->name ?? '')) > 70)<p class="hc-hint" dir="auto">{{ $project->name }}</p>@endif
            <p class="hc-hint">{{ __('restored_editor.quick_entry_hint') }}</p>
            <div class="ri-rows">
            @foreach($rows as $i => $row)
                <div class="ri-entry-row" wire:key="recovery-row-{{ $i }}" role="group" aria-label="{{ __('restored_editor.material') }} {{ $i + 1 }}">
                    <div class="ri-row-head"><h3>{{ __('restored_editor.material') }} {{ $i + 1 }}</h3><x-hc.button type="button" variant="ghost" size="sm" wire:click="removeRow({{ $i }})">{{ __('restored_editor.remove') }}</x-hc.button></div>
                    @if($options->isNotEmpty())
                        <x-hc.field class="ri-entry-source" :label="__('restored_editor.purchase')" :for="'rows.'.$i.'.selection'" :error="$errors->first('rows.'.$i.'.purchase_id') ?: $errors->first('rows.'.$i.'.source_disposition_id')">
                            <select id="rows.{{ $i }}.selection" class="hc-select" wire:model.live="rows.{{ $i }}.selection">
                                <option value="">{{ __('restored_editor.missing_purchase') }}</option>
                                @foreach($options as $option)<option value="{{ $option->source_disposition_id ? 'd:'.$option->source_disposition_id : 'p:'.$option->purchase_id }}" @disabled($option->available_quantity === null || $option->available_quantity <= 0)>{{ $option->item_name }} · {{ __('restored_editor.available') }} {{ $option->available_quantity ?? '—' }}@if($option->source_disposition_id) · {{ __('restored_editor.received') }}@endif</option>@endforeach
                            </select>
                        </x-hc.field>
                    @endif
                    <div class="ri-entry-core">
                        @if(($row['selection'] ?? '') === '')
                            <x-hc.field :label="__('restored_editor.name')" :for="'rows.'.$i.'.item_name'" :required="true" :error="$errors->first('rows.'.$i.'.item_name')"><input id="rows.{{ $i }}.item_name" class="hc-input" wire:model="rows.{{ $i }}.item_name" autocomplete="off"></x-hc.field>
                            <x-hc.field :label="__('restored_editor.category')" :for="'rows.'.$i.'.category_id'" :error="$errors->first('rows.'.$i.'.category_id')"><select id="rows.{{ $i }}.category_id" class="hc-select" wire:model="rows.{{ $i }}.category_id"><option value="">{{ __('restored_editor.choose_category') }}</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ app()->isLocale('en') && $category->name_en ? $category->name_en : $category->name_ar }}</option>@endforeach</select></x-hc.field>
                        @else
                            @php($chosen = $options->first(fn ($option) => ($option->source_disposition_id ? 'd:'.$option->source_disposition_id : 'p:'.$option->purchase_id) === $row['selection']))
                            <div class="ri-chosen"><strong>{{ $chosen?->item_name }}</strong><p class="hc-hint">{{ __('restored_editor.available') }} {{ $chosen?->available_quantity ?? '—' }}</p></div>
                        @endif
                        <x-hc.field :label="__('restored_editor.recovery_quantity')" :for="'rows.'.$i.'.quantity'" :required="true" :error="$errors->first('rows.'.$i.'.quantity')"><input id="rows.{{ $i }}.quantity" class="hc-input" type="number" min="1" step="1" wire:model="rows.{{ $i }}.quantity"></x-hc.field>
                        <x-hc.field :label="__('restored_editor.recovered_on')" :for="'rows.'.$i.'.recovered_on'" :error="$errors->first('rows.'.$i.'.recovered_on')"><input id="rows.{{ $i }}.recovered_on" class="hc-input" type="date" wire:model="rows.{{ $i }}.recovered_on"></x-hc.field>
                        <x-hc.field class="ri-entry-description" :label="__('restored_editor.description')" :for="'rows.'.$i.'.description'" :error="$errors->first('rows.'.$i.'.description')"><input id="rows.{{ $i }}.description" class="hc-input" wire:model="rows.{{ $i }}.description"></x-hc.field>
                    </div>
                    <x-form.fold class="ri-entry-extra" wire:key="recovery-extra-{{ $i }}" :title="__('restored_editor.optional_details')" :open="$errors->has('rows.'.$i.'.purchase*') || $errors->has('rows.'.$i.'.current*')">
                        @if(($row['selection'] ?? '') === '')
                            <div class="ri-detail-grid">
                                <x-hc.field :label="__('restored_editor.purchase_quantity')" :for="'rows.'.$i.'.purchase_quantity'" :hint="__('restored_editor.purchase_quantity_hint')" :error="$errors->first('rows.'.$i.'.purchase_quantity')"><input id="rows.{{ $i }}.purchase_quantity" class="hc-input" type="number" min="1" wire:model="rows.{{ $i }}.purchase_quantity"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.purchase_price')" :for="'rows.'.$i.'.purchase_price'" :hint="__('restored_editor.unknown_price')" :error="$errors->first('rows.'.$i.'.purchase_price')"><input id="rows.{{ $i }}.purchase_price" class="hc-input" inputmode="decimal" wire:model="rows.{{ $i }}.purchase_price"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.currency')" :for="'rows.'.$i.'.purchase_currency'" :error="$errors->first('rows.'.$i.'.purchase_currency')"><select id="rows.{{ $i }}.purchase_currency" class="hc-select" wire:model="rows.{{ $i }}.purchase_currency"><option value="SYP">SYP</option><option value="USD">USD</option></select></x-hc.field>
                                <x-hc.field :label="__('restored_editor.invoice_number')" :for="'rows.'.$i.'.invoice_number'" :error="$errors->first('rows.'.$i.'.invoice_number')"><input id="rows.{{ $i }}.invoice_number" class="hc-input" wire:model="rows.{{ $i }}.invoice_number"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.invoice_date')" :for="'rows.'.$i.'.invoice_date'" :error="$errors->first('rows.'.$i.'.invoice_date')"><input id="rows.{{ $i }}.invoice_date" class="hc-input" type="date" wire:model="rows.{{ $i }}.invoice_date"></x-hc.field>
                                <x-hc.field :label="__('restored_editor.trader')" :for="'rows.'.$i.'.trader_name'" :error="$errors->first('rows.'.$i.'.trader_name')"><input id="rows.{{ $i }}.trader_name" class="hc-input" wire:model="rows.{{ $i }}.trader_name"></x-hc.field>
                            </div>
                        @endif
                        @include('restored-items.valuation-fields', ['path' => 'rows.'.$i, 'errorPath' => 'rows.'.$i, 'skipDescription' => true])
                    </x-form.fold>
                </div>
            @endforeach
            </div>
        </section>
        <x-form.bar>
            <x-hc.button type="button" variant="secondary" icon="plus" wire:click="addRow" data-changes>{{ __('restored_editor.add_material') }}</x-hc.button>
            @if($rows !== [])<x-hc.button type="submit" wire:loading.attr="disabled" wire:target="saveRecovery">{{ __('restored_editor.save_and_view') }}</x-hc.button>@endif
        </x-form.bar>
    </form>
    </div>
@endif
