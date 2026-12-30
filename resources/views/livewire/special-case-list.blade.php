{{--
    X17.3.3: the special cases in the new list look (<x-list.plain>). One row per visit of a beneficiary to the office; his name and the project number
    open the case in the project's page. A long text shows two lines and opens in place; on a phone the press on a card opens the rest of the row.
--}}
@php
    $locale = app()->getLocale();
    $keys = \App\Services\Field\SpecialCaseListService::SORT_KEYS;
    $at = array_flip($keys); // where each column stands in a row
    $columns = [];
    foreach (['beneficiary', 'number', 'date', 'type', 'reason', 'description', 'action', 'recorder', 'father', 'career', 'category', 'subcategory', 'city'] as $key) {
        $columns[$key] = ['label' => $headings[$at[$key]], 'kind' => $key === 'date' ? 'date' : 'text', 'filter' => $menus[$key] ?? null];
    }
    $long = ['reason', 'description', 'action'];
    $canAdd = app(\App\Services\AccountAccess::class)->cities(auth()->user(), 'special_cases.manage')->isNotEmpty();
    $bar = ['chips' => array_map(fn ($c) => [...$c, 'edit' => "\$wire.openFilter('{$c['key']}')"], $listBar['chips'])] + $listBar;
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :data-file-order="$fileOrder" :bar="$bar" :all="__('special_cases.list.all_title')" :noun="__('special_cases.list.title')" :tab-in-title="false" :count="trans_choice('special_cases.list.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sortKey" :dir="$sortDir" toggle="toggleColumnValue" :hint="__('special_cases.list.q_placeholder')" table="mon-table" class="mon-special" :tabs-label="__('special_cases.columns.type')"
    :empty-title="__('special_cases.list.none')" :empty-text="__('special_cases.list.none_hint')" empty-icon="clipboard">
    <x-slot:actions>
        {{-- Add a case from here too (owner request 22 Nov 2026): choose the project by number or beneficiary name. --}}
        @if($canAdd)<livewire:project-picker target="special-cases.project" capability="special_cases.manage" :label="__('special_cases.list.add')" :query="['new' => 1]" key="special-new"/>@endif
    </x-slot:actions>
    <x-slot:own><button type="button" class="hc-l-btn" x-on:click="savedOpen = true" aria-haspopup="dialog" data-open="saved"><x-hc.icon name="pin" :size="18"/>{{ __('lists.saved') }}</button></x-slot:own>
    <x-slot:menu><button type="button" role="menuitem" x-on:click="savedOpen = true" aria-haspopup="dialog"><x-hc.icon name="pin" :size="18"/>{{ __('lists.saved') }}</button></x-slot:menu>
    <x-slot:notes>@error('from')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror</x-slot:notes>
    <x-slot:filters><x-hc.filter-bar :bar="[...$listBar['filter_bar'], 'ask' => null, 'views' => null]"/></x-slot:filters>

    <tbody>
    @foreach($rows as $i => $row)
        @php
            $cell = fn (string $key) => (string) $row[$at[$key]];
            $url = route('special-cases.project', ['locale' => $locale, 'project' => $links[$i]['project']]).'#case-'.$links[$i]['id'];
            $name = $cell('beneficiary') !== '' ? $cell('beneficiary') : $cell('number');
        @endphp
        <tr wire:key="sc-{{ $links[$i]['id'] }}" x-data="{ all: false }" data-row="{{ $links[$i]['id'] }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $links[$i]['id'] }}') }">
            @if($picks)<x-list.tick :id="$links[$i]['id']" :name="$name"/>@endif
            @foreach($columns as $key => $c)
                @if($key === 'beneficiary')
                    <td class="is-title"><a class="row-link" href="{{ $url }}"><span>{{ $name }}</span></a><x-list.phone-all :words="[$cell('number'), $cell('date')]" :name="$name"/></td>
                @elseif($key === 'type')
                    <td class="is-state">{{ $cell('type') ?: '—' }}</td>
                @elseif($key === 'number')
                    <td class="is-rest" data-label="{{ $c['label'] }}"><a class="row-link ltr num" href="{{ $url }}">{{ $cell($key) }}</a></td>
                @elseif(in_array($key, $long, true) && mb_strlen($cell($key)) > 60)
                    {{-- The whole text in place: a press opens it and closes it again. --}}
                    <td class="is-rest mon-long" data-label="{{ $c['label'] }}"><button type="button" class="mon-text" x-data="{ open: false }" x-on:click="open = ! open" :aria-expanded="open ? 'true' : 'false'" :class="{ 'is-open': open }"><span>{{ $cell($key) }}</span></button></td>
                @else
                    <td @class(['is-rest', 'mon-long' => in_array($key, $long, true), 'mon-nowrap' => in_array($key, ['date', 'city', 'recorder'], true), 'mon-words' => in_array($key, ['career', 'subcategory'], true)]) data-label="{{ $c['label'] }}">@if($key === 'date')<span class="num ltr">{{ $cell($key) }}</span>@else<span class="hc-l-text" title="{{ $cell($key) }}">{{ $cell($key) === '' ? '—' : $cell($key) }}</span>@endif</td>
                @endif
            @endforeach
        </tr>
    @endforeach
    </tbody>

    <x-slot:windows><x-list.saved-views :bar="$listBar['filter_bar']"/></x-slot:windows>
</x-list.plain>
