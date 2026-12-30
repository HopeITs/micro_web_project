{{-- X17.3.3: the visitor statistics in the new list look (<x-list.plain>): one row per visitor, his visits by stage, the totals under them. --}}
@php
    $stages = \App\Services\Field\VisitorStatisticsService::STAGES;
    $columns = ['visitor' => ['label' => __('visits.statistics.visitor'), 'kind' => 'text']];
    foreach ($stages as $s) {
        $columns[$s] = ['label' => $s, 'kind' => 'number'];
    }
    $columns['total'] = ['label' => __('visits.statistics.total'), 'kind' => 'number'];
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="__('visits.statistics.all_title')" :noun="__('visits.statistics.noun')" :count="trans_choice('visits.statistics.count', $rows->count(), ['count' => number_format($rows->count())])"
    :total="$rows->count()" :columns="$columns" :sort="$sortKey" :dir="$sortDir" search-model="" table="mon-table mon-stats" class="mon-visitors"
    :empty-title="__('visits.statistics.none')" :empty-text="__('visits.schedule.none_hint')" empty-icon="users">
    <x-slot:notes>@error('from')<p class="hc-error" role="alert">{{ $message }}</p>@enderror</x-slot:notes>
    <x-slot:filters><x-list.panel-filters :filters="$this->panelFilters()"/></x-slot:filters>

    <tbody>
    @foreach($rows as $r)
        <tr wire:key="v-{{ $r->name }}" x-data="{ all: false }" data-row="{{ $r->id }}" :class="{ 'is-all': all, 'is-picked': isOn('{{ $r->id }}') }">
            @if($picks)<x-list.tick :id="$r->id" :name="$r->name"/>@endif
            <td class="is-title"><span class="hc-l-text mon-name">{{ $r->name }}</span>
                {{-- On a phone: the stages he visited in, then every stage once the card is pressed. --}}
                <x-list.phone-all :words="array_map(fn ($s) => $s.' '.$r->stages[$s], array_keys(array_filter($r->stages)))" :name="$r->name"/></td>
            @foreach($stages as $s)<td class="num is-rest" data-label="{{ $s }}">{{ number_format($r->stages[$s]) }}</td>@endforeach
            <td class="num is-state"><strong>{{ number_format($r->total) }}</strong></td>
        </tr>
    @endforeach
    </tbody>
    <tfoot><tr>
        @if($picks)<td class="hc-l-tick"></td>@endif
        <th scope="row">{{ __('visits.statistics.totals') }}</th>@foreach($stages as $s)<td class="num" data-label="{{ $s }}">{{ number_format($totals[$s]) }}</td>@endforeach<td class="num is-state"><strong>{{ number_format($totals['total']) }}</strong></td>
    </tr></tfoot>

    <x-slot:foot><p class="hc-l-note">{{ __('visits.statistics.intro') }}</p></x-slot:foot>
</x-list.plain>
