{{--
    X6.1 / X7 T11a: the row of filters under the column headers, one cell per column (<x-hc.data-table :filters> draws it; a list with its own
    table draws <x-hc.col-filters :columns="[header keys]" :filters="$this->columnFilters([header key => field])" :extra="n"/> inside its thead).
    Kinds (App\Livewire\Concerns\HasListBar::columnFilters(), ExplorePage::columnFilters()): text (a box, Enter applies), select (one value),
    multi (each chosen value is added or removed: toggleColumnValue()), date (ready periods, «نطاق…» opens the drawer), range (opens the drawer).
    The drawer is the page's `filtersOpen` (data page) or the Alpine state of the component's <x-hc.list-bar> (data-list-bar="lb-<component id>").
--}}
@props(['columns', 'filters', 'extra' => 0])
@php
    $open = "if (typeof filtersOpen !== 'undefined') { filtersOpen = true } else { const b = document.querySelector('[data-list-bar=lb-' + \$wire.\$id + ']'); if (b) { Alpine.\$data(b).filtersOpen = true } }";
@endphp
<tr class="hc-col-filters">
    @foreach($columns as $column)
        @php
            $filter = $filters[$column] ?? null;
            $key = \Illuminate\Support\Js::from($filter['field'] ?? $column); // the dataset field the header filters (a list's own table names its columns)
            $name = $filter === null ? '' : __('data.col_filter', ['field' => $filter['label']]);
            $selected = $filter['selected'] ?? null;
        @endphp
        <td wire:key="cf-{{ $column }}-{{ md5((string) ($filter['value'] ?? '').($selected === null ? '' : json_encode($selected))) }}" @class(['is-set' => ($filter['value'] ?? '') !== ''])>
            @if($filter === null)
            @elseif($filter['kind'] === 'text')
                <input type="search" class="hc-input" value="{{ $filter['value'] }}" placeholder="{{ __('data.col_search') }}" aria-label="{{ $name }}" autocomplete="off" data-col-filter="{{ $column }}"
                       x-on:change="$wire.setColumnFilter({{ $key }}, $el.value)" x-on:search="$wire.setColumnFilter({{ $key }}, $el.value)">
            @elseif($filter['kind'] === 'range')
                <button type="button" @class(['hc-col-range', 'is-set' => $filter['value'] !== '']) aria-label="{{ $name }}" data-col-filter="{{ $column }}"
                        x-on:click="{{ $open }}; $wire.openFilter({{ $key }})"><bdi>{{ $filter['value'] !== '' ? $filter['value'] : __('data.col_range') }}</bdi></button>
            @elseif($filter['kind'] === 'multi')
                {{-- Several values: each choice is added (✓) or taken away; «الكل» removes the filter. --}}
                <select class="hc-select" aria-label="{{ $name }}" data-col-filter="{{ $column }}" data-col-multi
                        x-on:change="const v = $el.value; if (v === '') { $wire.setColumnFilter({{ $key }}, '') } else if (v !== '__multi') { $wire.toggleColumnValue({{ $key }}, v) }">
                    <option value="">{{ __('data.col_all') }}</option>
                    @if($filter['value'] === '__multi')<option value="__multi" selected disabled>{{ ($filter['summary'] ?? '') !== '' ? $filter['summary'] : __('data.col_multi') }}</option>@endif
                    @foreach($filter['options'] as $value => $label)
                        <option value="{{ $value }}" @selected($filter['value'] === (string) $value)>{{ in_array((string) $value, $selected ?? [], true) ? '✓ ' : '' }}{{ $label }}</option>
                    @endforeach
                </select>
            @else
                <select class="hc-select" aria-label="{{ $name }}" data-col-filter="{{ $column }}"
                        x-on:change="if ($el.value === '__range') { $el.value = {{ \Illuminate\Support\Js::from($filter['value']) }}; {{ $open }}; $wire.openFilter({{ $key }}) } else { $wire.setColumnFilter({{ $key }}, $el.value) }">
                    <option value="">{{ __('data.col_all') }}</option>
                    @if($filter['value'] === '__multi')<option value="__multi" selected disabled>{{ __('data.col_multi') }}</option>@endif
                    @foreach($filter['options'] as $value => $label)
                        <option value="{{ $value }}" @selected((string) $filter['value'] === (string) $value)>{{ $label }}</option>
                    @endforeach
                    @if($filter['kind'] === 'date')<option value="__range" @selected($filter['value'] === '__range')>{{ __('data.col_range') }}</option>@endif
                </select>
            @endif
        </td>
    @endforeach
    @for($i = 0; $i < $extra; $i++)<td aria-hidden="true"></td>@endfor
</tr>
