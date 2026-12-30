{{-- X17.6: one list. Adding is folded until asked for; a row has one action (edit), and hide and delete are inside the edited row. --}}
<div class="st-lkp hc-l">
    @php
        $en = app()->getLocale() === 'en';
        $fields = $definition['fields'];
        $label = fn ($o) => $o ? ($en && $o->name_en ? $o->name_en : $o->name_ar) : '';
        $err = fn ($key) => $errors->first($key);
        $word = fn ($row, $field, $spec) => match ($spec['kind']) { 'parent' => $row->{$field.'_name'} ?? '—', 'choice' => $row->{$field} ? __('lookups.choices.'.$field.'.'.$row->{$field}) : '—', default => $row->{$field} ?: '—' };
        $columns = ['name_ar' => ['label' => __('lookups.name_ar'), 'kind' => 'text'], 'name_en' => ['label' => __('lookups.name_en'), 'kind' => 'text']];
        foreach ($fields as $field => $_) {
            $columns[$field] = ['label' => __('lookups.fields.'.$field), 'kind' => 'text'];
        }
        $columns += ['used' => ['label' => __('lookups.used'), 'kind' => 'number'], 'status' => ['label' => __('lookups.status'), 'kind' => 'text']];
        $span = count($columns) + ($editable ? 1 : 0);
    @endphp

    @if($definition['city'])
    <div class="hc-l-tabs adm-tabs" role="group" aria-label="{{ __('lookups.city') }}">
        @foreach($cities as $c)
            <button type="button" class="hc-l-tab" wire:click="selectCity({{ $c->id }})" aria-pressed="{{ (int) $c->id === $city ? 'true' : 'false' }}">{{ $en ? $c->name_en : $c->name_ar }} <bdi class="adm-city-code">{{ $c->code }}</bdi></button>
        @endforeach
    </div>
    @endif

    @if(! $editable)<p class="fm-note"><x-hc.icon name="lock" :size="18"/>{{ __('lookups.read_only_hint') }}</p>@endif
    @if($message !== '')<x-hc.alert :type="$tone" role="status">{{ $message }}</x-hc.alert>@endif

    @if($editable)
    <x-form.fold :title="__('lookups.add_title')" class="fm-panel" data-lookup-add>
        <form wire:submit="create">
            <div class="fm-grid">
                <x-form.field :label="__('lookups.name_ar')" for="draft-name_ar" size="m" :required="true" :error="$err('draft.name_ar')"><input class="hc-input" id="draft-name_ar" wire:model="draft.name_ar" maxlength="255" autocomplete="off"></x-form.field>
                <x-form.field :label="__('lookups.name_en')" for="draft-name_en" size="m" :error="$err('draft.name_en')"><input class="hc-input ltr" id="draft-name_en" wire:model="draft.name_en" maxlength="255" autocomplete="off" dir="ltr"></x-form.field>
                @foreach($fields as $field => $spec)
                    <x-form.field :label="__('lookups.fields.'.$field)" :for="'draft-'.$field" size="m" :required="$spec['required']" :error="$err('draft.'.$field)">
                        @if($spec['kind'] === 'parent')
                            @if(count($options[$field]) > 8)<x-hc.combo :id="'draft-'.$field" :options="$options[$field]->map(fn ($o) => (object) ['id' => $o->id, 'label' => $label($o)])" wire:model="draft.{{ $field }}"/>@else
                            <select class="hc-select" id="draft-{{ $field }}" wire:model="draft.{{ $field }}"><option value="">{{ __('lookups.choose') }}</option>@foreach($options[$field] as $o)<option value="{{ $o->id }}">{{ $label($o) }}</option>@endforeach</select>@endif
                        @elseif($spec['kind'] === 'choice')
                            <select class="hc-select" id="draft-{{ $field }}" wire:model="draft.{{ $field }}"><option value="">{{ __('lookups.choose') }}</option>@foreach($spec['options'] as $code)<option value="{{ $code }}">{{ __('lookups.choices.'.$field.'.'.$code) }}</option>@endforeach</select>
                        @else
                            <input class="hc-input ltr" id="draft-{{ $field }}" wire:model="draft.{{ $field }}" maxlength="{{ $spec['max'] }}" autocomplete="off">
                        @endif
                    </x-form.field>
                @endforeach
            </div>
            <div><x-hc.button type="submit" icon="plus" wire:loading.attr="disabled">{{ __('lookups.add') }}</x-hc.button></div>
        </form>
    </x-form.fold>
    @endif

    <section class="hc-l-card">
        <div class="st-tools">
            <div class="hc-l-search" role="search">
                <x-hc.icon name="search" :size="18"/>
                <label class="sr-only" for="lookup-q">{{ __('lookups.search') }}</label>
                <input id="lookup-q" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('lookups.search_placeholder') }}" autocomplete="off">
            </div>
            <label class="st-check"><input type="checkbox" wire:model.live="hidden">{{ __('lookups.show_hidden') }}</label>
            <span class="muted" aria-live="polite">{{ __('lookups.results', ['count' => $rows->count()]) }}</span>
            <a class="hc-l-btn" href="{{ route('lookups.export', ['locale' => app()->getLocale(), 'list' => $list, 'city' => $definition['city'] ? $city : null, 'format' => 'xlsx']) }}"><x-hc.icon name="download" :size="18"/>{{ __('lookups.export') }} Excel</a>
        </div>
        <div class="hc-l-scroll" wire:loading.class="is-busy">
            {{-- Search and order are the server's. --}}
            <table class="hc-table hc-l-table" data-smart="off">
                <thead><tr>
                    @foreach($columns as $key => $c)
                        @php($on = $sort === $key)
                        <th scope="col" @class(['num' => $c['kind'] === 'number']) aria-sort="{{ $on ? ($dir === 'desc' ? 'descending' : 'ascending') : 'none' }}" wire:key="th-{{ $key }}">
                            <x-list.column-menu :col="['key' => $key, 'label' => $c['label'], 'kind' => $c['kind'], 'sortable' => true, 'dir' => $on ? $dir : null]"/>
                        </th>
                    @endforeach
                    @if($editable)<th scope="col"><span class="sr-only">{{ __('lookups.edit') }}</span></th>@endif
                </tr></thead>
                <tbody>
                @forelse($rows as $row)
                    @php($used = $usage[(int) $row->id] ?? 0)
                    @if($editing === (int) $row->id)
                    <tr wire:key="row-{{ $row->id }}-edit" class="st-editing">
                        <td class="is-title" colspan="{{ $span }}">
                            <div class="st-edit">
                                <div class="fm-grid">
                                    <x-form.field :label="__('lookups.name_ar')" :for="'edit-name_ar'" size="m" :error="$err('edit.name_ar')"><input class="hc-input" id="edit-name_ar" wire:model="edit.name_ar" maxlength="255" wire:keydown.enter="saveEdit" wire:keydown.escape="cancel"></x-form.field>
                                    <x-form.field :label="__('lookups.name_en')" :for="'edit-name_en'" size="m" :error="$err('edit.name_en')"><input class="hc-input ltr" id="edit-name_en" dir="ltr" wire:model="edit.name_en" maxlength="255" wire:keydown.enter="saveEdit" wire:keydown.escape="cancel"></x-form.field>
                                    @foreach($fields as $field => $spec)
                                        <x-form.field :label="__('lookups.fields.'.$field)" :for="'edit-'.$field" size="m" :error="$err('edit.'.$field)">
                                            @if($spec['kind'] === 'parent')
                                                @if(count($options[$field]) > 8)<x-hc.combo :id="'edit-'.$field" :options="$options[$field]->map(fn ($o) => (object) ['id' => $o->id, 'label' => $label($o)])" wire:model="edit.{{ $field }}"/>@else<select class="hc-select" id="edit-{{ $field }}" wire:model="edit.{{ $field }}"><option value="">{{ __('lookups.choose') }}</option>@foreach($options[$field] as $o)<option value="{{ $o->id }}">{{ $label($o) }}</option>@endforeach</select>@endif
                                            @elseif($spec['kind'] === 'choice')
                                                <select class="hc-select" id="edit-{{ $field }}" wire:model="edit.{{ $field }}">@foreach($spec['options'] as $code)<option value="{{ $code }}">{{ __('lookups.choices.'.$field.'.'.$code) }}</option>@endforeach</select>
                                            @else
                                                <input class="hc-input ltr" id="edit-{{ $field }}" wire:model="edit.{{ $field }}" maxlength="{{ $spec['max'] }}">
                                            @endif
                                        </x-form.field>
                                    @endforeach
                                </div>
                                <p class="muted">{{ $used ? __('lookups.used_count', ['count' => number_format($used)]) : __('lookups.unused') }} · {{ $row->is_active ? __('lookups.active') : __('lookups.hidden') }}</p>
                                <div class="st-edit-acts">
                                    <x-hc.button size="sm" icon="check" wire:click="saveEdit">{{ __('lookups.save') }}</x-hc.button>
                                    <x-hc.button size="sm" variant="ghost" wire:click="cancel">{{ __('lookups.cancel') }}</x-hc.button>
                                    <span class="is-apart">
                                        <x-hc.button size="sm" variant="secondary" wire:click="toggle({{ $row->id }}, {{ $row->is_active ? 'false' : 'true' }})">{{ $row->is_active ? __('lookups.hide') : __('lookups.show') }}</x-hc.button>
                                        <x-hc.button size="sm" variant="ghost" class="st-danger" wire:click="remove({{ $row->id }})" wire:confirm="{{ __('lookups.confirm_delete') }}">{{ __('lookups.delete') }}</x-hc.button>
                                    </span>
                                </div>
                            </div>
                        </td>
                    </tr>
                    @else
                    <tr wire:key="row-{{ $row->id }}" data-value="{{ $row->id }}">
                        <td class="is-title"><span class="hc-l-text">{{ $row->name_ar }}</span>
                            <x-list.phone-card :words="[(string) $row->name_en, ...array_values(array_filter(array_map(fn ($f, $s) => $word($row, $f, $s), array_keys($fields), $fields), fn ($w) => $w !== '—')), $used ? __('lookups.used_count', ['count' => number_format($used)]) : __('lookups.unused'), $row->is_active ? '' : __('lookups.hidden')]"/>
                        </td>
                        <td><span class="ltr">{{ $row->name_en ?: '—' }}</span></td>
                        @foreach($fields as $field => $spec)
                            <td>{{ $word($row, $field, $spec) }}</td>
                        @endforeach
                        <td class="num">{{ $used ? __('lookups.used_count', ['count' => number_format($used)]) : __('lookups.unused') }}</td>
                        <td><span class="hc-l-state is-chip hc-tone-{{ $row->is_active ? 'ok' : 'draft' }}"><x-hc.icon :name="$row->is_active ? 'eye' : 'eye-off'" :size="18"/><span>{{ $row->is_active ? __('lookups.active') : __('lookups.hidden') }}</span></span></td>
                        @if($editable)
                        <td class="st-end"><button type="button" class="hc-l-btn" wire:click="startEdit({{ $row->id }})">{{ __('lookups.edit') }}</button></td>
                        @endif
                    </tr>
                    @endif
                @empty
                    <tr class="hc-l-empty"><td colspan="{{ $span }}"><x-hc.empty :title="__('lookups.empty')">{{ __('lookups.empty_hint') }}</x-hc.empty></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
