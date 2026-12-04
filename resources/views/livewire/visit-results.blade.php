@php
    $en = app()->getLocale() === 'en';
    $name = fn ($row) => $en && $row->name_en ? $row->name_en : $row->name_ar;
    $locale = app()->getLocale();
@endphp
<div>
    <x-hc.list-bar :bar="$listBar" search-model="q"/>
    {{-- The display (counts per question, or the beneficiaries' answers) is not a filter: the same visits, shown two ways. --}}
    <div class="hc-chips" role="group" aria-label="{{ __('visits.results.view') }}" style="margin-block-end:12px">
        @foreach(\App\Services\Field\VisitResultsService::VIEWS as $v)
            <button type="button" class="hc-chip" wire:click="$set('view', '{{ $v }}')" aria-pressed="{{ $filters['view'] === $v ? 'true' : 'false' }}">{{ __('visits.results.views.'.$v) }}</button>
        @endforeach
    </div>
    <x-hc.card :flush="true">
        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($total === 0)
                <x-hc.empty :title="__('visits.results.none')" icon="chart">{{ __('visits.schedule.none_hint') }}</x-hc.empty>
            @elseif($filters['view'] === 'counts')
                <table class="hc-table" data-smart="off">
                    <thead><tr><th>{{ __('visits.results.columns.question') }}</th><th>{{ __('visits.results.columns.answer') }}</th><th class="num">{{ __('visits.results.columns.count') }}</th></tr></thead>
                    <tbody>
                    @foreach($counts as $qi => $q)
                        @foreach($q->answers as $ai => $a)
                            <tr wire:key="c-{{ $qi }}-{{ $ai }}">
                                @if($ai === 0)<td rowspan="{{ count($q->answers) }}" style="vertical-align:top;max-width:28rem">{{ $q->question }}</td>@endif
                                <td>{{ $a->name }}</td><td class="num">{{ number_format($a->count) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            @else
                @php($sortKeys = \App\Services\Field\VisitResultsService::sortKeys($filters['visit']))
                <table class="hc-table" data-smart="off">
                    <thead><tr>@foreach($columns as $i => $c)@if(isset($sortKeys[$i]))<x-hc.sort-th wire:key="vrh-{{ $sortKeys[$i] }}" :column="$sortKeys[$i]" :label="$c" :sort="$sortKey" :dir="$sortDir" style="min-width:8rem"/>@else<th style="min-width:8rem">{{ $c }}</th>@endif @endforeach</tr></thead>
                    <tbody>
                    @foreach($rows as $i => $row)
                        <tr wire:key="r-{{ $rows->currentPage() }}-{{ $i }}">@foreach($row as $cell)<td>{{ $cell === '' ? '—' : $cell }}</td>@endforeach</tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        @if($filters['view'] === 'answers' && isset($rows) && $rows->lastPage() > 1)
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
