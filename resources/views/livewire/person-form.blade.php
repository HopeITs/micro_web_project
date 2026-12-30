{{--
    Creating or editing a person (M4.3) in the look of X17.5: the groups of the paper as a list of sections with one open at a time, and one
    save bar. The fields, their order, names and rules are those of PersonFields; the identity document is an extra, folded under the identity.
--}}
<div x-data="formPage()" class="fm-form">
    @php
        $en = app()->getLocale() === 'en';
        $locale = app()->getLocale();
        $live = ['first_name', 'last_name', 'father_name', 'national_number'];
        // Military service is shown for men only, as the desktop does.
        $shown = array_filter($groups, fn ($group) => $group !== 'military' || ($person['sex'] ?? '') === 'male', ARRAY_FILTER_USE_KEY);
        $filled = fn (array $fields) => count(array_filter(array_keys($fields), fn ($f) => trim((string) ($person[$f] ?? '')) !== ''));
        $steps = [];
        foreach ($shown as $group => $fields) {
            if ($group === 'document') {
                continue;
            }
            $all = $group === 'identity' ? $fields + $shown['document'] : $fields;
            $keys = array_map(fn ($f) => 'person.'.$f, array_keys($all));
            $keys = $group === 'identity' ? [...$keys, 'family_number', 'confirm'] : $keys;
            $missing = [];
            foreach ($all as $field => $spec) {
                if (($spec['required'] ?? false) && trim((string) ($person[$field] ?? '')) === '') {
                    $missing[] = __('people.fields.'.$field);
                }
            }
            $steps[] = ['key' => $group, 'anchor' => 'step-'.$group, 'title' => __('people.groups.'.$group), 'filled' => $filled($all), 'total' => count($all),
                'missing' => $missing, 'errors' => count(array_intersect($errors->keys(), $keys))];
        }
    @endphp
    <div class="fm-body">
    <x-form.steps :steps="$steps" :label="__('forms.page.sections')"/>
    <form wire:submit="save" class="fm-main">
        @if($errors->any() && ! $errors->has('confirm'))<x-form.errors :count="count($errors->all())"/>@endif

        @foreach($steps as $step)
        @php($group = $step['key'])
        <x-form.section :id="$step['anchor']" wire:key="{{ $step['anchor'] }}" :title="$step['title']" :first="$group === 'identity'">
            @if($group === 'identity')
                @if($cities->isNotEmpty())
                <div class="fm-grid">
                    <x-form.field :label="__('hc.city')" for="city" size="m" :required="true">
                        <select class="hc-select" id="city" wire:model.live="city">@foreach($cities as $c)<option value="{{ $c->id }}">{{ $en ? $c->name_en : $c->name_ar }}</option>@endforeach</select>
                    </x-form.field>
                    <x-form.field :label="__('people.family_number')" for="family_number" size="m" :hint="__('people.family_number_hint')" :error="$errors->first('family_number')">
                        <input class="hc-input ltr" id="family_number" wire:model.live.debounce.400ms="familyNumber" maxlength="50" autocomplete="off">
                    </x-form.field>
                </div>
                @endif
                @if($duplicates || $holders->isNotEmpty())
                <x-hc.alert type="warning" :title="__('people.duplicates_title')">
                    @foreach($duplicates as $d)
                        <a class="row-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $d->id]) }}" target="_blank">{{ $d->name }}</a>
                        — {{ $d->city }} · {{ __('people.dup_'.$d->reason) }}@if($d->national_number) · <span class="ltr">{{ $d->national_number }}</span>@endif
                        @if($d->projects) · {{ __('people.projects') }}: <span class="ltr">{{ implode('، ', $d->projects) }}</span>@endif<br>
                    @endforeach
                    @foreach($holders as $h)
                        <a class="row-link" href="{{ route('people.show', ['locale' => $locale, 'person' => $h->id]) }}" target="_blank">{{ $h->name }}</a> — {{ __('people.dup_family') }}<br>
                    @endforeach
                    <span class="hc-choice fm-checks" style="margin-block-start:8px"><label><input type="checkbox" wire:model.live="confirmed">{{ __('people.not_same_person') }}</label></span>
                </x-hc.alert>
                @endif
                @error('confirm')<x-hc.alert type="danger"><span class="hc-error">{{ $message }}</span></x-hc.alert>@enderror
                @include('people._id-scan', ['target' => 'person'])
            @endif

            @foreach($group === 'identity' ? ['identity', 'document'] : [$group] as $part)
                @php($fields = $shown[$part])
                @if($part === 'document')
                <x-form.fold wire:key="pg-document" data-group="document" :title="__('people.groups.document')" :note="__('forms.page.filled', ['filled' => $filled($fields), 'total' => count($fields)])">
                    @include('people._person-fields')
                </x-form.fold>
                @else
                    @include('people._person-fields')
                @endif
            @endforeach
        </x-form.section>
        @endforeach
        <x-form.pager/>

        <x-form.bar>
            <x-slot:state><span wire:loading wire:target="save">{{ __('people.saving') }}</span></x-slot:state>
            <x-slot:more>
                <a class="hc-btn hc-btn-ghost" href="{{ $personId ? route('people.show', ['locale' => $locale, 'person' => $personId]) : route('people.index', ['locale' => $locale]) }}">{{ __('people.cancel') }}</a>
            </x-slot:more>
            <x-hc.button type="submit" icon="check" wire:loading.attr="disabled">{{ __('people.save') }}</x-hc.button>
        </x-form.bar>
    </form>
    </div>
</div>
