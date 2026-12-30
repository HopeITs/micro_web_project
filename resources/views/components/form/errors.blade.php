{{-- X17.5 one line over a form that could not be saved: how many fields, and a button to the first one (forms.js opens its section and focuses it). --}}
@props(['count'])
<div class="hc-alert hc-alert-danger fm-errors" role="alert" data-form-errors>
    <x-hc.icon name="warning"/>
    <p>{{ __('applications.errors.fix', ['count' => $count]) }} <button type="button" class="hc-pf-link" @click="firstError()">{{ __('forms.page.first_error') }}</button></p>
</div>
