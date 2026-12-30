@php
    $en = app()->getLocale() === 'en';
    $h = $page['header'];
    $current = $page['current'];
    $manage = $page['canManage'];
@endphp
<div class="sc">
    @error('version')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @error('case')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @unless($manage)<p class="fm-note"><x-hc.icon name="eye" :size="18"/> {{ __('special_cases.read_only') }}</p>@endunless

    {{-- Number, beneficiary, project and state are in the head of the page; here the rest of what the desk asks about on the phone. --}}
    <div class="hc-card fm-section">
        <dl class="fm-facts sc-facts">
            <div><dt>{{ __('visits.header.phone') }}</dt><dd><bdi>{{ $h['phone'] ?: '—' }}</bdi></dd></div>
            <div><dt>{{ __('visits.header.address') }}</dt><dd dir="auto">{{ $h['address'] ?: '—' }}</dd></div>
            <div><dt>{{ __('visits.header.amount') }}</dt><dd class="num">{{ $h['amount'] ?? '—' }}</dd></div>
            <div><dt>{{ __('visits.header.loan_date') }}</dt><dd class="num">{{ $h['loan_date'] ?: '—' }}</dd></div>
        </dl>
        @if($h['amount'] === null)<p class="fm-note"><x-hc.icon name="info" :size="18"/> {{ __('visits.header.no_loan') }}</p>@endif
    </div>

    @if($manage)
    <div class="fm-form" x-data="formPage()">
    <form wire:submit="save" class="fm-with-bar" id="sc-form" x-data x-on:case-saved.window="setTimeout(() => document.getElementById('sc-reason')?.focus(), 150)" @if($focusNew) x-init="$nextTick(() => { $el.scrollIntoView({ block: 'start' }); document.getElementById('sc-reason')?.focus() })" @endif>
        <div class="hc-card fm-section">
            <div class="sc-title">
                <h2>{{ $editing ? __('special_cases.edit_title') : __('special_cases.new') }}</h2>
                @if($editing)<x-hc.button type="button" variant="ghost" size="sm" icon="plus" wire:click="startNew">{{ __('special_cases.new') }}</x-hc.button>@endif
            </div>
            @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
            <div class="fm-grid">
                <x-form.field :label="__('special_cases.fields.date')" for="sc-date" size="s" :error="$errors->first('date')" required>
                    <input class="hc-input num ltr" type="date" id="sc-date" wire:model="date" max="{{ now()->toDateString() }}">
                </x-form.field>
                <x-form.field :label="__('special_cases.fields.recorder')" for="sc-recorder" size="m" :error="$errors->first('recorder')" required>
                    <select class="hc-select" id="sc-recorder" wire:model="recorder">
                        <option value="">—</option>
                        @foreach($page['recorders'] as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach
                    </select>
                </x-form.field>
                <x-form.field :label="__('special_cases.fields.type')" for="sc-type" size="m" :error="$errors->first('type')" required>
                    <select class="hc-select" id="sc-type" wire:model="type">
                        <option value="">—</option>
                        @foreach($page['types'] as $t)<option value="{{ $t->id }}">{{ $t->name }}@unless($t->active) ({{ __('special_cases.hidden_type') }})@endunless</option>@endforeach
                    </select>
                </x-form.field>
                <x-form.field :label="__('special_cases.fields.reason')" for="sc-reason" size="w" :error="$errors->first('reason')" required>
                    <input class="hc-input" id="sc-reason" wire:model="reason" maxlength="{{ \App\Services\Field\SpecialCaseService::REASON_MAX }}" autocomplete="off">
                </x-form.field>
                <x-form.field :label="__('special_cases.fields.description')" for="sc-description" size="w" :error="$errors->first('description')">
                    <textarea class="hc-textarea" id="sc-description" wire:model="description" rows="4"></textarea>
                </x-form.field>
                <x-form.field :label="__('special_cases.fields.action')" for="sc-action" size="w" :error="$errors->first('action')">
                    <textarea class="hc-textarea" id="sc-action" wire:model="action" rows="3"></textarea>
                </x-form.field>
            </div>
        </div>
        <x-form.bar>
            @if($editing)<x-hc.button type="button" variant="ghost" icon="x" wire:click="startNew">{{ __('special_cases.cancel') }}</x-hc.button>@endif
            <x-hc.button type="submit" icon="check" wire:loading.attr="disabled" wire:target="save">{{ __('special_cases.save') }}</x-hc.button>
        </x-form.bar>
    </form>
    </div>
    @endif

    <section class="hc-card fm-section">
        {{-- A project may have any number of cases (owner request 22 Nov 2026): add another one at any time. --}}
        <div class="sc-title">
            <h2>{{ __('special_cases.recorded', ['count' => $page['cases']->count()]) }}</h2>
            @if($manage)
                <x-hc.button type="button" variant="secondary" size="sm" icon="plus" wire:click="startNew"
                             x-on:click="$nextTick(() => { document.getElementById('sc-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); setTimeout(() => document.getElementById('sc-reason')?.focus(), 250) })">{{ __('special_cases.add_another') }}</x-hc.button>
            @endif
        </div>
        @forelse($page['cases'] as $case)
            <article wire:key="case-{{ $case->id }}" id="case-{{ $case->id }}" @class(['sc-case', 'is-current' => $editing === $case->id])>
                <div class="sc-line">
                    <p><strong class="num"><bdi>{{ $case->date ?: '—' }}</bdi></strong>
                        @if($case->type !== '')<span>{{ $case->type }}</span>@endif
                        <span class="sc-muted">{{ __('special_cases.fields.recorder') }}: <bdi>{{ $case->recorder ?: '—' }}</bdi></span></p>
                    {{-- One action at the end of the row; the others are behind "More". --}}
                    @if($manage || $page['canDelete'] || $printable)
                    <div class="sc-acts">
                        @if($manage)<x-hc.button size="sm" variant="secondary" icon="settings" wire:click="edit({{ $case->id }})">{{ __('special_cases.edit') }}</x-hc.button>@endif
                        @php($extra = ($printable ? 1 : 0) + ($page['canDelete'] ? 1 : 0))
                        @if($extra > 0)
                        @if($manage || $extra > 1)<details class="fm-menu" wire:key="more-{{ $case->id }}"><summary>{{ __('forms.page.more') }}</summary><div>@endif
                            @if($printable)<x-hc.button size="sm" variant="ghost" icon="file" :href="route('applications.paper', ['locale' => app()->getLocale(), 'project' => $projectId, 'paper' => 'special-case', 'case' => $case->id])" target="_blank" rel="noopener">{{ __('paper_project.print_case') }}</x-hc.button>@endif
                            @if($page['canDelete'])<x-hc.button size="sm" variant="ghost" icon="x" wire:click="delete({{ $case->id }})" wire:confirm="{{ __('special_cases.delete_confirm') }}">{{ __('special_cases.delete') }}</x-hc.button>@endif
                        @if($manage || $extra > 1)</div></details>@endif
                        @endif
                    </div>
                    @endif
                </div>
                <dl>
                    <div><dt>{{ __('special_cases.fields.reason') }}</dt><dd dir="auto">{{ $case->reason ?: '—' }}</dd></div>
                    @if($case->description !== '')<div><dt>{{ __('special_cases.fields.description') }}</dt><dd dir="auto">{{ $case->description }}</dd></div>@endif
                    @if($case->action !== '')<div><dt>{{ __('special_cases.fields.action') }}</dt><dd dir="auto">{{ $case->action }}</dd></div>@endif
                </dl>
            </article>
        @empty
            <x-hc.empty :title="__('special_cases.none')" icon="clipboard">{{ $manage ? __('special_cases.none_hint') : '' }}</x-hc.empty>
        @endforelse
    </section>
</div>
