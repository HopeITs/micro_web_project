{{--
    X17.2 a column name that opens its own menu: the order, the values (or words, numbers, a range) and "remove". $col: an entry of dataTable();
    $filter: the column's entry of columnFilters() (kind multi | text | date | range, value '' when none, options, selected, words, from, to; `field` when the filter is not named like the column) or null. Calls sortTo(), $toggle(field, value), setColumnFilter(), setFilterRange(),
    setFilterPreset(). A list without a registered dataset gives `kind` (text | number | date | list) in $col instead of `field`. Escape or a press outside closes it and the focus returns to the name.
--}}
@props(['col', 'filter' => null, 'toggle' => 'toggleFilterValue', 'unit' => null])
@php
    $field = $col['field'] ?? null;
    $fk = \Illuminate\Support\Js::from($filter['field'] ?? $col['key']);
    $kind = $col['kind'] ?? ($field->hasOptions() ? 'list' : (in_array($field->type, ['number', 'money'], true) ? 'number' : $field->type));
    $type = $field->type ?? $kind;
    $on = ($filter['value'] ?? '') !== '';
    $id = 'col-'.$col['key'];
@endphp
<div class="hc-l-col" x-data="hcColumnMenu" x-on:keydown.escape.stop="close()" x-on:click.outside="open = false">
    <button type="button" class="hc-l-col-btn" x-ref="button" x-on:click="toggle()" aria-haspopup="dialog" :aria-expanded="open ? 'true' : 'false'" aria-controls="{{ $id }}" data-column="{{ $col['key'] }}">
        @if($on)<i class="hc-l-dot" aria-hidden="true"></i>@endif
        <span class="hc-l-col-name">{{ $col['label'] }}@if($unit)<small>{{ $unit }}</small>@endif</span>
        @if($on)<span class="sr-only">({{ __('lists.filtered') }})</span>@endif
        @if($col['dir'])<span class="hc-l-dir" aria-hidden="true">{{ $col['dir'] === 'asc' ? '▲' : '▼' }}</span><span class="sr-only">({{ __('hc.sort_'.$col['dir']) }})</span>
        @else<x-hc.icon name="chevron" :size="14"/>@endif
    </button>
    <div id="{{ $id }}" class="hc-l-menu" x-ref="menu" x-show="open" x-cloak x-trap="open" role="dialog" aria-label="{{ __('lists.column_menu', ['field' => $col['label']]) }}">
        @if($col['sortable'])
            <div class="hc-l-menu-part" role="group" aria-label="{{ __('lists.sort') }}">
                <button type="button" wire:click="sortTo('{{ $col['dir'] === 'asc' ? '' : $col['key'] }}')" x-on:click="close()" aria-pressed="{{ $col['dir'] === 'asc' ? 'true' : 'false' }}">{{ __('lists.sort_up.'.$kind) }}@if($col['dir'] === 'asc')<x-hc.icon name="check" :size="16"/>@endif</button>
                <button type="button" wire:click="sortTo('{{ $col['dir'] === 'desc' ? '' : '-'.$col['key'] }}')" x-on:click="close()" aria-pressed="{{ $col['dir'] === 'desc' ? 'true' : 'false' }}">{{ __('lists.sort_down.'.$kind) }}@if($col['dir'] === 'desc')<x-hc.icon name="check" :size="16"/>@endif</button>
            </div>
        @endif
        @if($filter !== null)
            <div class="hc-l-menu-part">
                @if($filter['kind'] === 'multi')
                    <p class="hc-l-menu-title">{{ __('lists.show_only') }}</p>
                    @if(count($filter['options']) > 8)
                        <input type="search" class="hc-input" x-model="find" placeholder="{{ __('lists.find_value') }}" aria-label="{{ __('lists.find_value') }}" autocomplete="off">
                    @endif
                    <div class="hc-l-values">
                        @foreach($filter['options'] as $value => $label)
                            <label wire:key="cv-{{ $col['key'] }}-{{ $value }}" data-find="{{ mb_strtolower($label) }}" x-show="find === '' || $el.dataset.find.includes(find.toLowerCase())">
                                <input type="checkbox" @checked(in_array((string) $value, $filter['selected'] ?? [], true)) wire:click="{{ $toggle }}({{ $fk }}, {{ \Illuminate\Support\Js::from((string) $value) }})"> <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                @else
                    @if($filter['kind'] === 'text')
                        <form x-on:submit.prevent="$wire.setColumnFilter({{ $fk }}, $refs.words.value); close()">
                            <label class="hc-l-menu-title" for="{{ $id }}-w">{{ $type === 'number' ? __('lists.numbers') : __('lists.contains') }}</label>
                            <input id="{{ $id }}-w" x-ref="words" class="hc-input" type="text" value="{{ $filter['words'] }}" autocomplete="off">
                            <button type="submit" class="hc-l-apply">{{ __('lists.apply') }}</button>
                        </form>
                    @elseif($filter['kind'] === 'date')
                        @foreach($filter['options'] as $value => $label)
                            <button type="button" wire:click="setFilterPreset({{ $fk }}, '{{ $value }}')" x-on:click="close()" aria-pressed="{{ $filter['value'] === (string) $value ? 'true' : 'false' }}">{{ $label }}@if($filter['value'] === (string) $value)<x-hc.icon name="check" :size="16"/>@endif</button>
                        @endforeach
                    @endif
                    @if($type !== 'text' && $type !== 'list')
                        @php($input = $filter['kind'] === 'date' ? 'type=date' : 'type=number step=any inputmode=decimal')
                        <form class="hc-l-range" x-on:submit.prevent="$wire.setFilterRange({{ $fk }}, $refs.from.value, $refs.to.value); close()">
                            <label><span>{{ __('lists.from') }}</span><input {{ $input }} x-ref="from" class="hc-input" value="{{ $filter['from'] ?? '' }}"></label>
                            <label><span>{{ __('lists.to') }}</span><input {{ $input }} x-ref="to" class="hc-input" value="{{ $filter['to'] ?? '' }}"></label>
                            <button type="submit" class="hc-l-apply">{{ __('lists.apply') }}</button>
                        </form>
                    @endif
                @endif
                @if($on)
                    <button type="button" class="is-clear" wire:click="setColumnFilter({{ $fk }}, '')" x-on:click="close()" data-clear-column="{{ $col['key'] }}"><x-hc.icon name="x" :size="16"/>{{ __('lists.clear_column') }}</button>
                @endif
            </div>
        @endif
    </div>
</div>
