@php
    $locale = app()->getLocale();
    $selected = collect($scans)->first(fn ($s) => (int) $s->id === (int) $attachmentId);
    $url = $selected ? route('attachments.file', ['locale' => $locale, 'attachment' => $selected->id]) : null;
    $isPdf = $selected && strtolower((string) $selected->extension) === 'pdf';
    $errorKey = $error === null ? null : (str_starts_with($error, 'http_') ? 'http' : $error);
@endphp
{{-- X17.5: the image beside the proposed values, one save bar once something was read. Nothing is written before "Save". --}}
<div class="fm-form" x-data="formPage()">
    <x-form.head :title="__('identity.title')">
        <x-slot:facts><li><strong dir="auto">{{ \App\Services\People\PeopleService::fullName($person) }}</strong></li></x-slot:facts>
        <x-hc.button variant="secondary" :href="route('people.show', ['locale' => $locale, 'person' => $person->id])">{{ __('people.back') }}</x-hc.button>
    </x-form.head>
    <p class="fm-note">{{ __('identity.intro') }}</p>

    @if(! $enabled)
        <x-hc.alert type="warning" :title="__('identity.disabled_title')">{{ __('identity.disabled.'.$driver) }}</x-hc.alert>
    @endif
    @if($errorKey)<x-hc.alert type="danger">{{ __('identity.errors.'.$errorKey) }}</x-hc.alert>@endif
    @if($problems !== [])
        <x-hc.alert type="danger">@foreach($problems as $problem){{ $problem }}@if(! $loop->last)<br>@endif @endforeach</x-hc.alert>
    @endif

    @if($scans === [])
        <x-hc.empty :title="__('identity.no_scans')" icon="file"/>
    @else
    <div class="idr">
        <section class="hc-card fm-section" data-form-skip>
            <h2>{{ __('identity.scan') }}</h2>
            <div class="hc-field">
                <label class="hc-label" for="scan">{{ __('identity.scan') }}</label>
                <select id="scan" class="hc-select" wire:model.live="attachmentId">
                    @foreach($scans as $scan)<option value="{{ $scan->id }}">{{ $scan->original_name ?: '#'.$scan->id }}{{ $scan->is_id ? ' · '.__('identity.is_id') : '' }}</option>@endforeach
                </select>
            </div>
            @if(count($scans) > 1)
                <div class="hc-field">
                    <label class="hc-label" for="scan-back">{{ __('identity.other_side') }}</label>
                    <select id="scan-back" class="hc-select" wire:model.live="backId">
                        <option value="">—</option>
                        @foreach($scans as $scan)@if((int) $scan->id !== (int) $attachmentId)<option value="{{ $scan->id }}">{{ $scan->original_name ?: '#'.$scan->id }}{{ $scan->is_id ? ' · '.__('identity.is_id') : '' }}</option>@endif@endforeach
                    </select>
                </div>
            @endif
            @if($url)
                @if($isPdf)<iframe src="{{ $url }}" title="{{ __('identity.scan') }}" style="width:100%;height:70vh;border:1px solid var(--line);border-radius:var(--radius-sm);background:#fff"></iframe>
                @else<img src="{{ $url }}" alt="{{ __('identity.scan') }}" style="width:100%;max-height:72vh;object-fit:contain;border:1px solid var(--line);border-radius:var(--radius-sm);background:#fff">@endif
            @endif
        </section>

        <div class="fm-with-bar">
        <section class="hc-card fm-section">
            <h2>{{ __('identity.title') }}</h2>
            <p class="muted">{{ $local ? __('identity.privacy_local') : __('identity.privacy') }} <strong>{{ __('identity.engines.'.$driver) }}</strong></p>
            <div class="fm-inline">
                <x-hc.button type="button" icon="id" :variant="$reading === [] ? 'primary' : 'secondary'" wire:click="read" wire:loading.attr="disabled" wire:target="read" :disabled="! $enabled || $remaining === 0">{{ $reading === [] ? __('identity.read') : __('identity.read_again') }}</x-hc.button>
                <span class="muted" wire:loading wire:target="read">{{ __('identity.reading') }}</span>
                @if($remaining !== null)<span class="muted">{{ __('identity.remaining', ['count' => $remaining]) }}</span>@endif
            </div>

            @if($reading !== [])
                <p><strong>{{ __('identity.document_type') }}:</strong> {{ __('identity.types.'.$reading['type']) }}</p>
                @if(($reading['notes'] ?? '') !== '')<p class="muted">{{ __('identity.notes') }}: {{ $reading['notes'] }}</p>@endif
                <p class="muted">{{ __('identity.check_hint') }}</p>
                <div class="hc-table-wrap">
                    <table class="hc-table stack fm-table idr-table" data-smart="off">
                        <thead><tr><th>{{ __('identity.col_field') }}</th><th>{{ __('identity.col_read') }}</th><th>{{ __('identity.col_conf') }}</th><th>{{ __('identity.col_use') }}</th></tr></thead>
                        <tbody>
                        @foreach(\App\Services\Identity\IdCardReader::FIELDS as $field)
                            @php($read = $reading['fields'][$field])
                            <tr>
                                <td data-label="{{ __('identity.col_field') }}">{{ __('people.fields.'.$field) }}</td>
                                <td data-label="{{ __('identity.col_read') }}">
                                    @if($field === 'sex')
                                        <select class="hc-select" wire:model="values.sex"><option value="">—</option><option value="male">{{ __('people.male') }}</option><option value="female">{{ __('people.female') }}</option></select>
                                    @else
                                        <input class="hc-input" @if($field === 'birth_date') type="date" @else type="text" dir="auto" @endif wire:model="values.{{ $field }}" maxlength="100" aria-label="{{ __('people.fields.'.$field) }}">
                                    @endif
                                    <div class="muted">{{ __('identity.col_now') }}: @if($currentValues[$field] !== '')<bdi class="num">{{ $field === 'sex' ? __('people.'.$currentValues[$field]) : $currentValues[$field] }}</bdi>@else—@endif</div>
                                    @if($read['alternatives'] !== [])
                                        <div class="muted">{{ __('identity.alternatives') }}:
                                            @foreach($read['alternatives'] as $alt)<button type="button" class="hc-chip" wire:click="pick('{{ $field }}', @js($alt))"><bdi>{{ $alt }}</bdi></button>@endforeach</div>
                                    @endif
                                    @if($read['warning'])<div class="fm-danger">{{ __('identity.warnings.'.$read['warning']) }}</div>@endif
                                </td>
                                <td data-label="{{ __('identity.col_conf') }}">@if($read['confidence'] !== 'high')<x-hc.icon name="warning" :size="14"/> @endif{{ __('identity.confidence.'.$read['confidence']) }}</td>
                                <td data-label="{{ __('identity.col_use') }}"><input type="checkbox" wire:model="use.{{ $field }}" aria-label="{{ __('identity.col_use') }}: {{ __('people.fields.'.$field) }}"></td>
                            </tr>
                        @endforeach
                        @foreach(['nationality', 'id_document_type'] as $field)
                            <tr>
                                <td data-label="{{ __('identity.col_field') }}">{{ __('people.fields.'.$field) }}</td>
                                <td data-label="{{ __('identity.col_read') }}"><select class="hc-select" wire:model="values.{{ $field }}"><option value="">—</option>@foreach(\App\Services\People\PersonFields::personFlat()[$field]['options'] as $code)<option value="{{ $code }}">{{ __('people.choices.'.$field.'.'.$code) }}</option>@endforeach</select><div class="muted">{{ __('identity.col_now') }}: @if($currentValues[$field] !== ''){{ __('people.choices.'.$field.'.'.$currentValues[$field]) }}@else—@endif</div></td>
                                <td data-label="{{ __('identity.col_conf') }}"></td>
                                <td data-label="{{ __('identity.col_use') }}"><input type="checkbox" wire:model="use.{{ $field }}" aria-label="{{ __('identity.col_use') }}: {{ __('people.fields.'.$field) }}"></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
        @if($reading !== [])
        <x-form.bar>
            <x-slot:state>{{ __('forms.page.unsaved') }}</x-slot:state>
            @if($needsConfirm)<x-hc.button type="button" variant="secondary" wire:click="save(true)">{{ __('identity.save_anyway') }}</x-hc.button>@endif
            <x-hc.button type="button" icon="check" wire:click="save">{{ __('identity.save') }}</x-hc.button>
        </x-form.bar>
        @endif
        </div>
    </div>
    @endif
</div>
