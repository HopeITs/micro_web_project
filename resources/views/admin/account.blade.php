@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $comma = $en ? ', ' : '، ';
    $cityName = fn ($c) => $c ? ($en ? $c->name_en : $c->name_ar) : '';
    $roleName = fn ($id) => $id === null ? '—' : (__('admin.roles.'.$id) !== 'admin.roles.'.$id ? __('admin.roles.'.$id) : __('admin.role_other', ['id' => $id]));
    $cap = fn (string $capability) => __('admin.cap.'.$capability);
    $bundles = fn (array $roles) => collect($roles)->map(fn ($r) => __('admin.bundles.'.$r))->implode($comma);
    $base = ['locale' => $locale, 'account' => $account->id];
    // Capabilities grouped by their area (the part before the dot), so a city panel reads as short lists.
    $areas = fn (array $caps) => collect($caps)->groupBy(fn ($c) => explode('.', $c)[0]);
    $openCity = (int) old('city');
@endphp
<x-layouts.hc :title="$account->username">
    <div class="hc-pf fm adm-page adm-record" x-data="formPage()">
        <x-hc.back :to="route('admin.accounts.index', ['locale' => $locale])" :label="__('admin.back')"/>
        @include('admin._nav')

        <x-form.head :title="$account->username">
            <x-slot:facts>
                <li>@if($account->disabled_at)<span class="hc-l-state is-chip hc-tone-danger"><x-hc.icon name="x" :size="18"/><span>{{ __('admin.disabled') }}</span></span>@else<span class="hc-l-state is-chip hc-tone-ok"><x-hc.icon name="check" :size="18"/><span>{{ __('admin.active') }}</span></span>@endif</li>
                <li>{{ __('admin.created') }} <span class="num">{{ substr((string) $account->created_at, 0, 10) }}</span></li>
                <li>{{ $account->credential_legacy_user_id ? ($account->has_password ? __('admin.cred_web') : __('admin.cred_desktop')) : ($account->must_change ? __('admin.cred_one_time') : __('admin.cred_web')) }}</li>
            </x-slot:facts>
        </x-form.head>

        @if($self)<x-hc.alert type="info">{{ __('admin.self') }}</x-hc.alert>@endif
        @if(session('one_time_password'))
            <x-hc.alert type="warning" :title="__('admin.one_time_password')"><bdi dir="ltr"><code class="adm-secret">{{ session('one_time_password') }}</code></bdi><br>{{ __('admin.one_time_note') }}</x-hc.alert>
        @endif

        <section class="hc-card fm-section" aria-labelledby="adm-names">
            <h2 id="adm-names">{{ __('admin.names_title') }}</h2>
            <div class="adm-fact">
                <dl><dt>{{ __('admin.display_name_ar') }}</dt><dd dir="auto">{{ $account->display_name_ar ?: __('admin.none_held') }}</dd></dl>
                <p class="fm-note">{{ __('admin.display_name_hint') }}</p>
                @if($canEmail || $self)
                <details class="adm-edit" @if($errors->has('display_name_ar')) open @endif>
                    <summary>{{ __('admin.edit') }}<span class="sr-only"> {{ __('admin.display_name_ar') }}</span></summary>
                    <form method="POST" action="{{ route('admin.accounts.name', $base) }}" class="adm-line">@csrf
                        <x-hc.field :label="__('admin.display_name_ar')" for="display_name_ar"><input class="hc-input" id="display_name_ar" name="display_name_ar" maxlength="255" value="{{ old('display_name_ar', $account->display_name_ar) }}" data-display-name></x-hc.field>
                        <x-hc.button type="submit">{{ __('admin.save') }}</x-hc.button>
                    </form>
                </details>
                @endif
            </div>
            <div class="adm-fact">
                <dl><dt>{{ __('admin.email') }}</dt><dd><bdi class="ltr">{{ $account->email ?: __('admin.none_held') }}</bdi></dd></dl>
                <p class="fm-note">{{ __('admin.email_hint') }}</p>
                @if($canEmail)
                <details class="adm-edit" @if($errors->has('email')) open @endif>
                    <summary>{{ __('admin.edit') }}<span class="sr-only"> {{ __('admin.email') }}</span></summary>
                    <form method="POST" action="{{ route('admin.accounts.email', $base) }}" class="adm-line">@csrf
                        <x-hc.field :label="__('admin.email')" for="email"><input class="hc-input ltr" id="email" name="email" type="email" maxlength="190" value="{{ old('email', $account->email) }}"></x-hc.field>
                        <x-hc.button type="submit">{{ __('admin.save') }}</x-hc.button>
                    </form>
                </details>
                @else
                    @unless($self)<p class="fm-note">{{ __('admin.email_locked') }}</p>@endunless
                @endif
            </div>
        </section>

        <section class="hc-card fm-section" aria-labelledby="adm-roles">
            <h2 id="adm-roles">{{ __('admin.roles_perms') }}</h2>
            <div>
            @foreach($panels as $i => $panel)
                @php($city = $panel['city'])
                <x-form.fold id="city-{{ $city->id }}" :title="$cityName($city)" :note="count($panel['held']) ? $bundles($panel['held']) : __('admin.no_roles')"
                    :open="count($panels) === 1 || $openCity === (int) $city->id">
                    <dl class="adm-read">
                        <dt>{{ __('admin.roles_title') }}</dt><dd>{{ count($panel['held']) ? $bundles($panel['held']) : __('admin.no_roles') }}</dd>
                        <dt>{{ __('admin.capabilities') }} ({{ count($panel['active']) }})</dt>
                        <dd>@forelse($areas($panel['active']) as $area => $caps)<span class="adm-area">{{ $caps->map($cap)->implode($comma) }}</span>@empty{{ __('admin.none_held') }}@endforelse</dd>
                    </dl>
                    @if($panel['fixed'])<p class="fm-note">{{ __('admin.fixed') }}: {{ collect($panel['fixed'])->map($cap)->implode($comma) }}</p>@endif

                    @unless($self)
                    <details class="adm-edit" @if($openCity === (int) $city->id && $errors->any()) open @endif>
                        <summary>{{ __('admin.edit') }}<span class="sr-only"> {{ $cityName($city) }}</span></summary>
                        @if($panel['roles'])
                        <form method="POST" action="{{ route('admin.accounts.role', $base) }}" class="adm-line">@csrf
                            <input type="hidden" name="city" value="{{ $city->id }}">
                            <x-hc.field :label="__('admin.add_role')" for="role-{{ $city->id }}">
                                <select class="hc-select" id="role-{{ $city->id }}" name="role">@foreach($panel['roles'] as $role)@unless(in_array($role, $panel['held'], true))<option value="{{ $role }}">{{ __('admin.bundles.'.$role) }}</option>@endunless @endforeach</select>
                            </x-hc.field>
                            <x-hc.button type="submit" variant="secondary" icon="plus">{{ __('admin.apply_role') }}</x-hc.button>
                        </form>
                        @error('role')@if($openCity === (int) $city->id)<p class="hc-error" role="alert">{{ $message }}</p>@endif @enderror
                        @endif

                        <form method="POST" action="{{ route('admin.accounts.capabilities', $base) }}" class="adm-caps">@csrf
                            <input type="hidden" name="city" value="{{ $city->id }}">
                            @foreach($areas($panel['grantable']) as $area => $caps)
                                <div class="hc-choice fm-tight">
                                    @foreach($caps as $capability)<label><input type="checkbox" name="capabilities[]" value="{{ $capability }}" @checked(in_array($capability, $panel['active'], true))>{{ $cap($capability) }}</label>@endforeach
                                </div>
                            @endforeach
                            @error('capabilities')@if($openCity === (int) $city->id)<p class="hc-error" role="alert">{{ $message }}</p>@endif @enderror
                            <div><x-hc.button type="submit" icon="check">{{ __('admin.save_capabilities') }}</x-hc.button></div>
                        </form>

                        @if($panel['held'])
                        <ul class="adm-revoke">
                            @foreach($panel['held'] as $held)
                            <li><span>{{ __('admin.bundles.'.$held) }}</span>
                                <form method="POST" action="{{ route('admin.accounts.role-revoke', $base) }}" onsubmit="return confirm(@js(__('admin.confirm_revoke_role')))">@csrf
                                    <input type="hidden" name="city" value="{{ $city->id }}"><input type="hidden" name="role" value="{{ $held }}">
                                    <button class="hc-btn hc-btn-ghost hc-btn-sm fm-danger" type="submit" aria-label="{{ __('admin.revoke_role') }}: {{ __('admin.bundles.'.$held) }}"><x-hc.icon name="x" :size="16"/>{{ __('admin.revoke_role') }}</button>
                                </form>
                            </li>
                            @endforeach
                        </ul>
                        @endif
                    </details>
                    @endunless
                </x-form.fold>
            @endforeach
            </div>
        </section>

        <section class="hc-card fm-section" id="identities" aria-labelledby="adm-identities">
            <h2 id="adm-identities">{{ __('admin.identities_title') }}</h2>
            @if($links->isEmpty())
                <p class="fm-note">{{ __('admin.no_links') }}</p>
            @else
            <div class="hc-table-wrap">
            <table class="hc-table stack fm-table" data-smart="off">
                <thead><tr><th>{{ __('admin.identity') }}</th><th>{{ __('admin.city') }}</th><th>{{ __('admin.staff_role') }}</th><th>{{ __('admin.state') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($links as $link)
                <tr>
                    <td data-label="{{ __('admin.identity') }}"><bdi class="ltr">{{ $link->username }}</bdi> <span class="muted num">#{{ $link->legacy_user_id }}</span> @if($link->credential)<small class="adm-tag">{{ __('admin.credential_link') }}</small>@endif</td>
                    <td data-label="{{ __('admin.city') }}">{{ $cityName($link->city) }}</td>
                    <td data-label="{{ __('admin.staff_role') }}">{{ $roleName($link->role) }}</td>
                    <td data-label="{{ __('admin.state') }}">@if($link->revoked_at)<span class="hc-l-state is-chip hc-tone-danger"><x-hc.icon name="x" :size="18"/><span>{{ __('admin.link_revoked') }}</span></span>@elseif($link->user_disabled_at)<span class="hc-l-state is-chip hc-tone-warn"><x-hc.icon name="pause" :size="18"/><span>{{ __('admin.link_disabled') }}</span></span>@else<span class="hc-l-state is-chip hc-tone-ok"><x-hc.icon name="check" :size="18"/><span>{{ __('admin.link_active') }}</span></span>@endif</td>
                    <td class="fm-wide">@unless($self || ($link->credential && ! $link->revoked_at))
                        <form method="POST" action="{{ route('admin.accounts.link-state', $base + ['link' => $link->id]) }}">@csrf<input type="hidden" name="revoked" value="{{ $link->revoked_at ? 0 : 1 }}">
                            <x-hc.button type="submit" variant="ghost" size="sm" :class="$link->revoked_at ? '' : 'fm-danger'">{{ $link->revoked_at ? __('admin.restore') : __('admin.revoke') }}</x-hc.button></form>
                    @endunless</td>
                </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @endif
            @error('link')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
            @if($otherLinks)<p class="fm-note">{{ __('admin.other_links', ['count' => $otherLinks]) }}</p>@endif
            @if($candidates->isNotEmpty())
            <details class="adm-edit" @if($errors->has('identity') || $errors->has('identities')) open @endif>
                <summary>{{ __('admin.link_title') }}</summary>
                <form method="POST" action="{{ route('admin.accounts.link', $base) }}" class="adm-line">@csrf
                    <x-hc.field :label="__('admin.link_title')" for="identity" :hint="__('admin.link_hint')">
                        <select class="hc-select" id="identity" name="identity" required><option value="">{{ __('admin.choose') }}</option>
                            @foreach($candidates as $user)<option value="{{ $user->id }}">{{ $user->username }} — {{ $cityName($user->city_name) }} — {{ $roleName($user->role) }}@if($user->same) ★ {{ __('admin.same_name') }}@endif</option>@endforeach
                        </select>
                    </x-hc.field>
                    <x-hc.button type="submit">{{ __('admin.link') }}</x-hc.button>
                </form>
            </details>
            @endif
        </section>

        @unless($self)
        <section class="hc-card fm-section adm-status" id="status" aria-labelledby="adm-status">
            <h2 id="adm-status">{{ __('admin.status') }}</h2>
            <p class="fm-note">{{ __('admin.disable_note') }}</p>
            @if($canDisable && $account->disabled_at)
            {{-- Enabling brings the account's permissions back: they are shown first and kept or removed by choice. --}}
            @php($back = collect($panels)->filter(fn ($p) => $p['active'] !== [] || $p['held'] !== []))
            <div data-enable-review>
                @if($back->isNotEmpty())
                <h3>{{ __('admin.enable_review') }}</h3>
                <ul class="adm-back">
                    @foreach($back as $panel)
                    <li><strong>{{ $cityName($panel['city']) }}</strong>: {{ $panel['held'] ? $bundles($panel['held']) : __('admin.no_roles') }}
                        @if($panel['active'] !== [])<details><summary class="muted">{{ __('admin.capabilities') }} ({{ count($panel['active']) }})</summary><p class="fm-note">{{ collect($panel['active'])->map($cap)->implode($comma) }}</p></details>@endif
                    </li>
                    @endforeach
                </ul>
                @else
                <p class="fm-note">{{ __('admin.enable_none') }}</p>
                @endif
                @error('permissions')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
                <form method="POST" action="{{ route('admin.accounts.disable', $base) }}" class="adm-line">@csrf<input type="hidden" name="disabled" value="0">
                    @if($back->isNotEmpty())
                    <x-hc.button type="submit" name="permissions" value="keep">{{ __('admin.enable_keep') }}</x-hc.button>
                    <x-hc.button type="submit" name="permissions" value="clear" variant="secondary">{{ __('admin.enable_clear') }}</x-hc.button>
                    @else
                    <x-hc.button type="submit">{{ __('admin.enable') }}</x-hc.button>
                    @endif
                </form>
            </div>
            @elseif($canDisable)
            <form method="POST" action="{{ route('admin.accounts.disable', $base) }}" onsubmit="return confirm(@js(__('admin.confirm_disable')))">@csrf<input type="hidden" name="disabled" value="1">
                <x-hc.button type="submit" variant="danger">{{ __('admin.disable') }}</x-hc.button></form>
            @else
            <x-hc.alert type="info">{{ __('admin.cannot_disable') }}</x-hc.alert>
            @endif
        </section>
        @endunless
    </div>
</x-layouts.hc>
