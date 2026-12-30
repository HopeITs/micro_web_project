{{-- X17.3: the files in the list look (<x-list.plain>): tabs = the categories this account may open. The name opens the file, the button at the end of the row downloads it. --}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $columns = ['name' => ['label' => __('attachments.name'), 'kind' => 'text'], 'type' => ['label' => __('attachments.type'), 'kind' => 'list'], 'owner' => ['label' => __('attachments.owner'), 'kind' => 'text'],
        'city' => ['label' => __('hc.city'), 'kind' => 'list'], 'uploaded' => ['label' => __('attachments.uploaded'), 'kind' => 'date']];
    foreach ($filters as $key => $filter) {
        $columns[$key]['filter'] = $filter;
    }
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :data-file-order="$fileOrder" :bar="$listBar" :all="__('attachments.all_title')" :noun="__('attachments.title')" :count="trans_choice('attachments.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sortKey" :dir="$sortDir" toggle="toggleColumnValue" :tabs-label="__('attachments.category')" table="att-table" empty-icon="file" :empty-text="__('attachments.no_results_hint')">
    <x-slot:last><th scope="col"><span class="sr-only">{{ __('attachments.download') }}</span></th></x-slot:last>

    <tbody>
    @foreach($rows as $r)
        @php
            $url = route('attachments.file', ['locale' => $locale, 'attachment' => $r->id]);
            $name = $r->original_name ?: '#'.$r->id;
            $type = $r->type_label ?? __('attachments.uncategorised');
            $ownerUrl = $r->project_id ? route('projects.show', ['locale' => $locale, 'project' => $r->project_id]).'#attachments' : route('people.show', ['locale' => $locale, 'person' => $r->person_id]).'#attachments';
            $owner = $r->project_id ? null : \App\Services\People\PeopleService::fullName($r);
        @endphp
        <tr wire:key="a-{{ $r->id }}" data-row="{{ $r->id }}" :class="{ 'is-picked': isOn('{{ $r->id }}') }">
            @if($picks)<x-list.tick :id="$r->id" :name="$name"/>@endif
            <td class="is-title is-long" data-label="{{ __('attachments.name') }}">
                @if($r->available)<a class="row-link" href="{{ $url }}" target="_blank" rel="noopener" title="{{ $name }}"><span dir="auto">{{ $name }}</span></a>
                @else<span class="hc-l-text" dir="auto">{{ $name }}</span>@endif
                {{-- The second line of a phone card: the type and whose file it is. --}}
                <span class="hc-l-sub"><bdi>{{ $type }}</bdi> • <a href="{{ $ownerUrl }}">@if($r->project_id)<x-hc.project-number :code="$r->city_code" :number="$r->project_number"/>@else{{ $owner }}@endif</a></span>
            </td>
            <td class="is-long" data-label="{{ __('attachments.type') }}"><x-list.value :filter="$filters['type'] ?? null" :value="$r->attachment_type_id"><span class="hc-l-text">{{ $type }}</span></x-list.value></td>
            <td class="is-long" data-label="{{ __('attachments.owner') }}">
                @if($r->project_id)
                    <a class="row-link" href="{{ $ownerUrl }}"><x-hc.project-number :code="$r->city_code" :number="$r->project_number"/></a>
                    @if($r->project_name)<span class="rq-more">{{ $r->project_name }}</span>@endif
                @else
                    <a class="row-link" href="{{ $ownerUrl }}"><span>{{ $owner }}</span></a>
                @endif
            </td>
            <td data-label="{{ __('hc.city') }}"><x-list.value :filter="$filters['city'] ?? null" :value="$r->city_id">{{ $en ? $r->city_en : $r->city_ar }}</x-list.value></td>
            <td data-label="{{ __('attachments.uploaded') }}"><span class="num">{{ $r->uploaded_at ? substr((string) $r->uploaded_at, 0, 10) : '—' }}</span>@if($r->uploader)<span class="rq-more">{{ $r->uploader }}</span>@endif</td>
            <td class="is-state">
                @if($r->available)
                    <a class="hc-l-btn att-get" href="{{ $url }}?download=1" aria-label="{{ __('attachments.download') }}: {{ $name }}" data-row-action><x-hc.icon name="download" :size="18"/><span>{{ __('attachments.download') }}</span></a>
                @else
                    <span title="{{ __('attachments.not_moved_hint') }}"><x-list.row-state :cell="['text' => __('attachments.not_moved'), 'tone' => null, 'icon' => 'info']"/></span>
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>

    <x-slot:foot><p class="hc-l-note">{{ __('attachments.intro') }}</p></x-slot:foot>
</x-list.plain>
