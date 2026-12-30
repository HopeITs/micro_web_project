{{--
    The agriculture or rehabilitation annex (M4.6) in the look of X17.5. Agriculture is one card of questions; rehabilitation has its header
    and its groups of items as sections with one open at a time. One save bar. Who may not write the annex reads it as text.
--}}
<div x-data="formPage()" class="fm-form">
    @php
        $rehab = $kind === 'rehabilitation';
        $chosen = fn (object $q, mixed $value) => $q->answers->whereIn('id', array_map('intval', array_filter((array) $value, fn ($v) => $v !== '')))->pluck('label')->implode('، ');
        $headerFields = ['property_ownership', 'property_area', 'street_id', 'address_after_fund'];
        $steps = [];
        if ($rehab) {
            $filled = count(array_filter($headerFields, fn ($f) => trim((string) ($header[$f] ?? '')) !== ''));
            $steps[] = ['key' => 'header', 'anchor' => 'step-header', 'title' => __('annexes.rehab_header'), 'filled' => $filled, 'total' => count($headerFields), 'missing' => [],
                'errors' => count(array_filter($errors->keys(), fn ($e) => str_starts_with($e, 'header.'))), 'read' => ! $editable];
            foreach ($groups as $group => $list) {
                $open = $list->filter(fn ($q) => array_filter((array) ($items[$q->id]['answers'] ?? ''), fn ($v) => $v !== '') === []);
                $keys = $list->map(fn ($q) => 'items.'.$q->id.'.')->all();
                $steps[] = ['key' => $group, 'anchor' => 'step-'.$group, 'title' => __('annexes.groups.'.$group), 'filled' => $list->count() - $open->count(), 'total' => $list->count(),
                    'missing' => $editable ? $open->pluck('label')->all() : [], 'errors' => count(array_filter($errors->keys(), fn ($e) => \Illuminate\Support\Str::startsWith($e, $keys))), 'read' => ! $editable];
            }
        }
    @endphp
    @if($message !== '')<x-hc.alert type="success">{{ $message }}</x-hc.alert>@endif
    @unless($editable)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('annexes.read_only') }}</p>@endunless
    {{-- The rule of this annex. --}}
    @if($editable)<p class="fm-note">{{ __('annexes.'.$kind.'_intro') }}</p>@endif

    <div @class(['fm-body' => $rehab])>
    @if($rehab)<x-form.steps :steps="$steps" :label="__('forms.page.sections')"/>@endif
    <form wire:submit="save" class="fm-main">
        @if($errors->any())<x-form.errors :count="count($errors->all())"/>@endif

        @if(! $rehab)
        <section class="hc-card fm-section" aria-labelledby="an-title">
            <h2 id="an-title">{{ __('annexes.agriculture_questions', ['count' => $questions->count()]) }}</h2>
            <ol class="an-list">
            @foreach($questions as $q)
                @php($value = $answers[$q->id] ?? '')
                @php($asList = is_array($value))
                <li class="an-item" wire:key="ag-{{ $q->id }}">
                    <h3><span class="num">{{ $loop->iteration }}.</span> {{ $q->label }} @if($q->multiple && $editable)<span class="muted">({{ __('annexes.several') }})</span>@endif</h3>
                    @if(! $editable)
                        <p class="fm-value" dir="auto">{{ $chosen($q, $value) ?: '—' }}</p>
                    @else
                    <div class="hc-field">
                        <div class="hc-choice" role="{{ $asList ? 'group' : 'radiogroup' }}" aria-label="{{ $q->label }}">
                            @foreach($q->answers as $a)
                                <label><input type="{{ $asList ? 'checkbox' : 'radio' }}" value="{{ $a->id }}" wire:model="answers.{{ $q->id }}" @if(! $asList) name="ag-{{ $q->id }}" @endif>{{ $a->label }}</label>
                            @endforeach
                        </div>
                        @if($asList && ! $q->multiple)<p class="hc-hint">{{ __('annexes.old_several') }}</p>@endif
                        @error('answers.'.$q->id)<p class="hc-error">{{ $message }}</p>@enderror
                    </div>
                    @endif
                </li>
            @endforeach
            </ol>
        </section>
        @else
        <x-form.section id="step-header" wire:key="step-header" :title="__('annexes.rehab_header')" :first="true">
            <div class="fm-grid">
            @foreach($headerFields as $field)
                @if(! $editable)
                    <x-form.field :label="__('annexes.fields.'.$field)" size="l" read :value="$field === 'street_id' ? (string) ($streets->firstWhere('id', (int) ($header[$field] ?? 0))?->label ?? '') : ($header[$field] ?? '')"/>
                @else
                    <x-form.field :label="__('annexes.fields.'.$field)" :for="'rh-'.$field" size="l" :error="$errors->first('header.'.$field)">
                        @if($field === 'street_id')
                            @include('people._input', ['model' => 'header.street_id', 'id' => 'rh-street_id', 'field' => 'street_id', 'spec' => ['kind' => 'lookup'], 'options' => $streets])
                        @else
                            <input class="hc-input" id="rh-{{ $field }}" wire:model="header.{{ $field }}" maxlength="{{ $field === 'address_after_fund' ? 255 : 100 }}">
                        @endif
                    </x-form.field>
                @endif
            @endforeach
            </div>
        </x-form.section>

        @foreach($groups as $group => $list)
        <x-form.section :id="'step-'.$group" wire:key="step-{{ $group }}" :title="__('annexes.groups.'.$group)">
            <div>
            @foreach($list as $q)
                @php($value = $items[$q->id]['answers'] ?? '')
                @php($asList = is_array($value))
                <div class="an-item" wire:key="rh-{{ $q->id }}">
                    <h3>{{ $q->label }}</h3>
                    @if(! $editable)
                        <div class="an-nums">
                            <x-form.field :label="__('annexes.kind')" read :value="$chosen($q, $value)"/>
                            @foreach(['note', 'quantity', 'price', 'result'] as $field)
                                <x-form.field :label="__('annexes.fields.'.$field)" read :value="(string) ($items[$q->id][$field] ?? '')"/>
                            @endforeach
                        </div>
                    @else
                    <div class="hc-field">
                        <div class="hc-choice" role="{{ $asList ? 'group' : 'radiogroup' }}" aria-label="{{ __('annexes.kind') }}: {{ $q->label }}">
                            @foreach($q->answers as $a)
                                <label><input type="{{ $asList ? 'checkbox' : 'radio' }}" value="{{ $a->id }}" wire:model="items.{{ $q->id }}.answers" @if(! $asList) name="rh-{{ $q->id }}" @endif>{{ $a->label }}</label>
                            @endforeach
                        </div>
                        @if($asList && ! $q->multiple)<p class="hc-hint">{{ __('annexes.old_several') }}</p>@endif
                        @error('items.'.$q->id.'.answers')<p class="hc-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="an-nums">
                        @foreach(['note' => null, 'quantity' => 'numeric', 'price' => 'decimal', 'result' => null] as $field => $mode)
                        <div class="hc-field">
                            <label class="hc-label" for="rh-{{ $q->id }}-{{ $field }}">{{ __('annexes.fields.'.$field) }}</label>
                            <input class="hc-input @if($mode) ltr @endif" id="rh-{{ $q->id }}-{{ $field }}" @if($mode) inputmode="{{ $mode }}" wire:model.blur="items.{{ $q->id }}.{{ $field }}" @else wire:model="items.{{ $q->id }}.{{ $field }}" @endif>
                            @error('items.'.$q->id.'.'.$field)<p class="hc-error">{{ $message }}</p>@enderror
                        </div>
                        @endforeach
                    </div>
                    @endif
                </div>
            @endforeach
            </div>
        </x-form.section>
        @endforeach
        <x-form.pager/>
        @endif

        @if($editable)
        <x-form.bar>
            <x-slot:state><span wire:loading wire:target="save">{{ __('people.saving') }}</span><span wire:loading.remove wire:target="save">{{ $exists ? __('forms.page.saved') : '' }}</span></x-slot:state>
            @if($rehab)<x-slot:lead><span>{{ __('annexes.total') }}: <strong class="num">{{ number_format($total) }}</strong></span></x-slot:lead> @endif
            <x-slot:more>
                <a class="hc-btn hc-btn-ghost" href="{{ $backUrl }}">{{ __('hc.back') }}</a>
                @if($exists)<x-hc.button variant="ghost" class="fm-danger" wire:click="remove" wire:confirm="{{ __('annexes.confirm_delete') }}">{{ __('annexes.delete') }}</x-hc.button>@endif
            </x-slot:more>
            <x-hc.button type="submit" icon="check" wire:loading.attr="disabled">{{ __('annexes.save') }}</x-hc.button>
        </x-form.bar>
        @else
        <div class="fm-inline">
            @if($rehab)<span>{{ __('annexes.total') }}: <strong class="num">{{ number_format($total) }}</strong></span>@endif
            <a class="hc-btn hc-btn-ghost" href="{{ $backUrl }}">{{ __('hc.back') }}</a>
        </div>
        @endif
    </form>
    </div>
</div>
