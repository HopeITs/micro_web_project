{{-- X17.3.2: the executive files in the new list look (<x-list.plain>); the tabs are the state of the file. --}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $columns = ['number' => ['label' => __('executive.project_number'), 'kind' => 'text'], 'beneficiary' => ['label' => __('executive.beneficiary'), 'kind' => 'text'], 'city' => ['label' => __('hc.city'), 'kind' => 'text'],
        'file' => ['label' => __('executive.number'), 'kind' => 'text'], 'impound' => ['label' => __('executive.impound_type'), 'kind' => 'text', 'filter' => $picks['impound']],
        'begin' => ['label' => __('executive.begin'), 'kind' => 'date'], 'current' => ['label' => __('executive.current'), 'kind' => 'date'], 'months' => ['label' => __('executive.months'), 'kind' => 'number'],
        'expiry' => ['label' => __('executive.expires'), 'kind' => 'date', 'filter' => $picks['expiry']], 'state' => ['label' => __('executive.state')]];
    $icons = ['expired' => 'clock', 'soon' => 'clock', 'valid' => 'check', 'incomplete' => 'warning'];
    $none = '<span class="hc-l-none">—</span>';
@endphp
@php $ticks = $listBar['can_export']; @endphp
<x-list.plain :picks="$ticks" :data-file-order="$fileOrder" :bar="$listBar" :all="__('executive_list.all_title')" :noun="__('executive_list.title')" :count="trans_choice('executive_list.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sort" :dir="$direction" :per-page="$perPageChoices" table="mo-table is-exec" empty-icon="clipboard" :empty-title="__('executive_list.none')" :empty-text="__('executive_list.none_hint')">
    <x-slot:actions>
        {{-- X7 T12c: add an executive file from the list: choose the project by number or beneficiary name (only cities where executive files can be written). --}}
        @if($manages !== [])
            <livewire:project-picker target="executive.show" capability="executive_files.manage" :label="__('executive_list.add')" key="list-add"/>
        @endif
    </x-slot:actions>
    @if($manages !== [])
        <x-slot:last><th scope="col"><span class="sr-only">{{ __('executive_list.next') }}</span></th></x-slot:last>
    @endif

    <tbody>
    @foreach($rows as $row)
        @php($url = route('executive.show', ['locale' => $locale, 'project' => $row->project_id]))
        <tr wire:key="ef-{{ $row->id }}" @class(['is-late' => $row->status === 'expired']) data-row="{{ $row->id }}" :class="{ 'is-picked': isOn('{{ $row->id }}') }">
            @if($ticks)<x-list.tick :id="$row->id" :name="$row->number"/>@endif
            <td data-label="{{ $columns['number']['label'] }}"><a class="row-link hc-pnum" href="{{ $url }}">{{ $row->number }}</a></td>
            <td class="is-title" data-label="{{ $columns['beneficiary']['label'] }}">
                @if($row->beneficiary !== '')<a class="row-link" href="{{ $url }}"><span>{{ $row->beneficiary }}</span></a>@else{!! $none !!}@endif
                <x-list.phone-card :words="[$row->number, $row->expiry ? __('executive_list.ends', ['date' => $row->expiry]) : '']" :href="$url"/>
            </td>
            <td data-label="{{ $columns['city']['label'] }}">{{ $en ? $row->city_en : $row->city_ar }}</td>
            <td data-label="{{ $columns['file']['label'] }}">@if($row->file_number)<span class="ltr" dir="ltr">{{ $row->file_number }}</span>@else{!! $none !!}@endif</td>
            <td data-label="{{ $columns['impound']['label'] }}">@if($row->impound_type !== '')<x-list.value :filter="$picks['impound']" :value="$row->impound_type"><span class="hc-l-text">{{ $row->impound_type }}</span></x-list.value>@else{!! $none !!}@endif</td>
            @foreach(['begin' => $row->begin_on, 'current' => $row->current_on] as $key => $day)
                <td data-label="{{ $columns[$key]['label'] }}">@if($day)<span class="ltr num mo-date">{{ $day }}</span>@else{!! $none !!}@endif</td>
            @endforeach
            <td class="num" data-label="{{ $columns['months']['label'] }}">@if($row->months !== null){{ $row->months }}@else{!! $none !!}@endif</td>
            <td data-label="{{ $columns['expiry']['label'] }}">@if($row->expiry)<span class="ltr num mo-date">{{ $row->expiry }}</span>@else{!! $none !!}@endif</td>
            <td class="is-state" data-label="{{ $columns['state']['label'] }}"><x-list.row-state :cell="['text' => __('executive_list.tabs.'.$row->status), 'tone' => $row->status === 'expired' ? 'danger' : null, 'icon' => $icons[$row->status]]"/></td>
            @if($manages !== [])
                <td class="mo-act">@if(in_array($row->status, ['expired', 'soon'], true) && in_array((int) $row->city_id, $manages, true))<x-hc.button size="sm" variant="secondary" :href="$url" data-renew>{{ __('executive_list.renew') }}</x-hc.button>@endif</td>
            @endif
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('executive_list.intro') }}</p></x-slot:foot>
</x-list.plain>
