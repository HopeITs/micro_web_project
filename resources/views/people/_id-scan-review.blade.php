{{-- The values read from the chosen scan, to check beside the image before they go into the fields. --}}
<div style="margin-block-start:12px">
    @if($idScanError !== '')
        <x-hc.alert type="danger">{{ __('identity.errors.'.$idScanError) }}</x-hc.alert>
    @elseif($idScanDone)
        <x-hc.alert type="success">{{ __('identity.applied') }}</x-hc.alert>
    @elseif($idReading !== [])
        @php($reading = $idReading['reading'])
        @php($sides = $idFiles[$idReading['target']] ?? [])
        @php($tone = ['high' => 'ok', 'medium' => 'warn', 'low' => 'danger'])
        <x-hc.card :title="__('identity.document_type').': '.__('identity.types.'.$reading['type'])">
            <p class="muted" style="font-size:.85rem;margin-block:0 10px">{{ __('identity.check_hint') }}</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-block-end:12px">
                @foreach($sides as $scan)
                    @if(is_object($scan) && $scan->isPreviewable() && ! str_ends_with(strtolower($scan->getClientOriginalName()), '.pdf'))
                        <img src="{{ $scan->temporaryUrl() }}" alt="{{ __('identity.scan') }}" style="flex:1 1 280px;min-width:0;max-height:360px;object-fit:contain;border:1px solid var(--line);border-radius:var(--radius-sm)">
                    @endif
                @endforeach
            </div>
            <div class="hc-table-wrap">
                <table class="hc-table stack">
                    <thead><tr><th>{{ __('identity.col_field') }}</th><th>{{ __('identity.col_read') }}</th><th>{{ __('identity.col_conf') }}</th><th>{{ __('identity.col_use') }}</th></tr></thead>
                    <tbody>
                    @foreach($idReading['values'] as $field => $value)
                        @php($read = $reading['fields'][$field] ?? null)
                        <tr wire:key="id-{{ $idReading['target'] }}-{{ $field }}">
                            <td data-label="{{ __('identity.col_field') }}">{{ __('people.fields.'.$field) }}</td>
                            <td data-label="{{ __('identity.col_read') }}">
                                @if($field === 'sex')
                                    <select class="hc-select" wire:model="idReading.values.sex"><option value="">—</option><option value="male">{{ __('people.male') }}</option><option value="female">{{ __('people.female') }}</option></select>
                                @elseif($read === null)
                                    <select class="hc-select" wire:model="idReading.values.{{ $field }}"><option value="">—</option>@foreach(\App\Services\People\PersonFields::personFlat()[$field]['options'] as $code)<option value="{{ $code }}">{{ __('people.choices.'.$field.'.'.$code) }}</option>@endforeach</select>
                                @else
                                    <input class="hc-input" type="text" dir="auto" maxlength="100" wire:model="idReading.values.{{ $field }}" aria-label="{{ __('people.fields.'.$field) }}">
                                    @if($read['alternatives'] !== [])
                                        <div class="muted" style="font-size:.8rem;margin-block-start:4px">{{ __('identity.alternatives') }}:
                                            @foreach($read['alternatives'] as $alt)<button type="button" class="hc-chip" wire:click="pickIdValue('{{ $field }}', @js($alt))"><bdi>{{ $alt }}</bdi></button>@endforeach</div>
                                    @endif
                                    @if($read['warning'])<div style="font-size:.8rem;color:var(--danger)">{{ __('identity.warnings.'.$read['warning']) }}</div>@endif
                                @endif
                            </td>
                            <td data-label="{{ __('identity.col_conf') }}">@if($read)<x-hc.badge :tone="$tone[$read['confidence']]">{{ __('identity.confidence.'.$read['confidence']) }}</x-hc.badge>@endif</td>
                            <td data-label="{{ __('identity.col_use') }}"><input type="checkbox" wire:model="idReading.use.{{ $field }}" style="width:20px;height:20px" aria-label="{{ __('identity.col_use') }}: {{ __('people.fields.'.$field) }}"></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div style="display:flex;gap:10px;margin-block-start:12px;flex-wrap:wrap">
                <x-hc.button type="button" icon="check" wire:click="applyIdScan">{{ __('identity.apply') }}</x-hc.button>
                <x-hc.button type="button" variant="ghost" wire:click="cancelIdScan">{{ __('identity.cancel') }}</x-hc.button>
            </div>
        </x-hc.card>
    @endif
</div>
