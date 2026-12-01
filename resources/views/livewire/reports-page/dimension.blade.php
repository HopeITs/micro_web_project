{{-- One dimension of the data editor: the rows, a row field within them (X5.7) or the columns; its grain, value groups (X5.8) and bands.
     $path: rows | subrows.<n> | columns; $label; $opts: the choices of the source (fields, values); $remove: index of a row field within, or null. --}}
@php($d = data_get($draft, $path))
@php($id = 'rp-ed-'.str_replace('.', '-', $path))
@php($chosen = $opts['fields'][$d['field']] ?? null)
@php($values = $opts['values'][$d['field']] ?? [])
<div class="rp-dim" wire:key="dim-{{ $path }}">
    <x-hc.field :label="$label" for="{{ $id }}">
        <select id="{{ $id }}" class="hc-select" wire:model.live="draft.{{ $path }}.field">
            @if($path === 'columns')<option value="">{{ __('reports_page.edit_no_columns') }}</option>@endif
            @foreach($opts['fields'] ?? [] as $key => $f)
                <option value="{{ $key }}">{{ $f['label'] }}{{ $f['bands'] ? ' '.__('reports_page.edit_by_bands') : '' }}</option>
            @endforeach
        </select>
    </x-hc.field>
    @if(($d['lost'] ?? '') !== '')
        <x-hc.alert type="warning">{{ __('reports_page.edit_lost_'.$d['lost']) }}</x-hc.alert>
    @endif
    @if($chosen['date'] ?? false)
        <x-hc.field :label="__('report_builder.grain')" for="{{ $id }}-grain">
            <select id="{{ $id }}-grain" class="hc-select" wire:model="draft.{{ $path }}.grain">
                <option value="year">{{ __('report_builder.grain_year') }}</option><option value="month">{{ __('report_builder.grain_month') }}</option>
            </select>
        </x-hc.field>
    @endif
    @if($path !== 'columns')
        <label class="sr-only" for="{{ $id }}-empty-label">{{ __('reports_page.edit_empty_label') }}</label>
        <input id="{{ $id }}-empty-label" type="text" class="hc-input" maxlength="80" wire:model="draft.{{ $path }}.emptyLabel" placeholder="{{ __('reports_page.edit_empty_label') }}">
    @endif
    @if(($chosen['options'] ?? false) && $values !== [])
        @if($d['groups'] !== [])
            <p class="hc-label">{{ __('reports_page.edit_groups') }}</p>
            @php($taken = \App\Services\Reports\Builder\ReportItemEditor::groupOf($d['groups']))
            @foreach($d['groups'] as $g => $group)
                <div class="rp-group" wire:key="{{ $id }}-g{{ $g }}">
                    <div class="rp-cond-head">
                        <label class="sr-only" for="{{ $id }}-g{{ $g }}">{{ __('reports_page.edit_group_label') }}</label>
                        <input id="{{ $id }}-g{{ $g }}" type="text" class="hc-input" maxlength="80" wire:model="draft.{{ $path }}.groups.{{ $g }}.label">
                        <button type="button" class="rp-mini" wire:click="removeGroup('{{ $path }}', {{ $g }})" aria-label="{{ __('reports_page.edit_remove_group') }}" title="{{ __('reports_page.edit_remove_group') }}">✕</button>
                    </div>
                    <div class="rp-values" role="group" aria-label="{{ __('reports_page.edit_group_values', ['group' => $group['label']]) }}">
                        @foreach($values as $value => $valueLabel)
                            @php($other = isset($taken[(string) $value]) && $taken[(string) $value] !== $g)
                            <label class="rp-check" wire:key="{{ $id }}-g{{ $g }}-v{{ $loop->index }}">
                                <input type="checkbox" class="hc-check" value="{{ $value }}" wire:model.live="draft.{{ $path }}.groups.{{ $g }}.values" @disabled($other)>
                                <span>{{ $valueLabel }}@if($other) <small class="rp-state">{{ __('reports_page.edit_in_group', ['group' => $d['groups'][$taken[(string) $value]]['label']]) }}</small>@endif</span>
                            </label>
                        @endforeach
                    </div>
                </div>
            @endforeach
        @endif
        <p class="hc-hint">{{ __('reports_page.edit_groups_hint') }}</p>
        <div class="rp-row">
            <x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addGroup('{{ $path }}')">{{ __('reports_page.edit_add_group') }}</x-hc.button>
            @if($d['groups'] !== [])
                <x-hc.button variant="ghost" size="sm" icon="x" wire:click="clearGroups('{{ $path }}')">{{ __('reports_page.edit_clear_groups') }}</x-hc.button>
            @endif
        </div>
    @endif
    @if($chosen['basis'] ?? false)
        {{-- X6.3: the date the age is counted at --}}
        <x-hc.field :label="__('reports_page.edit_basis')" for="{{ $id }}-basis">
            <select id="{{ $id }}-basis" class="hc-select" wire:model="draft.{{ $path }}.basis">
                <option value="">{{ __('reports_page.edit_basis_request') }}</option>
                <option value="report">{{ __('reports_page.edit_basis_report') }}</option>
            </select>
        </x-hc.field>
    @endif
    @if($chosen['bands'] ?? false)
        <p class="hc-label">{{ __('reports_page.edit_bands') }}</p>
        @foreach($d['bands'] as $b => $band)
            <div class="rp-band" wire:key="band-{{ $path }}-{{ $b }}">
                <input type="number" step="any" class="hc-input" wire:model="draft.{{ $path }}.bands.{{ $b }}.from" placeholder="{{ __('reports_page.edit_band_from') }}" aria-label="{{ __('reports_page.edit_band_from') }}">
                <input type="number" step="any" class="hc-input" wire:model="draft.{{ $path }}.bands.{{ $b }}.to" placeholder="{{ __('reports_page.edit_band_to') }}" aria-label="{{ __('reports_page.edit_band_to') }}">
                <input type="text" class="hc-input" maxlength="80" wire:model="draft.{{ $path }}.bands.{{ $b }}.label" placeholder="{{ __('reports_page.edit_band_label') }}" aria-label="{{ __('reports_page.edit_band_label') }}">
                <button type="button" class="rp-mini" wire:click="removeBand('{{ $path }}', {{ $b }})" aria-label="{{ __('reports_page.remove') }}" title="{{ __('reports_page.remove') }}">✕</button>
            </div>
        @endforeach
        <p class="hc-hint">{{ __('reports_page.edit_bands_hint') }}</p>
        <x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addBand('{{ $path }}')">{{ __('reports_page.edit_add_band') }}</x-hc.button>
    @endif
    @if($remove !== null)
        <div><x-hc.button variant="ghost" size="sm" icon="x" wire:click="removeSubrow({{ $remove }})">{{ __('reports_page.edit_remove_level') }}</x-hc.button></div>
    @endif
</div>
