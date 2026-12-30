{{--
    One person sub-table in the look of X17.5: text until "Edit", one action at the end of a row (delete is inside the edit). Up to five
    columns are a table; a row of more columns is one line that says what it is and opens its fields (x-form.fold).
--}}
<div @if($editable) x-data="formPage({ scoped: true })" x-on:person-add.window="if ($event.detail === '{{ $kind }}') $wire.set('adding', true)" @endif>
    @php
        $gates = collect($fields)->pluck('when')->filter()->unique()->all();
        $show = function ($row, $field, $spec) {
            return match ($spec['kind']) {
                'lookup' => $row->{$field.'_label'} ?? '—',
                'bool' => $row->{$field} === null ? '—' : ($row->{$field} ? __('people.yes') : __('people.no')),
                'decimal' => $row->{$field} === null ? '—' : number_format((float) $row->{$field}),
                'choice' => filled($row->{$field}) ? __('people.choices.'.$field.'.'.$row->{$field}) : '—',
                default => filled($row->{$field}) ? $row->{$field} : '—',
            };
        };
        $long = count($fields) > 5;
        // What the closed line of a long row says: what it is, then the facts that tell two rows apart.
        [$names, $facts] = [
            'work_experiences' => [['occupation_id'], ['status', 'begin_text', 'end_text']],
            'illnesses' => [['illness_id'], ['medical_need_id']],
            'assets' => [['asset_kind_id', 'description'], ['year_text', 'asset_type_id']],
        ][$kind] ?? [array_slice(array_keys($fields), 0, 1), []];
        $words = fn ($row, array $list) => implode(' · ', array_filter(array_map(function ($f) use ($row, $fields, $show) {
            $text = (string) $show($row, $f, $fields[$f]);

            return $text === '—' ? '' : \Illuminate\Support\Str::limit($text, 40);
        }, $list)));
        $remove = fn (int $id) => 'remove('.$id.')';
    @endphp
    <section class="hc-card fm-section" aria-labelledby="pd-{{ $kind }}-title">
        <h2 id="pd-{{ $kind }}-title">{{ __('people.details.'.$kind) }} <span class="muted num">({{ $rows->count() }})</span></h2>
        @if($rows->isEmpty() && ! $adding)<p class="muted">{{ __('people.no_rows') }}</p>@endif
        @if($rows->isNotEmpty() && $long)
        <div class="fm-rows">
            @foreach($rows as $row)
            <x-form.fold class="fm-row" wire:key="{{ $kind }}-{{ $row->id }}" :title="$words($row, $names) ?: __('forms.page.empty')" :note="$words($row, $facts)" :open="$editing === (int) $row->id">
                <div class="fm-grid">
                @foreach($fields as $field => $spec)
                    @if($editing !== (int) $row->id)
                        <x-form.field :label="__('people.fields.'.$field)" :spec="$spec" read :value="$show($row, $field, $spec)"/>
                    @elseif(isset($spec['when']) && ($edit[$spec['when']] ?? '') !== '1')
                        <x-form.field :label="__('people.fields.'.$field)" :spec="$spec" read value="—"/>
                    @else
                        <x-form.field :label="__('people.fields.'.$field)" :for="$kind.'-e-'.$field" :spec="$spec" :required="$spec['required'] ?? false" :error="$errors->first('edit.'.$field)">
                            @include('people._input', ['model' => 'edit.'.$field, 'id' => $kind.'-e-'.$field, 'options' => $options[$field] ?? collect(), 'live' => in_array($field, $gates, true)])
                        </x-form.field>
                    @endif
                @endforeach
                </div>
                @if($editable)
                <div class="fm-row-acts">
                    @if($editing === (int) $row->id)
                        <button type="button" class="hc-pf-link fm-danger" wire:click="{{ $remove((int) $row->id) }}" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('people.delete') }}</button>
                        <x-hc.button size="sm" variant="ghost" wire:click="cancel">{{ __('people.cancel') }}</x-hc.button>
                        <x-hc.button size="sm" variant="secondary" icon="check" wire:click="saveEdit">{{ __('people.save') }}</x-hc.button>
                    @else
                        <button type="button" class="hc-pf-link" wire:click="startEdit({{ $row->id }})">{{ __('people.edit') }}</button>
                    @endif
                </div>
                @endif
            </x-form.fold>
            @endforeach
        </div>
        @elseif($rows->isNotEmpty())
        <div class="hc-table-wrap"><table class="hc-table stack fm-table" data-smart="off">
            <thead><tr>@foreach($fields as $field => $spec)<th>{{ __('people.fields.'.$field) }}</th>@endforeach @if($editable)<th></th>@endif</tr></thead>
            <tbody>
            @foreach($rows as $row)
                @if($editing === (int) $row->id)
                <tr wire:key="{{ $kind }}-{{ $row->id }}-edit">
                    @foreach($fields as $field => $spec)
                    <td data-label="{{ __('people.fields.'.$field) }}">
                        @if(isset($spec['when']) && ($edit[$spec['when']] ?? '') !== '1')<span class="muted">—</span>@else
                        @include('people._input', ['model' => 'edit.'.$field, 'id' => $kind.'-e-'.$field, 'options' => $options[$field] ?? collect(), 'live' => in_array($field, $gates, true)])
                        @endif
                        @error('edit.'.$field)<p class="hc-error">{{ $message }}</p>@enderror
                    </td>
                    @endforeach
                    <td class="fm-acts-cell">
                        <x-hc.button size="sm" variant="secondary" icon="check" wire:click="saveEdit">{{ __('people.save') }}</x-hc.button>
                        <x-hc.button size="sm" variant="ghost" wire:click="cancel">{{ __('people.cancel') }}</x-hc.button>
                        <button type="button" class="hc-pf-link fm-danger" wire:click="{{ $remove((int) $row->id) }}" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('people.delete') }}</button>
                    </td>
                </tr>
                @else
                <tr wire:key="{{ $kind }}-{{ $row->id }}">
                    @foreach($fields as $field => $spec)<td data-label="{{ __('people.fields.'.$field) }}">{{ $show($row, $field, $spec) }}</td>@endforeach
                    @if($editable)<td class="fm-acts-cell"><button type="button" class="hc-pf-link" wire:click="startEdit({{ $row->id }})">{{ __('people.edit') }}</button></td>@endif
                </tr>
                @endif
            @endforeach
            </tbody>
        </table></div>
        @endif
        @if($editable)
            @if($adding)
            <form wire:submit="add" class="fm-inset">
                <div class="fm-grid">
                @foreach($fields as $field => $spec)
                    @continue(isset($spec['when']) && ($draft[$spec['when']] ?? '') !== '1')
                    <x-form.field :label="__('people.fields.'.$field)" :for="$kind.'-d-'.$field" :spec="$spec" :required="$spec['required'] ?? false" :error="$errors->first('draft.'.$field)">
                        @include('people._input', ['model' => 'draft.'.$field, 'id' => $kind.'-d-'.$field, 'options' => $options[$field] ?? collect(), 'live' => in_array($field, $gates, true)])
                    </x-form.field>
                @endforeach
                </div>
                <div class="fm-inline"><x-hc.button type="submit" variant="secondary" size="sm" icon="check">{{ __('people.add_row') }}</x-hc.button><x-hc.button size="sm" variant="ghost" wire:click="cancel">{{ __('people.cancel') }}</x-hc.button></div>
            </form>
            @else
            <div><x-hc.button size="sm" variant="secondary" icon="plus" wire:click="$set('adding', true)">{{ __('people.add_row') }}</x-hc.button></div>
            @endif
        @endif
    </section>
</div>
