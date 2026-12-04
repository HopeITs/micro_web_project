@php
    $sortable = \App\Services\Staff\AuditLogService::DESKTOP_SORT_KEYS;
    $headers = ['time' => __('audit.col.time'), 'user' => __('audit.col.user'), 'table' => __('audit.col.table'), 'description' => __('audit.col.description'), 'city' => __('audit.col.city')];
@endphp
<div>
    <x-hc.card :flush="true">
        @include('admin._audit-tabs', ['current' => 'admin.audit.desktop'])
        {{-- X7 T10d: the shared one-row list bar (no tabs: the history has no natural grouping). --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer>
                <x-hc.plain-filters :filters="$this->plainFilterSections()"/>
                <x-hc.date-range-filter/>
                <label class="hc-field" style="margin-block-end:12px"><span class="hc-label">{{ __('audit.user') }}</span><input type="search" class="hc-input" maxlength="100" wire:model.live.debounce.400ms="user" autocomplete="off"></label>
            </x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('audit.none')">{{ __('hc.no_results_hint') }}</x-hc.empty>
            @else
            <x-hc.sort-select :columns="\Illuminate\Support\Arr::only($headers, $sortable)" :sort="$sort ?: null" :dir="$dir"/>
            <table class="hc-table stack" data-smart="off">
                <thead><tr>@foreach($headers as $key => $title)@if(in_array($key, $sortable, true))<x-hc.sort-th :column="$key" :label="$title" :sort="$sort ?: null" :dir="$dir" wire:key="th-{{ $key }}"/>@else<th>{{ $title }}</th>@endif @endforeach</tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr wire:key="log-{{ $row['legacy_id'] ?? $loop->index }}-{{ $loop->index }}">
                        <td data-label="{{ __('audit.col.time') }}" class="num"><bdi class="ltr">{{ $row['time'] ?? '—' }}</bdi></td>
                        <td data-label="{{ __('audit.col.user') }}"><bdi>{{ $row['user'] ?? '—' }}</bdi></td>
                        <td data-label="{{ __('audit.col.table') }}"><bdi class="ltr">{{ $row['table'] ?? '—' }}</bdi></td>
                        <td data-label="{{ __('audit.col.description') }}" style="overflow-wrap:anywhere"><bdi>{{ $row['text'] }}</bdi></td>
                        <td data-label="{{ __('audit.col.city') }}">{{ $row['city'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>
        <x-hc.live-pager :rows="$rows"/>
    </x-hc.card>
</div>
