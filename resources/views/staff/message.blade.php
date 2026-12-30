{{-- X17.6: sending a notice: one card, one save bar. --}}
@php
    $en = app()->getLocale() === 'en';
    $locale = app()->getLocale();
@endphp
<x-layouts.hc :title="__('staff.notifications.send_title')">
    <div class="hc-pf fm st-page">
        <x-hc.back :to="route('notifications.index', ['locale' => $locale])" :label="__('staff.notifications.title')"/>
        <x-form.head :title="__('staff.notifications.send_title')"/>
        {{-- Choosing another city reloads the page: its own form, so the message form holds only the message. --}}
        @if($cities->count() > 1)<form id="notice-city" method="GET" action="{{ route('notifications.create', ['locale' => $locale]) }}" hidden></form>@endif
        <div class="fm-main" x-data="formPage()" x-init="touched = {{ $errors->any() ? 'true' : 'false' }}">
            @if(session('status'))<x-hc.alert type="success" role="status">{{ session('status') }}</x-hc.alert>@endif
            <form method="POST" action="{{ route('notifications.send', ['locale' => $locale]) }}" class="fm-with-bar fm-main" novalidate>@csrf
                <input type="hidden" name="city" value="{{ $city }}">
                <section class="hc-card fm-section">
                    @if($errors->any())<x-form.errors :count="count($errors->keys())"/>@endif
                    <div class="fm-grid">
                        @if($cities->count() > 1)
                        <x-form.field :label="__('staff.notifications.city')" for="city-pick" size="m" data-form-skip>
                            <select class="hc-select" id="city-pick" name="city" form="notice-city" onchange="this.form.submit(); setTimeout(() => this.form.reset())">@foreach($cities as $c)<option value="{{ $c->id }}" @selected($c->id === $city)>{{ $en ? $c->name_en : $c->name_ar }}</option>@endforeach</select>
                        </x-form.field>
                        @endif
                        <x-form.field :label="__('staff.notifications.to')" for="to" size="m" :required="true" :error="$errors->first('to')">
                            <select class="hc-select" id="to" name="to"><option value="all" @selected(old('to', 'all') === 'all')>{{ __('staff.notifications.everyone') }}</option>
                                @foreach($recipients as $user)<option value="{{ $user->id }}" @selected((string) old('to') === (string) $user->id)>{{ $user->username }}</option>@endforeach</select>
                        </x-form.field>
                        <x-form.field :label="__('staff.notifications.date')" for="date" size="s" :error="$errors->first('date')">
                            <input class="hc-input num ltr" id="date" name="date" type="date" value="{{ old('date', now()->toDateString()) }}">
                        </x-form.field>
                        <x-form.field :label="__('staff.notifications.about')" for="title" size="w" :error="$errors->first('title')">
                            <input class="hc-input" id="title" name="title" maxlength="255" value="{{ old('title') }}">
                        </x-form.field>
                        <x-form.field :label="__('staff.notifications.body')" for="body" size="w" :required="true" :error="$errors->first('body')">
                            <textarea class="hc-textarea" id="body" name="body" rows="6" required>{{ old('body') }}</textarea>
                        </x-form.field>
                        @if($admin)
                        <x-form.field :label="__('staff.notifications.project')" for="project" size="m" :hint="__('staff.notifications.project_hint')" :error="$errors->first('project')">
                            <input class="hc-input num ltr" id="project" name="project" inputmode="numeric" maxlength="19" value="{{ old('project') }}">
                        </x-form.field>
                        @endif
                    </div>
                    <label class="st-mail"><input type="checkbox" name="email_copy" value="1" @checked(old('email_copy', '1') === '1')> {{ __('staff.notifications.email_copy') }}</label>
                    <p class="fm-note">{{ __('staff.notifications.send_intro') }}</p>
                </section>
                <x-form.bar><x-hc.button type="submit" icon="mail">{{ __('staff.notifications.send') }}</x-hc.button></x-form.bar>
            </form>
        </div>
    </div>
</x-layouts.hc>
