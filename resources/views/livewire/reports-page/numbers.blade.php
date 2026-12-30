{{-- X5.8 (X8.5b: in place under its block; each change is applied as it is made): the cards of a cards item, or the live numbers of a text or note (ReportItemEditor::numbersDraft()); applied only after the editor
     and ReportDefinition accept them. A live number keeps its key, so the text that shows it keeps working. --}}
@php($cards = ($draft['item'] ?? '') === 'cards')
<div class="rp-editor" wire:key="numbers-{{ $current }}-{{ $j }}" role="group" aria-label="{{ $cards ? __('reports_page.edit_cards') : __('reports_page.edit_numbers') }}">
    @if($draftError)<x-hc.alert type="danger">{{ $draftError }}</x-hc.alert>@endif
    <p class="hc-hint">{{ $cards ? __('reports_page.cards_edit_hint') : __('reports_page.numbers_edit_hint') }}</p>
    @foreach($draft['entries'] as $e => $entry)
        @php($opts = $editOptions['bySource'][$entry['source']] ?? [])
        @php($eid = 'rp-n-'.$e)
        <div class="rp-measure" wire:key="entry-{{ $e }}">
            @if($cards)
                <label class="sr-only" for="{{ $eid }}-label">{{ __('reports_page.card_label') }}</label>
                <input id="{{ $eid }}-label" type="text" class="hc-input" maxlength="120" wire:model.live.blur="draft.entries.{{ $e }}.label" placeholder="{{ __('reports_page.card_label') }}">
            @else
                @php($token = '{'.'{n:'.$entry['key'].'}'.'}')
                <p class="rp-inline"><span class="hc-label">{{ __('reports_page.number_key') }}</span> <code dir="ltr">{{ $token }}</code></p>
            @endif
            <label class="sr-only" for="{{ $eid }}-source">{{ __('reports_page.edit_source') }}</label>
            <select id="{{ $eid }}-source" class="hc-select" wire:model.live="draft.entries.{{ $e }}.source">
                @foreach($editOptions['sources'] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <label class="sr-only" for="{{ $eid }}-type">{{ __('report_builder.measure') }}</label>
            <select id="{{ $eid }}-type" class="hc-select" wire:model.live="draft.entries.{{ $e }}.type">
                @foreach($opts['types'] ?? [] as $type)<option value="{{ $type }}">{{ __('report_builder.measure_'.$type) }}</option>@endforeach
            </select>
            @if(in_array($entry['type'], \App\Support\Datasets\ReportSpec::FIELD_MEASURES, true))
                <label class="sr-only" for="{{ $eid }}-field">{{ __('report_builder.measure_field') }}</label>
                <select id="{{ $eid }}-field" class="hc-select" wire:model.live="draft.entries.{{ $e }}.field">
                    @foreach($opts['measureFields'] ?? [] as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            @endif
            @if(($entry['kept'] ?? 0) > 0)<p class="hc-hint">{{ __('reports_page.measure_conditions_kept', ['count' => $entry['kept']]) }}</p>@endif
            <details class="rp-details" @if(($entry['where']['groups'] ?? []) !== []) open @endif>
                <summary>{{ __('reports_page.conditions') }} ({{ collect($entry['where']['groups'] ?? [])->sum(fn ($g) => count($g['items'])) }})</summary>
                @if(($entry['whereOriginal'] ?? null) !== null && ($entry['filters'] ?? []) !== [])
                    <p class="hc-hint">{{ __('reports_page.conditions_beside', ['count' => count($entry['filters'])]) }}</p>
                @endif
                @include('livewire.reports-page.conditions', ['path' => 'entries.'.$e.'.where', 'tree' => $entry['where'], 'opts' => $opts])
            </details>
            <div><x-hc.button variant="ghost" size="sm" icon="x" wire:click="removeEntry({{ $e }})">{{ __('reports_page.remove') }}</x-hc.button></div>
        </div>
    @endforeach
    <div><x-hc.button variant="ghost" size="sm" icon="plus" wire:click="addEntry">{{ $cards ? __('reports_page.add_card') : __('reports_page.add_number') }}</x-hc.button></div>
    <div class="rp-row">
        <button type="button" class="hc-l-btn" wire:click="applyEdit"><x-hc.icon name="check" :size="17"/>{{ __('reports_page.done') }}</button>
        <x-hc.button variant="ghost" size="sm" wire:click="cancelEdit">{{ __('reports_page.undo') }}</x-hc.button>
    </div>
</div>
