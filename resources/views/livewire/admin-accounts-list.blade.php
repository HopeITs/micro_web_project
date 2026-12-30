{{-- X17.6: the staff accounts in the list look (<x-list.plain>). The name opens the account's page, where everything is changed. --}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $cityName = fn ($c) => $c ? ($en ? $c->name_en : $c->name_ar) : '';
    $columns = ['username' => ['label' => __('admin.username'), 'kind' => 'text'], 'email' => ['label' => __('admin.email'), 'kind' => 'text'],
        'roles' => ['label' => __('admin.roles_col'), 'filter' => $this->columnPick('role')], 'identities' => ['label' => __('admin.identities'), 'kind' => 'number'],
        'created' => ['label' => __('admin.created'), 'kind' => 'date'], 'status' => ['label' => __('admin.status'), 'kind' => 'list', 'filter' => $this->columnPick('status')]];
@endphp
@php $picks = $listBar['can_export']; @endphp
<x-list.plain :picks="$picks" :bar="$listBar" :all="__('admin.title')" :noun="__('admin.nav')" :count="trans_choice('admin.count', $rows->total(), ['count' => number_format($rows->total())])"
    :rows="$rows" :columns="$columns" :sort="$sort" :dir="$dir" :hint="__('admin.search_placeholder')" table="adm-accounts" class="adm-list"
    :empty-title="__('admin.none')" :empty-text="__('hc.no_results_hint')" empty-icon="users">
    <x-slot:actions>
        <x-hc.button size="sm" icon="plus" :href="route('admin.accounts.new', ['locale' => $locale])"><span>{{ __('admin.new') }}</span></x-hc.button>
    </x-slot:actions>

    <tbody>
    @foreach($rows as $row)
        @php
            $url = route('admin.accounts.show', ['locale' => $locale, 'account' => $row->id]);
            $held = collect($row->roles)->groupBy('role')->map(fn ($items, $role) => [
                'name' => __('admin.bundles.'.$role),
                'where' => count($items) === $cityList->count() ? __('admin.all_short') : collect($items)->map(fn ($i) => $i->city?->code)->implode(' '),
                'cities' => collect($items)->map(fn ($i) => $cityName($i->city))->implode($en ? ', ' : '، '),
            ]);
        @endphp
        <tr wire:key="account-{{ $row->id }}" data-row="{{ $row->id }}" :class="{ 'is-picked': isOn('{{ $row->id }}') }">
            @if($picks)<x-list.tick :id="$row->id" :name="$row->username"/>@endif
            <td class="is-title"><a class="row-link" href="{{ $url }}"><span><bdi dir="ltr">{{ $row->username }}</bdi></span></a>@if($row->self)<span class="hc-l-unit">{{ __('admin.self_mark') }}</span>@endif
                <x-list.phone-card :words="[$held->pluck('name')->implode($en ? ', ' : '، ') ?: __('admin.unassigned'), (string) $row->email]" :href="$url"/></td>
            <td data-label="{{ __('admin.email') }}"><bdi class="ltr adm-mail">{{ $row->email ?: '—' }}</bdi></td>
            <td data-label="{{ __('admin.roles_col') }}" class="adm-roles">
                @forelse($held as $role)
                    <span class="adm-role" title="{{ $role['cities'] }}">{{ $role['name'] }} <small>{{ $role['where'] }}</small></span>
                @empty<span class="hc-l-none">{{ __('admin.unassigned') }}</span>@endforelse
            </td>
            <td class="num" data-label="{{ __('admin.identities') }}">{{ $row->links }}</td>
            <td data-label="{{ __('admin.created') }}"><span class="ltr num adm-nowrap">{{ substr((string) $row->created_at, 0, 10) }}</span></td>
            <td class="is-state"><x-list.row-state :cell="$row->disabled_at ? ['text' => __('admin.disabled'), 'tone' => 'danger', 'icon' => 'x'] : ['text' => __('admin.active'), 'tone' => null, 'icon' => 'check']"/></td>
        </tr>
    @endforeach
    </tbody>
</x-list.plain>
