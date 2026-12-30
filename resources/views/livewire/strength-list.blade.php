{{-- X17.3: the strength scores in the list look (<x-list.plain>): one row per assessment, the chosen columns in their order; on a phone each row is a card. --}}
@php
    $en = app()->getLocale() === 'en';
    $kinds = ['number' => 'list', 'city' => 'list', 'score' => 'number', 'status' => 'list', 'profit' => 'number', 'currency' => 'list', 'version' => 'list', 'updated' => 'date'];
    $filters = $this->columnFilters();
    $columns = [];
    foreach ($shown as $key) {
        $columns[$key] = ['label' => $labels[$key], 'kind' => $kinds[$key] ?? 'text'] + (isset($filters[$key]) ? ['filter' => $filters[$key]] : []);
    }
    // What a phone card is made of, kept to the shown columns.
    $title = in_array('owner', $shown, true) ? 'owner' : (array_values(array_diff($shown, ['status']))[0] ?? $shown[0]);
    $custom = $shown !== \App\Services\Strength\StrengthListQuery::COLUMNS;
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :data-file-order="$fileOrder" :bar="$listBar" :all="__('strength.list.all_title')" :noun="__('strength.list.noun')" :count="trans_choice('strength.list.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sort" :dir="$direction" toggle="toggleColumnValue" :per-page="$perPageChoices" table="str-table {{ $custom ? 'is-all' : '' }}"
    :empty-title="__('strength.list.none')" :empty-text="__('strength.list.none_hint')" empty-icon="clipboard">
    <x-slot:tools><x-hc.column-picker :picker="$this->columnPicker()" :export="false"/></x-slot:tools>
    <x-slot:menu><button type="button" role="menuitem" x-on:click="setTimeout(() => $root.querySelector('.hc-column-picker > button').click())"><x-hc.icon name="table" :size="18"/>{{ __('lists.columns') }}</button></x-slot:menu>

    <tbody>
    @foreach($rows as $row)
        @php
            $url = route('strength.show', ['locale' => app()->getLocale(), 'project' => $row->project_id]);
            $cells = ['number' => $row->number, 'owner' => $row->owner, 'trade' => $row->trade, 'neighbourhood' => $row->neighbourhood, 'city' => $en ? $row->city_en : $row->city_ar,
                'score' => $row->score === null ? '' : number_format($row->score, 1), 'status' => $row->status === null ? '' : __('strength.status.'.$row->status),
                'profit' => $row->profit === null ? '' : number_format($row->profit, 2), 'currency' => (string) $row->currency, 'version' => (string) $row->rules_version,
                'updated' => $row->updated_on, 'by' => $row->updated_by];
            $words = [];
            foreach (array_diff(['number', 'score', 'trade'], [$title]) as $key) {
                if (in_array($key, $shown, true) && $cells[$key] !== '') {
                    $words[] = "\u{2068}".($key === 'score' ? $labels['score'].' ' : '').$cells[$key]."\u{2069}";
                }
            }
        @endphp
        <tr wire:key="sl-{{ $row->id }}" data-row="{{ $row->id }}" :class="{ 'is-picked': isOn('{{ $row->id }}') }">
            @if($picks)<x-list.tick :id="$row->id" :name="$row->number"/>@endif
            @foreach($shown as $key)
                <td data-label="{{ $labels[$key] }}" @class(['num' => in_array($key, $numeric, true), 'is-title' => $key === $title, 'is-state' => $key === 'status' && $title !== 'status', 'is-long' => mb_strlen($cells[$key]) > 14,
                    'is-rest' => ! in_array($key, [$title, 'status', 'number', 'score', 'trade'], true)])>
                    @if($cells[$key] === '')
                        <span class="hc-l-none">{{ __('hc.not_set') }}</span>
                    @elseif($key === 'number')
                        <a class="row-link" href="{{ $url }}"><span class="hc-pnum">{{ $cells[$key] }}</span></a>
                    @elseif($key === 'status')
                        <x-list.value :filter="$filters[$key]" :value="$row->status"><x-list.row-state :cell="['text' => $cells[$key], 'tone' => ['excellent' => 'ok', 'good' => 'info', 'fair' => 'warn', 'weak' => 'warn', 'rejected' => 'danger'][$row->status] ?? null, 'icon' => in_array($row->status, ['weak', 'rejected'], true) ? 'warning' : 'trend']"/></x-list.value>
                    @elseif($key === 'updated')
                        {{-- The day, and the hour under it. --}}
                        <span class="num">{{ substr($cells[$key], 0, 10) }}</span> <span class="rq-more">{{ substr($cells[$key], 11) }}</span>
                    @elseif(in_array($key, ['score', 'profit', 'currency', 'version'], true))
                        <x-list.value :filter="$filters[$key] ?? null" :value="$cells[$key]"><span class="hc-l-text ltr num" dir="ltr">{{ $cells[$key] }}</span></x-list.value>
                    @elseif($key === 'by')
                        <span class="str-by" title="{{ $cells[$key] }}">{{ $cells[$key] }}</span>
                    @else
                        <x-list.value :filter="$key === $title ? null : ($filters[$key] ?? null)" :value="$key === 'city' ? $row->city_id : $cells[$key]"><span class="hc-l-text">{{ $cells[$key] }}</span></x-list.value>
                    @endif
                    @if($key === $title)<x-list.phone-card :words="$words" :href="$url"/>@endif
                </td>
            @endforeach
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('strength.list.intro') }}</p></x-slot:foot>
</x-list.plain>
