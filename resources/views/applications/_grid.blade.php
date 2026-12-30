{{--
    One internal grid of the application form, bound to form.grids.<kind>. Expects $kind, $options (per field). X17.5: up to five columns are a
    table (cards on a phone); a row of more columns is one line that says who or what it is and opens its fields (x-form.fold).
--}}
@php($definition = \App\Services\Applications\ApplicationFields::grid($kind))
@php($rows = $form['grids'][$kind] ?? [])
@php($gates = collect($definition['fields'])->pluck('when')->filter()->unique()->all())
@php($labelOf = function (string $field) use ($kind) { $own = __('applications.grid_fields.'.$kind.'.'.$field); return $own !== 'applications.grid_fields.'.$kind.'.'.$field ? $own : (__('people.fields.'.$field) !== 'people.fields.'.$field ? __('people.fields.'.$field) : __('applications.fields.'.$field)); })
@php($long = count($definition['fields']) > 5)
@php($input = fn (int $i, string $field, array $spec) => ['model' => "form.grids.$kind.$i.$field", 'id' => "g-$kind-$i-$field", 'options' => $options[$field] ?? collect(),
    'spec' => ($previousOnly ?? false) && $field === 'status' ? array_merge($spec, ['options' => ['no']]) : $spec,
    'live' => in_array($field, $gates, true) || in_array($kind, ['materials', 'family'], true), 'plainSelect' => true])
