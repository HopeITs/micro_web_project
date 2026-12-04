<div>
    @php
        $en = app()->getLocale() === 'en';
        $locale = app()->getLocale();
        $columns = ['number' => __('executive.project_number'), 'beneficiary' => __('executive.beneficiary'), 'city' => __('hc.city'), 'file' => __('executive.number'), 'impound' => __('executive.impound_type'),
            'begin' => __('executive.begin'), 'current' => __('executive.current'), 'months' => __('executive.months'), 'expiry' => __('executive.expires')];
        $tones = ['expired' => 'danger', 'soon' => 'warn', 'valid' => 'ok', 'incomplete' => 'info'];
    @endphp
    <x-hc.card :flush="true">
        {{-- X7 T12c: the shared one-row list bar (tabs by the state of the file with counts, search and ask, cities, multi-choice filters, one Excel button). --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
        @if($rows->isEmpty())
            <x-hc.empty :title="__('executive_list.none')" icon="clipboard">{{ __('executive_list.none_hint') }}</x-hc.empty>
        @else
            {{-- Server-side search, sort and pages: the client-side table tools stay off. --}}
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    @foreach($columns as $key => $label)
                        <th scope="col" @class(['num' => in_array($key, ['months'], true)]) aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                            <button type="button" class="hc-sort @if($sort === $key) is-sorted @endif" wire:click="sortBy('{{ $key }}')">
                                <span>{{ $label }}</span><span class="hc-sort-ind" aria-hidden="true">{{ $sort === $key ? ($direction === 'asc' ? '▲' : '▼') : '↕' }}</span>
                            </button>
                        </th>
                    @endforeach
                    <th scope="col">{{ __('executive.state') }}</th>
                </tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr wire:key="ef-{{ $row->id }}">
                        <td data-label="{{ $columns['number'] }}"><a class="row-link hc-pnum" href="{{ route('executive.show', ['locale' => $locale, 'project' => $row->project_id]) }}">{{ $row->number }}</a></td>
                        <td data-label="{{ $columns['beneficiary'] }}">{{ $row->beneficiary !== '' ? $row->beneficiary : '—' }}</td>
                        <td data-label="{{ $columns['city'] }}">{{ $en ? $row->city_en : $row->city_ar }}</td>
                        <td data-label="{{ $columns['file'] }}"><span class="ltr">{{ $row->file_number ?: '—' }}</span></td>
                        <td data-label="{{ $columns['impound'] }}">{{ $row->impound_type !== '' ? $row->impound_type : '—' }}</td>
                        <td data-label="{{ $columns['begin'] }}"><span class="ltr num">{{ $row->begin_on ?: '—' }}</span></td>
                        <td data-label="{{ $columns['current'] }}"><span class="ltr num">{{ $row->current_on ?: '—' }}</span></td>
                        <td class="num" data-label="{{ $columns['months'] }}">{{ $row->months ?? '—' }}</td>
                        <td data-label="{{ $columns['expiry'] }}"><span class="ltr num">{{ $row->expiry ?? '—' }}</span></td>
                        <td data-label="{{ __('executive.state') }}"><x-hc.badge :tone="$tones[$row->status]">{{ __('executive_list.tabs.'.$row->status) }}</x-hc.badge></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        </div>

        <div class="hc-pagination">
            <span aria-live="polite">{{ __('hc.results', ['count' => number_format($rows->total())]) }}@if($rows->lastPage() > 1) · {{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}@endif</span>
            <label class="hc-per-page"><span>{{ __('hc.per_page') }}</span>
                <select class="hc-select" wire:model.live="perPage">@foreach($perPageChoices as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach</select>
            </label>
            @if($rows->lastPage() > 1)
            <nav aria-label="pagination">
                <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
            </nav>
            @endif
        </div>
    </x-hc.card>
</div>
