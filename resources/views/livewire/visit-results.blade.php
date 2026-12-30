{{--
    X17.3.3: the visit results in the new list look (<x-list.plain>). One card, two ways to show the same visits: the count of every answer of every
    question, or the beneficiaries' answers (one row per visit; on a phone the press on a card opens all its answers).
--}}
@php
    $counting = $filters['view'] === 'counts';
    $family = $filters['visit'];
    $word = fn (string $key) => __('visits.results.columns.'.$key);
    $shown = [];
    if ($counting) {
        $shown = ['question' => ['label' => $word('question')], 'answer' => ['label' => $word('answer')], 'count' => ['label' => $word('count')]];
    } else {
        // The first columns can be ordered; every column after them is a question of the questionnaire.
        $sortKeys = \App\Services\Field\VisitResultsService::sortKeys($family);
        $kinds = ['date' => 'date', 'profit' => 'number', 'result' => 'number'];
        foreach ($columns as $i => $label) {
            $key = $sortKeys[$i] ?? 'q'.$i;
            $shown[$key] = ['label' => $label, 'kind' => isset($sortKeys[$i]) ? ($kinds[$key] ?? 'text') : null, 'filter' => $menus[$key] ?? null];
        }
    }
    $noun = __('visits.results.nouns.'.$family);
@endphp
@php $picks = $listBar['can_export'] && ! $counting; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="$noun" :noun="$noun" :tab-in-title="false" :count="trans_choice('visits.schedule.count', $total, ['count' => number_format($total)])"
    :rows="$counting ? null : $rows" :total="$total" :columns="$shown" :sort="$sortKey" :dir="$sortDir" toggle="toggleFilterValue" search-model="q" :hint="__('tables.results_placeholder')"
    :table="$counting ? 'mon-table mon-counts' : 'mon-table mon-answers'" class="mon-results" :empty-title="__('visits.results.none')" :empty-text="__('visits.schedule.none_hint')" empty-icon="chart">
    <x-slot:views>
        {{-- The display is not a filter: the same visits, shown two ways. --}}
        <div class="hc-ss-modes" role="group" aria-label="{{ __('visits.results.view') }}">
            @foreach(\App\Services\Field\VisitResultsService::VIEWS as $v)
                <button type="button" class="hc-chip" wire:click="$set('view', '{{ $v }}')" aria-pressed="{{ $filters['view'] === $v ? 'true' : 'false' }}" data-view="{{ $v }}">{{ __('visits.results.views.'.$v) }}</button>
            @endforeach
        </div>
    </x-slot:views>
    <x-slot:filters><x-list.panel-filters :filters="$this->panelFilters()"/></x-slot:filters>

    <tbody>
    @if($counting)
        @foreach($counts as $qi => $q)
            @foreach($q->answers as $ai => $a)
                <tr wire:key="c-{{ $qi }}-{{ $ai }}" @class(['is-first' => $ai === 0])>
                    @if($ai === 0)<th scope="rowgroup" class="mon-question" rowspan="{{ count($q->answers) }}">{{ $q->question }}</th>@endif
                    <td class="is-title"><span class="mon-answer">{{ $a->name }}</span></td>
                    <td class="num is-state">{{ number_format($a->count) }}</td>
                </tr>
            @endforeach
        @endforeach
    @else
        @php($keys = array_keys($shown))
        @foreach($rows as $i => $row)
            <tr wire:key="r-{{ $rows->currentPage() }}-{{ $i }}" x-data="{ all: false }" data-row="{{ $rowIds[$i] }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $rowIds[$i] }}') }">
                @if($picks)<x-list.tick :id="$rowIds[$i]" :name="$row[2] ?? ''"/>@endif
                @foreach($row as $j => $cell)
                    @if($keys[$j] === 'beneficiary')
                        <td class="is-title"><span class="hc-l-text mon-name">{{ $cell === '' ? '—' : $cell }}</span><x-list.phone-all :words="[$row[1] ?? '', $row[3] ?? '']" :name="$cell"/></td>
                    @elseif($keys[$j] === 'visit_number')
                        <td class="is-state">{{ $cell === '' ? '—' : $cell }}</td>
                    @else
                        <td @class(['is-rest', 'num' => ($shown[$keys[$j]]['kind'] ?? null) === 'number', 'mon-nowrap' => $j < 4, 'mon-wide' => $j >= count($sortKeys)]) data-label="{{ $shown[$keys[$j]]['label'] }}"><span class="hc-l-text" title="{{ $cell }}">{{ $cell === '' ? '—' : $cell }}</span></td>
                    @endif
                @endforeach
            </tr>
        @endforeach
    @endif
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('visits.results.intro') }}</p></x-slot:foot>
</x-list.plain>
