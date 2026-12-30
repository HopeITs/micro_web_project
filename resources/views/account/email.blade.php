@php($locale = app()->getLocale())
<x-layouts.hc :title="__('account.email_title')">
    <div class="hc-pf fm ac-page">
        <x-form.head :title="__('account.email_title')"/>
        @if(session('status'))<x-hc.alert type="success">{{ session('status') }}</x-hc.alert>@endif
        @if($pending === null)
            <form method="POST" action="{{ route('account.email.send', ['locale' => $locale]) }}" class="fm-with-bar" novalidate>@csrf
                <section class="hc-card fm-section">
                    <p class="ac-note">{{ __('account.email_intro', ['domain' => '@'.$domain]) }}</p>
                    <x-hc.field :label="__('account.email')" for="email" :required="true">
                        <div class="hc-input-icon">
                            <x-hc.icon name="mail" :size="18"/>
                            <input class="hc-input ltr" id="email" name="email" type="email" maxlength="190" value="{{ old('email', $suggested ?? '') }}" placeholder="{{ 'name@'.$domain }}" autocomplete="email" autocapitalize="none" spellcheck="false" required autofocus @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                        </div>
                    </x-hc.field>
                </section>
                <div class="fm-bar"><div class="fm-acts"><x-hc.button type="submit">{{ __('account.email_send') }}</x-hc.button></div></div>
            </form>
        @else
            @error('email')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
            <form method="POST" action="{{ route('account.email.confirm', ['locale' => $locale]) }}" class="fm-with-bar" novalidate>@csrf
                <section class="hc-card fm-section">
                    <p class="ac-note">{{ __('account.email_intro', ['domain' => '@'.$domain]) }}</p>
                    <x-hc.field :label="__('account.code')" for="code" :required="true" :hint="__('account.code_hint', ['email' => $pending, 'minutes' => $minutes])">
                        <input class="hc-input ltr hc-code-input" id="code" name="code" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" required autofocus @error('code') aria-invalid="true" aria-describedby="code-error" @else aria-describedby="code-hint" @enderror>
                    </x-hc.field>
                </section>
                {{-- The confirm button comes first in the page, so Enter in the code field confirms and does not start again. --}}
                <div class="fm-bar"><div class="fm-acts ac-acts">
                    <x-hc.button type="submit">{{ __('account.code_confirm') }}</x-hc.button>
                    <button type="submit" name="restart" value="1" class="hc-btn hc-btn-ghost" formnovalidate>{{ __('account.code_restart') }}</button>
                </div></div>
            </form>
        @endif
    </div>
</x-layouts.hc>
