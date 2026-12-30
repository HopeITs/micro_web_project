{{--
    The executive file of a project (M4.10) in the look of X17.5: a short form, so one card and one save bar; deleting is the rare action of
    the bar. Who only reads gets the values as text. ExecutiveFileService rechecks every write.
--}}
@php
    $manage = $panel['canManage'];
    $file = $panel['file'];
    $project = $panel['project'];
@endphp
<div class="fm-form" x-data="formPage()">
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @if($noLegalWarning)<x-hc.alert type="warning">{{ __('executive.no_legal') }}</x-hc.alert>@endif
    @error('file')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if($errors->has('form.*'))<x-form.errors :count="count($errors->get('form.*'))"/>@endif
    @if(! $manage)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('executive.read_only') }}</p>@endif

    <form wire:submit="save" class="fm-with-bar">
    <section class="hc-card fm-section" aria-labelledby="exe-title">
        <h2 id="exe-title">{{ $file ? __('executive.file').' '.$file->file_number : __('executive.new') }}</h2>
        <dl class="fm-figures">
            <div><dt>{{ __('executive.beneficiary') }}</dt><dd dir="auto">{{ $panel['beneficiary'] !== '' ? $panel['beneficiary'] : __('hc.not_set') }}</dd></div>
            <div><dt>{{ __('executive.project_name') }}</dt><dd dir="auto">{{ $project->name ?: __('hc.not_set') }}</dd></div>
        </dl>
        @if(! $file && ! $manage)
            <p class="muted">{{ __('executive.none') }}</p>
        @elseif($manage)
            @if(! $file)<p class="muted">{{ __('executive.none_yet') }}</p>@endif
            <div class="fm-grid">
                <x-form.field size="s" :label="__('executive.number')" for="exe-number" :error="$errors->first('form.number')" :required="true">
                    <input class="hc-input ltr" id="exe-number" wire:model="form.number" maxlength="50" autocomplete="off">
                </x-form.field>
                <x-form.field size="s" :label="__('executive.begin')" for="exe-begin" :error="$errors->first('form.begin_date')" :required="true">
                    <input class="hc-input num ltr" type="date" id="exe-begin" wire:model.live="form.begin_date">
                </x-form.field>
                <x-form.field size="s" :label="__('executive.current')" for="exe-current" :error="$errors->first('form.current_date')" :hint="$file ? null : __('executive.current_hint')">
                    <input class="hc-input num ltr" type="date" id="exe-current" wire:model.live="form.current_date">
                </x-form.field>
                <x-form.field size="s" :label="__('executive.months')" for="exe-months" :error="$errors->first('form.months')" :hint="__('executive.months_hint')">
                    <input class="hc-input num ltr" inputmode="numeric" id="exe-months" wire:model.live="form.months" autocomplete="off">
                </x-form.field>
                <x-form.field size="s" :label="__('executive.expires')" for="exe-expires" :hint="__('executive.expires_hint')">
                    <output class="fm-value num ltr" id="exe-expires">{{ $expires ?? '—' }}</output>
                </x-form.field>
                <x-form.field size="s" :label="__('executive.impound_date')" for="exe-impound-date" :error="$errors->first('form.impound_date')">
                    <input class="hc-input num ltr" type="date" id="exe-impound-date" wire:model="form.impound_date">
                </x-form.field>
                <x-form.field size="l" :label="__('executive.impound_type')" for="exe-impound-type" :error="$errors->first('form.impound_type')">
                    <input class="hc-input" id="exe-impound-type" wire:model="form.impound_type" maxlength="100" autocomplete="off">
                </x-form.field>
            </div>
            <p class="hc-hint">{{ __('executive.notice_hint') }}</p>
            @if($panel['noLegal'])<x-hc.alert type="warning">{{ __('executive.no_legal') }}</x-hc.alert>@endif
        @else
            <div class="fm-grid">
                <x-form.field read size="s" :label="__('executive.number')" :value="$file->file_number"/>
                <x-form.field read size="s" :label="__('executive.begin')" :value="$file->begin_on"/>
                <x-form.field read size="s" :label="__('executive.current')" :value="$file->current_on"/>
                <x-form.field read size="s" :label="__('executive.months')" :value="$file->months"/>
                <x-form.field read size="s" :label="__('executive.expires')" :value="$panel['expires']"/>
                <x-form.field read size="s" :label="__('executive.impound_date')" :value="$file->impound_on"/>
                <x-form.field read size="l" :label="__('executive.impound_type')" :value="$file->impound_type"/>
            </div>
        @endif
    </section>
    @if($manage)
    <x-form.bar>
        <x-slot:state>@if($file){{ __('forms.page.saved') }}@endif</x-slot:state>
        @if($file)
        <x-slot:more>
            <x-hc.button type="button" variant="ghost" icon="x" class="fm-danger" wire:click="delete" wire:confirm="{{ __('executive.delete_confirm') }}" wire:loading.attr="disabled" wire:target="delete">{{ __('executive.delete') }}</x-hc.button>
        </x-slot:more>
        @endif
        <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $file ? __('executive.save') : __('executive.create') }}</x-hc.button>
    </x-form.bar>
    @endif
    </form>
</div>
