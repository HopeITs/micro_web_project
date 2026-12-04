<div>
    @php
        $en = app()->getLocale() === 'en';
        $locale = app()->getLocale();
        $columns = ['number' => __('strength.list.number'), 'owner' => __('strength.list.owner'), 'trade' => __('strength.list.trade'), 'neighbourhood' => __('strength.list.neighbourhood'),
            'city' => __('hc.city'), 'score' => __('strength.list.score'), 'status' => __('strength.list.status'), 'profit' => __('strength.list.profit'),
            'currency' => __('strength.list.currency'), 'version' => __('strength.list.version'), 'updated' => __('strength.list.updated'), 'by' => __('strength.list.by')];
        $tones = ['excellent' => 'ok', 'good' => 'info', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'];
    @endphp
    <x-hc.card :flush="true">
        {{-- X9.5: the shared one-row list bar (tabs by status with counts, search and ask, cities, multi-choice filters, one Excel button). --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
        @if($rows->isEmpty())
            <x-hc.empty :title="__('strength.list.none')" icon="clipboard">{{ __('strength.list.none_hint') }}</x-hc.empty>
        @else
            {{-- Server-side search, sort and pages: the client-side table tools stay off. --}}
            <table class="hc-table" data-smart="off">
                <thead><tr>
                    @foreach($columns as $key => $label)
                        <th scope="col" @class(['num' => in_array($key, ['score', 'profit'], true)]) aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                            <button type="button" class="hc-sort @if($sort === $key) is-sorted @endif" wire:click="sortBy('{{ $key }}')">
                                <span>{{ $label }}</span><span class="hc-sort-ind" aria-hidden="true">{{ $sort === $key ? ($direction === 'asc' ? '▲' : '▼') : '↕' }}</span>
                            </button>
                        </th>
                    @endforeach
                </tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr wire:key="sl-{{ $row->id }}">
                        <td data-label="{{ $columns['number'] }}"><a class="row-link hc-pnum" href="{{ route('strength.show', ['locale' => $locale, 'project' => $row->project_id]) }}">{{ $row->number }}</a></td>
                        <td data-label="{{ $columns['owner'] }}">{{ $row->owner !== '' ? $row->owner : '—' }}</td>
                        <td data-label="{{ $columns['trade'] }}">{{ $row->trade !== '' ? $row->trade : '—' }}</td>
                        <td data-label="{{ $columns['neighbourhood'] }}">{{ $row->neighbourhood !== '' ? $row->neighbourhood : '—' }}</td>
                        <td data-label="{{ $columns['city'] }}">{{ $en ? $row->city_en : $row->city_ar }}</td>
                        <td class="num" data-label="{{ $columns['score'] }}">{{ $row->score === null ? '—' : number_format($row->score, 1) }}</td>
                        <td data-label="{{ $columns['status'] }}">@if($row->status !== null)<x-hc.badge :tone="$tones[$row->status] ?? null">{{ __('strength.status.'.$row->status) }}</x-hc.badge>@else —@endif</td>
                        <td class="num" data-label="{{ $columns['profit'] }}"><span class="ltr num">{{ $row->profit === null ? '—' : number_format($row->profit, 2) }}</span></td>
                        <td data-label="{{ $columns['currency'] }}"><span class="ltr">{{ $row->currency }}</span></td>
                        <td data-label="{{ $columns['version'] }}"><span class="ltr">{{ $row->rules_version }}</span></td>
                        <td data-label="{{ $columns['updated'] }}"><span class="ltr num">{{ $row->updated_on }}</span></td>
                        <td data-label="{{ $columns['by'] }}">{{ $row->updated_by !== '' ? $row->updated_by : '—' }}</td>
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
