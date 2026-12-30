@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $cityName = fn ($c) => $c ? ($en ? $c->name_en : $c->name_ar) : '';
    $roleName = fn ($id) => $id === null ? '—' : (__('admin.roles.'.$id) !== 'admin.roles.'.$id ? __('admin.roles.'.$id) : __('admin.role_other', ['id' => $id]));
@endphp
<x-layouts.hc :title="__('admin.staff_title')">
    <div class="hc-pf fm adm-page">
        @include('admin._nav')
        <x-form.head :title="__('admin.staff_title')"/>
        <p class="fm-note">{{ __('admin.staff_intro') }}</p>

        <nav class="hc-l-tabs adm-tabs" aria-label="{{ __('admin.city') }}">
            <a class="hc-l-tab" href="{{ route('admin.staff', ['locale' => $locale]) }}" @if(empty($filters['city'])) aria-current="page" @endif>{{ __('admin.all_cities') }}</a>
            @foreach($cities as $c)
                <a class="hc-l-tab" href="{{ route('admin.staff', ['locale' => $locale, 'city' => $c->id]) }}" @if((int) ($filters['city'] ?? 0) === (int) $c->id) aria-current="page" @endif>{{ $cityName($c) }} <bdi class="adm-city-code">{{ $c->code }}</bdi></a>
            @endforeach
        </nav>

        <div class="hc-card fm-section adm-folds">
        @foreach($groups as $group)
            <x-form.fold :title="$cityName($group['city'])" :note="__('admin.staff_counts', ['accounts' => $group['users']->count(), 'desktop' => $group['desktop']->count()])" :open="count($groups) === 1">
                <div>
                    <h3>{{ __('admin.staff_web') }}</h3>
                    <div class="hc-table-wrap"><table class="hc-table stack fm-table" data-smart="off">
                        <thead><tr><th>{{ __('admin.username') }}</th><th>{{ __('admin.staff_roles') }}</th><th class="num">{{ __('admin.staff_tasks') }}</th></tr></thead>
                        <tbody>
                        @forelse($group['users'] as $u)
                            <tr>
                                <td data-label="{{ __('admin.username') }}"><a class="row-link ltr adm-link" href="{{ route('admin.accounts.show', ['locale' => $locale, 'account' => $u->id]) }}">{{ $u->username }}</a> @if($u->disabled)<span class="hc-l-state is-chip hc-tone-danger"><x-hc.icon name="x" :size="16"/><span>{{ __('admin.disabled') }}</span></span>@endif</td>
                                <td data-label="{{ __('admin.staff_roles') }}">{{ collect($u->roles)->map(fn ($r) => __('admin.bundles.'.$r))->implode($en ? ', ' : '، ') ?: '—' }}</td>
                                <td data-label="{{ __('admin.staff_tasks') }}" class="num">{{ $u->tasks }}</td>
                            </tr>
                        @empty<tr><td colspan="3" class="muted">{{ __('admin.none') }}</td></tr>@endforelse
                        </tbody>
                    </table></div>
                </div>
                <div>
                    <h3>{{ __('admin.staff_desktop') }}</h3>
                    <div class="hc-table-wrap"><table class="hc-table stack fm-table" data-smart="off">
                        <thead><tr><th>{{ __('admin.staff_user') }}</th><th>{{ __('admin.staff_role') }}</th><th>{{ __('admin.staff_account') }}</th></tr></thead>
                        <tbody>
                        @forelse($group['desktop'] as $d)
                            <tr>
                                <td data-label="{{ __('admin.staff_user') }}"><bdi class="ltr">{{ $d->username }}</bdi> <span class="muted num">#{{ $d->legacy_user_id }}</span> @foreach($d->flags as $f)<small class="adm-tag">{{ __('admin.flags.'.$f) }}</small>@endforeach @if($d->disabled)<span class="hc-l-state is-chip hc-tone-danger"><x-hc.icon name="x" :size="16"/><span>{{ __('admin.disabled') }}</span></span>@endif</td>
                                <td data-label="{{ __('admin.staff_role') }}">{{ $roleName($d->role) }}</td>
                                <td data-label="{{ __('admin.staff_account') }}">@if($d->account_id)<a class="row-link ltr adm-link" href="{{ route('admin.accounts.show', ['locale' => $locale, 'account' => $d->account_id]) }}">{{ $d->account }}</a>@if($d->link_revoked) <span class="hc-l-state is-chip hc-tone-danger"><x-hc.icon name="x" :size="16"/><span>{{ __('admin.link_revoked') }}</span></span>@endif @else<span class="muted">{{ __('admin.unlinked') }}</span>@endif</td>
                            </tr>
                        @empty<tr><td colspan="3" class="muted">{{ __('admin.staff_empty') }}</td></tr>@endforelse
                        </tbody>
                    </table></div>
                </div>
            </x-form.fold>
        @endforeach
        </div>
    </div>
</x-layouts.hc>
