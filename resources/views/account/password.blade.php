<x-layouts.hc :title="__('account.change_title')">
    <div class="hc-pf fm ac-page">
        <x-form.head :title="__('account.change_title')"/>
        @if($forced)<x-hc.alert type="warning">{{ __('account.first_login') }}</x-hc.alert>@endif
        <form method="POST" action="{{ route('account.password.update', ['locale' => app()->getLocale()]) }}" class="fm-with-bar">@csrf
            <section class="hc-card fm-section">
                <p class="ac-note">{{ __('account.change_intro', ['min' => \App\Services\AccountPasswords::MIN_LENGTH]) }}</p>
                <x-hc.field :label="__('account.new_password')" for="password" :required="true"><x-hc.password id="password" autocomplete="new-password" required :invalid="$errors->has('password')"/></x-hc.field>
                <x-hc.field :label="__('account.confirm_password')" for="password_confirmation" :required="true"><x-hc.password id="password_confirmation" autocomplete="new-password" required/></x-hc.field>
            </section>
            <div class="fm-bar"><div class="fm-acts"><x-hc.button type="submit">{{ __('account.change') }}</x-hc.button></div></div>
        </form>
    </div>
</x-layouts.hc>
