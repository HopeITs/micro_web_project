@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
    $cityName = fn ($c) => $c ? ($en ? $c->name_en : $c->name_ar) : '';
    $roleName = fn ($id) => $id === null ? '—' : (__('admin.roles.'.$id) !== 'admin.roles.'.$id ? __('admin.roles.'.$id) : __('admin.role_other', ['id' => $id]));
    $involved = $groups->flatMap(fn ($group) => $group->identities)->pluck('city')->unique()->values();
    $oldIds = array_map('intval', (array) old('identities'));
    // Which of the two forms was sent (only the reviewed one carries these).
    $reviewed = old('identities') !== null || old('credential') !== null || old('confirm') !== null;
    $bad = fn (string $field, bool $mine) => $mine ? $errors->first($field) : '';
@endphp
<x-layouts.hc :title="__('admin.new')">
    <div class="hc-pf fm adm-page adm-narrow">
        <x-hc.back :to="route('admin.accounts.index', ['locale' => $locale])" :label="__('admin.back')"/>
        @include('admin._nav')
        <x-form.head :title="__('admin.new')"/>
        <p class="fm-note">{{ __('admin.new_choose') }}</p>

        <div class="fm-with-bar" x-data="formPage({ scoped: true })">
            <section class="hc-card fm-section" id="plain" aria-labelledby="adm-plain">
                <h2 id="adm-plain">{{ __('admin.plain_title') }}</h2>
                <p class="fm-note">{{ __('admin.plain_intro') }}</p>
                <form id="adm-plain-form" method="POST" action="{{ route('admin.accounts.store-plain', ['locale' => $locale]) }}" class="fm-main">@csrf
                    <div class="fm-grid">
                        <x-hc.field class="fm-m" :label="__('admin.username')" for="plain-username" :required="true" :error="$bad('username', ! $reviewed)"><input class="hc-input ltr" id="plain-username" name="username" maxlength="200" required value="{{ old('username') }}" autocomplete="off"></x-hc.field>
                        <x-hc.field class="fm-l" :label="__('admin.email')" for="plain-email" :required="true" :hint="__('admin.email_hint')" :error="$bad('email', ! $reviewed)"><input class="hc-input ltr" id="plain-email" name="email" type="email" maxlength="190" required value="{{ old('email') }}" autocomplete="off"></x-hc.field>
                        <x-hc.field class="fm-l" :label="__('admin.display_name_ar')" for="plain-name" :hint="__('admin.display_name_hint')" :error="$bad('display_name_ar', ! $reviewed)"><input class="hc-input" id="plain-name" name="display_name_ar" maxlength="255" value="{{ old('display_name_ar') }}" autocomplete="off"></x-hc.field>
                    </div>
                    <h3>{{ __('admin.role_per_city') }}</h3>
                    <div class="fm-grid">
                        @foreach($cities as $city)
                        <x-hc.field class="fm-s" :label="$cityName($city)" :for="'plain-role-'.$city->id">
                            <select class="hc-select" id="plain-role-{{ $city->id }}" name="roles[{{ $city->id }}]"><option value="">{{ __('admin.role_none_short') }}</option>
                                @foreach($roles as $role)<option value="{{ $role }}" @selected(old('roles.'.$city->id) === $role)>{{ __('admin.bundles.'.$role) }}</option>@endforeach</select>
                        </x-hc.field>
                        @endforeach
                    </div>
                    @if($bad('roles', ! $reviewed))<p class="hc-error" role="alert">{{ $bad('roles', ! $reviewed) }}</p>@endif
                </form>
            </section>
            <x-form.bar><x-hc.button type="submit" form="adm-plain-form" icon="plus">{{ __('admin.create_plain') }}</x-hc.button></x-form.bar>
        </div>

        <div class="fm-with-bar" x-data="formPage({ scoped: true })">
            <section class="hc-card fm-section" id="reviewed" aria-labelledby="adm-reviewed">
                <h2 id="adm-reviewed">{{ __('admin.new_title') }}</h2>
                <p class="fm-note">{{ __('admin.new_intro') }}</p>
                @if($groups->isEmpty())
                    <x-hc.empty :title="__('admin.no_candidates')" icon="users">{{ __('admin.no_candidates_hint') }}</x-hc.empty>
                @else
                <form id="adm-reviewed-form" method="POST" action="{{ route('admin.accounts.store', ['locale' => $locale]) }}" class="fm-main">@csrf
                    <div>
                    @foreach($groups as $group)
                        <fieldset class="adm-group">
                            <legend><bdi class="ltr">{{ $group->username }}</bdi> @if($group->identities->count() > 1)<span class="hc-l-state is-chip hc-tone-review"><x-hc.icon name="copy" :size="16"/><span>{{ __('admin.duplicates', ['count' => $group->identities->count()]) }}</span></span>@endif</legend>
                            @foreach($group->identities as $user)
                            <div class="adm-identity">
                                <div class="hc-choice fm-tight"><label><input type="checkbox" name="identities[]" value="{{ $user->id }}" @checked(in_array($user->id, $oldIds, true))>{{ $cityName($user->city_name) }} · {{ $roleName($user->role) }} <span class="muted num">#{{ $user->legacy_user_id }}</span></label></div>
                                @if($user->credential_ok)
                                    <div class="hc-choice fm-tight"><label><input type="radio" name="credential" value="{{ $user->id }}" @checked((int) old('credential') === $user->id)>{{ __('admin.credential') }}</label></div>
                                @else
                                    <span class="hc-hint">{{ __('admin.credential_unusable') }}</span>
                                @endif
                                @foreach($user->flags as $flag)<small class="adm-tag">{{ __('admin.flags.'.$flag) }}</small>@endforeach
                            </div>
                            @endforeach
                        </fieldset>
                    @endforeach
                    </div>
                    @foreach(['identities', 'credential'] as $field)@error($field)<p class="hc-error" role="alert">{{ $message }}</p>@enderror @endforeach
                    <div class="fm-grid">
                        <x-hc.field class="fm-m" :label="__('admin.account_username')" for="username" :error="$bad('username', $reviewed)"><input class="hc-input ltr" id="username" name="username" maxlength="200" value="{{ old('username') }}" autocomplete="off"></x-hc.field>
                        <x-hc.field class="fm-m" :label="__('admin.email')" for="email" :hint="__('admin.email_from_identity')" :error="$bad('email', $reviewed)"><input class="hc-input ltr" id="email" name="email" type="email" maxlength="190" value="{{ old('email') }}" autocomplete="off"></x-hc.field>
                        <x-hc.field class="fm-m" :label="__('admin.display_name_ar')" for="name" :hint="__('admin.display_name_hint')" :error="$bad('display_name_ar', $reviewed)"><input class="hc-input" id="name" name="display_name_ar" maxlength="255" value="{{ old('display_name_ar') }}" autocomplete="off"></x-hc.field>
                    </div>
                    <h3>{{ __('admin.role_per_city') }}</h3>
                    <div class="fm-grid">
                        @foreach($cities as $city)
                        @if($involved->contains((int) $city->id))
                        <x-hc.field class="fm-s" :label="$cityName($city)" :for="'role-'.$city->id">
                            <select class="hc-select" id="role-{{ $city->id }}" name="roles[{{ $city->id }}]"><option value="">{{ __('admin.role_none') }}</option>
                                @foreach($roles as $role)<option value="{{ $role }}" @selected(old('roles.'.$city->id) === $role)>{{ __('admin.bundles.'.$role) }}</option>@endforeach</select>
                        </x-hc.field>
                        @endif
                        @endforeach
                    </div>
                    <div class="hc-choice fm-tight"><label><input type="checkbox" name="confirm" value="1" required>{{ __('admin.confirm') }}</label></div>
                    @error('confirm')<p class="hc-error" role="alert">{{ $message }}</p>@enderror
                </form>
                @endif
            </section>
            @if($groups->isNotEmpty())<x-form.bar><x-hc.button type="submit" form="adm-reviewed-form" icon="check">{{ __('admin.create') }}</x-hc.button></x-form.bar>@endif
        </div>
    </div>
</x-layouts.hc>
