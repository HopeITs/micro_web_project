<div>
    @php($en = app()->getLocale() === 'en')
    @php($locale = app()->getLocale())
    <x-hc.card :flush="true">
        {{-- X7 T10b: the shared list bar: tabs = the categories this account may open (with counts), search, cities, multi-choice filters, one Excel export. --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('hc.no_results')" icon="file">{{ __('attachments.no_results_hint') }}</x-hc.empty>
            @else
            @php($headers = ['name' => __('attachments.name'), 'type' => __('attachments.type'), 'owner' => __('attachments.owner'), 'city' => __('hc.city'), 'uploaded' => __('attachments.uploaded')])
            <x-hc.sort-select :columns="$headers" :sort="$sortKey" :dir="$sortDir"/>
            <table class="hc-table stack" data-smart="off">
                <thead><tr>@foreach($headers as $key => $title)<x-hc.sort-th :column="$key" :label="$title" :sort="$sortKey" :dir="$sortDir"/>@endforeach<th></th></tr></thead>
                <tbody>
                @foreach($rows as $r)
                    @php($url = route('attachments.file', ['locale' => $locale, 'attachment' => $r->id]))
                    <tr wire:key="a-{{ $r->id }}">
                        <td data-label="{{ __('attachments.name') }}" style="overflow-wrap:anywhere">
                            @if($r->available)<a class="row-link" href="{{ $url }}" target="_blank" rel="noopener" dir="auto">{{ $r->original_name ?: '#'.$r->id }}</a>
                            @else<span dir="auto">{{ $r->original_name ?: '#'.$r->id }}</span> <x-hc.badge tone="warn" title="{{ __('attachments.not_moved_hint') }}">{{ __('attachments.not_moved') }}</x-hc.badge>@endif
                        </td>
                        <td data-label="{{ __('attachments.type') }}">{{ $r->type_label ?? __('attachments.uncategorised') }}</td>
                        <td data-label="{{ __('attachments.owner') }}">
                            @if($r->project_id)
                                <a class="row-link" href="{{ route('projects.show', ['locale' => $locale, 'project' => $r->project_id]) }}#attachments"><x-hc.project-number :code="$r->city_code" :number="$r->project_number"/></a>
                                @if($r->project_name)<span class="muted"> · {{ $r->project_name }}</span>@endif
                            @else
                                <a class="row-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $r->person_id]) }}#attachments">{{ \App\Services\People\PeopleService::fullName($r) }}</a>
                            @endif
                        </td>
                        <td data-label="{{ __('hc.city') }}">{{ $en ? $r->city_en : $r->city_ar }}</td>
                        <td data-label="{{ __('attachments.uploaded') }}"><span class="num">{{ $r->uploaded_at ? substr((string) $r->uploaded_at, 0, 10) : '—' }}</span>@if($r->uploader) <span class="muted">· {{ $r->uploader }}</span>@endif</td>
                        <td>@if($r->available)<x-hc.button size="sm" variant="ghost" icon="install" :href="$url.'?download=1'">{{ __('attachments.download') }}</x-hc.button>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>

        @if($rows->lastPage() > 1)
        <div class="hc-pagination">
            <span>{{ __('hc.page', ['page' => $rows->currentPage(), 'pages' => $rows->lastPage()]) }}</span>
            <nav aria-label="pagination">
                <x-hc.button variant="secondary" size="sm" wire:click="previousPage" :disabled="$rows->onFirstPage()">{{ __('hc.previous') }}</x-hc.button>
                <x-hc.button variant="secondary" size="sm" wire:click="nextPage" :disabled="! $rows->hasMorePages()">{{ __('hc.next') }}</x-hc.button>
            </nav>
        </div>
        @endif
    </x-hc.card>
</div>
