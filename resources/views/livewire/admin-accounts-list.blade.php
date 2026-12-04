@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $cityName = fn ($c) => $c ? ($en ? $c->name_en : $c->name_ar) : '';
    $headers = ['username' => __('admin.username'), 'email' => __('admin.email'), 'roles' => __('admin.roles_col'), 'identities' => __('admin.identities'), 'status' => __('admin.status'), 'created' => __('admin.created')];
@endphp
<div>
    <x-hc.card :flush="true">
        {{-- X7 T10d: the shared one-row list bar: tabs with counts, search, cities, filters drawer, one Excel button. --}}
        <x-hc.list-bar :bar="$listBar" :export="true">
            <x-slot:drawer><x-hc.plain-filters :filters="$this->plainFilterSections()"/></x-slot:drawer>
        </x-hc.list-bar>

        <div class="hc-table-wrap" wire:loading.class="opacity-60">
            @if($rows->isEmpty())
                <x-hc.empty :title="__('admin.none')">{{ __('hc.no_results_hint') }}</x-hc.empty>
            @else
            <x-hc.sort-select :columns="\Illuminate\Support\Arr::except($headers, 'roles')" :sort="$sort ?: null" :dir="$dir"/>
            <table class="hc-table stack" data-smart="off">
                <thead><tr>@foreach($headers as $key => $title)@if($key === 'roles')<th>{{ $title }}</th>@else<x-hc.sort-th :column="$key" :label="$title" :sort="$sort ?: null" :dir="$dir" :num="$key === 'identities'" wire:key="th-{{ $key }}"/>@endif @endforeach</tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr wire:key="account-{{ $row->id }}">
                        <td data-label="{{ __('admin.username') }}"><a class="row-link" href="{{ route('admin.accounts.show', ['locale' => $locale, 'account' => $row->id]) }}"><bdi class="ltr">{{ $row->username }}</bdi></a> @if($row->self)<span class="muted">{{ __('admin.self_mark') }}</span>@endif</td>
                        <td data-label="{{ __('admin.email') }}" class="ltr">{{ $row->email ?: '—' }}</td>
                        <td data-label="{{ __('admin.roles_col') }}">
                            @forelse(collect($row->roles)->groupBy('role') as $role => $items)
                                <x-hc.badge :tone="$role === 'administrator' ? 'brand' : null" title="{{ collect($items)->map(fn ($i) => $cityName($i->city))->implode('، ') }}">{{ __('admin.bundles.'.$role) }} <span class="muted">{{ count($items) === $cityList->count() ? __('admin.all_short') : collect($items)->map(fn ($i) => $i->city?->code)->implode(' ') }}</span></x-hc.badge>
                            @empty<span class="muted">{{ __('admin.unassigned') }}</span>@endforelse
                        </td>
                        <td data-label="{{ __('admin.identities') }}" class="num">{{ $row->links }}</td>
                        <td data-label="{{ __('admin.status') }}">@if($row->disabled_at)<x-hc.badge tone="danger">{{ __('admin.disabled') }}</x-hc.badge>@else<x-hc.badge tone="ok">{{ __('admin.active') }}</x-hc.badge>@endif</td>
                        <td data-label="{{ __('admin.created') }}" class="num">{{ substr((string) $row->created_at, 0, 10) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @endif
        </div>
        <x-hc.live-pager :rows="$rows"/>
    </x-hc.card>
</div>
