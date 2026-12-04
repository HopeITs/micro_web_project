<div>
    @php
        $en = app()->getLocale() === 'en';
        $locale = app()->getLocale();
        $tones = ['excellent' => 'ok', 'good' => 'info', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'];
        $numeric = \App\Services\Strength\StrengthListQuery::NUMERIC;
        $blank = fn (string $text) => $text !== '' ? $text : __('hc.not_set');
    @endphp
    <x-hc.card :flush="true" class="hc-data-card">
        {{-- X9.5 / X9.12: the shared one-row list bar (tabs by status with counts, search and ask, cities, multi-choice filters, columns and row height, one Excel button). --}}
        <x-hc.list-bar :bar="$listBar" :picker="$this->columnPicker()" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
        @if($rows->isEmpty() && ! $filtered)
            <x-hc.empty :title="__('strength.list.none')" icon="clipboard">{{ __('strength.list.none_hint') }}</x-hc.empty>
        @else
            {{-- Server-side search, sort and pages (the client-side table tools stay off); a filter under each column, the same state as the drawer. --}}
            <table class="hc-table stack" data-smart="off">
                <thead>
                <tr>
                    @foreach($shown as $key)
                        <th scope="col" @class(['num' => in_array($key, $numeric, true)]) aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}" wire:key="th-{{ $key }}">
                            <button type="button" class="hc-sort @if($sort === $key) is-sorted @endif" wire:click="sortBy('{{ $key }}')">
                                <span>{{ $labels[$key] }}</span><span class="hc-sort-ind" aria-hidden="true">{{ $sort === $key ? ($direction === 'asc' ? '▲' : '▼') : '↕' }}</span>
                                @if($sort === $key)<span class="sr-only">({{ __('hc.sort_'.$direction) }})</span>@endif
                            </button>
                        </th>
                    @endforeach
                </tr>
                <x-hc.col-filters :columns="$shown" :filters="$this->columnFilters()"/>
                </thead>
                <tbody>
                @if($rows->isEmpty())
                    <tr><td class="full" colspan="{{ count($shown) }}"><x-hc.empty :title="__('strength.list.none')">{{ __('strength.list.none_hint') }}</x-hc.empty></td></tr>
                @endif
                @foreach($rows as $row)
                    <tr wire:key="sl-{{ $row->id }}">
                        @foreach($shown as $key)
                            <td data-label="{{ $labels[$key] }}" @class(['num' => in_array($key, $numeric, true)])>
                                @switch($key)
                                    @case('number')<a class="row-link hc-pnum" href="{{ route('strength.show', ['locale' => $locale, 'project' => $row->project_id]) }}">{{ $row->number }}</a>@break
                                    @case('owner'){{ $blank($row->owner) }}@break
                                    @case('trade'){{ $blank($row->trade) }}@break
                                    @case('neighbourhood'){{ $blank($row->neighbourhood) }}@break
                                    @case('city'){{ $en ? $row->city_en : $row->city_ar }}@break
                                    @case('score'){{ $row->score === null ? __('hc.not_set') : number_format($row->score, 1) }}@break
                                    @case('status')@if($row->status !== null)<x-hc.badge :tone="$tones[$row->status] ?? null">{{ __('strength.status.'.$row->status) }}</x-hc.badge>@else{{ __('hc.not_set') }}@endif @break
                                    @case('profit')<span class="ltr num">{{ $row->profit === null ? __('hc.not_set') : number_format($row->profit, 2) }}</span>@break
                                    @case('currency')<span class="ltr">{{ $row->currency }}</span>@break
                                    @case('version')<span class="ltr">{{ $row->rules_version }}</span>@break
                                    @case('updated')<span class="ltr num">{{ $row->updated_on }}</span>@break
                                    @default{{ $blank($row->updated_by) }}
                                @endswitch
                            </td>
                        @endforeach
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
