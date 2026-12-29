@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $invalid = $filters['invalid'] ?? false;
@endphp
<div data-file-order="{{ $fileOrder }}">
    <x-hc.card :flush="true" class="hc-data-card">
        {{-- X7 T8b: the shared one-row list bar (tabs by case type, search and ask, cities, filters). --}}
        <x-hc.list-bar :bar="$listBar"/>
        @error('from')<x-hc.alert type="danger" style="margin:0 20px 8px">{{ $message }}</x-hc.alert>@enderror

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->total() === 0 && ! $this->columnFiltered())
                <x-hc.empty :title="__('special_cases.list.none')" icon="clipboard">{{ __('special_cases.list.none_hint') }}</x-hc.empty>
            @else
                <table class="hc-table" data-smart="off">
                    <thead><tr>@foreach($headings as $i => $c)<x-hc.sort-th :column="\App\Services\Field\SpecialCaseListService::SORT_KEYS[$i]" :label="$c" :sort="$sortKey" :dir="$sortDir" :style="$i >= 10 ? 'min-width:14rem' : 'min-width:7rem'"/>@endforeach</tr>
                    {{-- X7 T11a: a filter under each column, the drawer's filters (SpecialCasesSearchDataset fields; one state with the chips). --}}
                    <x-hc.col-filters :columns="\App\Services\Field\SpecialCaseListService::SORT_KEYS" :filters="$this->columnFilters(['city' => 'city', 'number' => 'number', 'beneficiary' => 'beneficiary', 'father' => 'father', 'career' => 'career', 'category' => 'category', 'subcategory' => 'subcategory', 'date' => 'case_date', 'recorder' => 'recorder', 'type' => 'case_type', 'reason' => 'reason', 'description' => 'description', 'action' => 'action'])"/>
                    </thead>
                    <tbody>
                    @if($rows->total() === 0)
                        <tr><td colspan="{{ count($headings) }}"><x-hc.empty :title="__('special_cases.list.none')" icon="clipboard">{{ __('special_cases.list.none_hint') }}</x-hc.empty></td></tr>
                    @endif
                    @foreach($rows as $i => $row)
                        <tr wire:key="sc-{{ $links[$i]['id'] }}">
                            @foreach($row as $j => $cell)
                                <td @class(['num ltr' => in_array($j, [1, 7], true)]) style="vertical-align:top">
                                    {{-- Long reason/details/action texts show three lines; a click opens the whole text (a 900-letter cell made the row 750px tall). --}}
                                    @if($j === 1)<a href="{{ route('special-cases.project', ['locale' => $locale, 'project' => $links[$i]['project']]) }}#case-{{ $links[$i]['id'] }}">{{ $cell }}</a>
                                    @elseif($j >= 10 && mb_strlen((string) $cell) > 90)<div x-data="{ open: false }" @click="open = ! open" role="button" tabindex="0" @keydown.enter="open = ! open" :aria-expanded="open" style="white-space:pre-line;cursor:pointer;overflow:hidden;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:3" :style="{ webkitLineClamp: open ? 'unset' : '3' }">{{ $cell }}</div>
                                    @else{{ $cell === '' ? '—' : $cell }}@endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        @if($rows->lastPage() > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}</span>
            <div style="display:flex;gap:8px">
                @if(! $rows->onFirstPage())<x-hc.button variant="secondary" size="sm" wire:click="previousPage">{{ __('hc.previous') }}</x-hc.button>@endif
                @if($rows->hasMorePages())<x-hc.button variant="secondary" size="sm" wire:click="nextPage">{{ __('hc.next') }}</x-hc.button>@endif
            </div>
        </div>
        @endif
    </x-hc.card>
</div>