@php($relation = fn (array $row) => collect($options['person_id'] ?? [])->firstWhere('id', ($row['person_id'] ?? '') === '' ? 'self' : $row['person_id'])?->relation)
<div class="fm-grid-block" wire:key="grid-{{ $kind }}">
    <div class="fm-grid-head">
        <h3>{{ __('applications.grids.'.$kind) }} <span class="muted num">({{ count($rows) }})</span></h3>
        <x-hc.button size="sm" variant="secondary" icon="plus" wire:click="addRow('{{ $kind }}')" data-changes>{{ __('applications.add_row') }}</x-hc.button>
    </div>
    @if($previousOnly ?? false)<p class="hc-hint">{{ __('applications.gate.previous_only') }}</p>@endif
    @if($rows !== [] && $long)
    <div class="fm-rows">
        @foreach($rows as $i => $row)
        <?php
            // What the closed row says: who or what it is, then the facts that tell two rows apart (never the national number).
            $said = function (string $field) use ($row, $definition, $options): string {
                $value = trim((string) ($row[$field] ?? ''));
                if ($value === '') {
                    return '';
                }

                return match ($definition['fields'][$field]['kind']) {
                    'lookup', 'member' => (string) (collect($options[$field] ?? [])->first(fn ($o) => (string) $o->id === $value)?->label ?? ''),
                    'choice' => __('people.choices.'.$field.'.'.$value),
                    'sex' => __('people.'.$value),
                    'date' => substr($value, 0, 4),
                    default => \Illuminate\Support\Str::limit($value, 40),
                };
            };
        [$names, $facts] = [
            'family' => [['first_name', 'father_name', 'last_name'], ['relation_id', 'birth_date', 'person_state_id']],
            'work_experiences' => [['occupation_id', 'description'], ['status', 'begin_text', 'end_text']],
            'illnesses' => [['person_id', 'illness_id'], ['medical_need_id']],
            'assets' => [['asset_kind_id', 'description'], ['person_id', 'year_text', 'asset_type_id']],
            'aid_sources' => [['aid_source_id'], ['person_id', 'year_text', 'amount_text']],
        ][$kind] ?? [array_slice(array_keys($definition['fields']), 0, 2), []];
        $words = fn (array $fields, string $glue) => implode($glue, array_filter(array_map($said, $fields)));
        ?>
        <x-form.fold class="fm-row" wire:key="grid-{{ $kind }}-{{ $row['id'] ?? 'n' }}-{{ $i }}" data-grid-row="{{ $kind }}"
            :title="($i + 1).'. '.($words($names, $kind === 'family' ? ' ' : ' · ') ?: __('forms.page.empty'))" :note="$words($facts, ' · ')" :open="empty($row['id'])">
            <div class="fm-grid">
            @foreach($definition['fields'] as $field => $spec)
                @if(isset($spec['when']) && ($row[$spec['when']] ?? '') !== '1')
                    <x-form.field :label="$labelOf($field)" :spec="$spec" read value="—" class="is-closed" :title="__('applications.gate.column', ['question' => __('people.fields.'.$spec['when'])])"/>
                @else
                    <x-form.field :label="$labelOf($field)" :for="'g-'.$kind.'-'.$i.'-'.$field" :spec="$spec" :required="$spec['required'] ?? false" :error="$errors->first('form.grids.'.$kind.'.'.$i.'.'.$field)">
                        @include('people._input', $input($i, $field, $spec))
                    </x-form.field>
                @endif
                @if($field === 'person_id')<x-form.field :label="__('applications.relation')" size="s" read :value="$relation($row)"/>@endif
            @endforeach
            </div>
            <div class="fm-row-acts">
                @if($kind === 'family' && app(\App\Services\Identity\IdentityReviewService::class)->enabled())@include('people._id-scan-button', ['target' => 'family-'.$i])@endif
                <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" data-changes wire:click="removeRow('{{ $kind }}', {{ $i }})" wire:confirm="{{ __('people.confirm_delete_row') }}"><x-hc.icon name="x" :size="16"/>{{ __('applications.remove_row') }}</button>
            </div>
        </x-form.fold>
        @endforeach
    </div>
    @elseif($rows !== [])
    <div class="hc-table-wrap"><table class="hc-table stack fm-table" data-smart="off">
        <thead><tr>@foreach($definition['fields'] as $field => $spec)<th>{{ $labelOf($field) }}@if($spec['required'] ?? false)<span class="req" aria-hidden="true">*</span>@endif</th>@if($field === 'person_id')<th>{{ __('applications.relation') }}</th>@endif @endforeach@if($kind === 'materials')<th>{{ __('applications.budget.row_total') }}</th>@endif<th></th></tr></thead>
        <tbody>
        @foreach($rows as $i => $row)
            <tr wire:key="grid-{{ $kind }}-{{ $row['id'] ?? 'n' }}-{{ $i }}">
                @foreach($definition['fields'] as $field => $spec)
                    <td data-label="{{ $labelOf($field) }}" @class(['fm-wide' => in_array($spec['kind'], ['textarea', 'lookup', 'member'], true)])>
                        @if(isset($spec['when']) && ($row[$spec['when']] ?? '') !== '1')
                            <span class="muted" title="{{ __('applications.gate.column', ['question' => __('people.fields.'.$spec['when'])]) }}">—</span>
                        @else
                        @include('people._input', $input($i, $field, $spec))
                        @endif
                        @error("form.grids.$kind.$i.$field")<p class="hc-error">{{ $message }}</p>@enderror
                    </td>
                    @if($field === 'person_id')<td data-label="{{ __('applications.relation') }}">{{ $relation($row) }}</td>@endif
                @endforeach
                @if($kind === 'materials')@php($n = fn ($v) => is_numeric(str_replace(',', '', (string) $v)) ? str_replace(',', '', (string) $v) : '0')<td data-label="{{ __('applications.budget.row_total') }}"><strong class="num">{{ rtrim(rtrim(number_format((float) bcmul($n($row['quantity'] ?? ''), $n($row['price'] ?? ''), 4), 4, '.', ','), '0'), '.') }}</strong></td>@endif
                <td class="fm-x"><button type="button" class="hc-icon-btn" data-changes wire:click="removeRow('{{ $kind }}', {{ $i }})" wire:confirm="{{ __('people.confirm_delete_row') }}" aria-label="{{ __('applications.remove_row') }}" title="{{ __('applications.remove_row') }}"><x-hc.icon name="x" :size="16"/></button></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @endif
    @if($kind === 'family' && str_starts_with($idReading['target'] ?? $idScanTarget, 'family-'))
        @include('people._id-scan-review')
    @endif
</div>
