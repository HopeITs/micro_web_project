@php
    $en = app()->getLocale() === 'en';
    $h = $form['header'];
    $manage = $form['canManage'];
    $f = $form['form'];
    $spec = $form['spec'];
    $opening = $f && $f->visit_type === 'opening';
    $submission = $form['submission'];
    $category = fn ($c) => trans()->has('kobo.categories.'.$c) ? __('kobo.categories.'.$c) : $c;
    $blocked = $form['blocked'];
    $stageNote = $f && ! $opening && ($f->visit_type === 'final' || $f->fixed_stage !== null || in_array($f->visit_category, ['agriculture', 'livestock'], true));
@endphp
<div class="hc-grid">
    <div id="kobo-draft" wire:ignore hidden class="hc-alert hc-alert-info" role="status" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;justify-content:space-between">
        <span data-draft-text></span>
        <span style="display:flex;gap:8px"><button type="button" class="hc-btn hc-btn-primary hc-btn-sm" data-draft-act="primary"></button><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" data-draft-act="offline" hidden>{{ __('offline.page.continue_offline') }}</button><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" data-draft-act="discard">{{ __('kobo.draft.discard') }}</button></span>
    </div>
    @if($notice !== '')<x-hc.alert type="success">{{ $notice }}</x-hc.alert>@endif
    @foreach(['version', 'visit', 'form', 'person', 'visitors', 'date', 'r'] as $key)
        @error($key)<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @endforeach
    @error('a')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if($form['locked'])<x-hc.alert type="info">{{ __('kobo.visit.synced_locked') }}</x-hc.alert>
    @elseif(! $manage && $f)<x-hc.alert type="info">{{ __('visits.read_only') }}</x-hc.alert>@endif

    <x-hc.card>
        <dl class="hc-dl">
            <div><dt>{{ __('visits.header.number') }}</dt><dd class="ltr num">{{ $h['number'] }}</dd></div>
            <div><dt>{{ __('visits.header.beneficiary') }}</dt><dd>{{ $h['beneficiary'] ?: '—' }}</dd></div>
            <div><dt>{{ __('visits.header.project') }}</dt><dd>{{ $h['name'] ?: '—' }}</dd></div>
            <div><dt>{{ __('visits.header.phone') }}</dt><dd class="ltr">{{ $h['phone'] ?: '—' }}</dd></div>
            <div><dt>{{ __('visits.header.amount') }}</dt><dd class="num">{{ $h['amount'] ?? __('visits.header.no_loan') }}</dd></div>
            <div><dt>{{ __('visits.header.loan_date') }}</dt><dd class="num">{{ $h['loan_date'] ?: '—' }}</dd></div>
        </dl>
        @if($submission)<p class="hc-hint" style="margin:12px 0 0">{{ __('kobo.submitted', ['by' => $submission->submitted_by ?: '—', 'at' => substr((string) $submission->submitted_at, 0, 16)]) }} @if($form['synced'])· {{ __('kobo.visit.from_kobo') }}@else · {{ __('kobo.visit.from_web') }}@endif</p>@endif
    </x-hc.card>

    @if($blocked)
        <x-hc.alert type="danger"><strong>{{ __('kobo.visit.blocked_title') }}</strong> {{ __('kobo.errors.'.$blocked) }}</x-hc.alert>
    @elseif(! $submission)
        <x-hc.card :title="__('kobo.visit.choose_form')">
            @if($form['forms'] === [])
                <x-hc.empty :title="__('kobo.visit.no_forms')">{{ __('kobo.visit.no_forms_hint') }}</x-hc.empty>
            @else
                <x-hc.field :label="__('kobo.form')" for="kv-form">
                    <select class="hc-select" id="kv-form" wire:model.live="formUid">
                        <option value="">—</option>
                        @foreach($form['forms'] as $option)
                            <option value="{{ $option->uid }}" @disabled($option->taken)>{{ $option->name }} · {{ __('kobo.types.'.$option->type) }} · {{ $category($option->category) }}@if($option->taken) — {{ __('kobo.visit.opening_taken') }}@elseif($option->suggested) ★@endif</option>
                        @endforeach
                    </select>
                </x-hc.field>
                <p class="hc-hint" style="margin:8px 0 0">{{ __('kobo.visit.choose_hint') }}</p>
            @endif
        </x-hc.card>
    @else
        <x-hc.card>
            <p style="margin:0"><strong>{{ $submission->form_name ?: $f?->form_name }}</strong>
                @if($f)<span class="muted"> · {{ __('kobo.types.'.$f->visit_type) }} · {{ $category($f->visit_category) }}</span>@endif</p>
        </x-hc.card>
    @endif

    @if($f && $spec && ! $blocked)
    @if($warning)<x-hc.alert type="danger">{{ $warning }}</x-hc.alert>@endif
    <form wire:submit="save" class="hc-grid">
        <x-hc.card :title="__('kobo.visit.basics')">
            <div class="hc-form-grid">
                <x-hc.field :label="__('visits.fields.date')" for="kv-date" :error="$errors->first('date')" required>
                    <input class="hc-input num ltr" type="date" id="kv-date" @if($submission || $opening) wire:model="date" @else wire:model.live="date" @endif @if($h['loan_date']) min="{{ $h['loan_date'] }}" @endif max="{{ now()->toDateString() }}" @disabled(! $manage)>
                </x-hc.field>
                @if(! $opening)
                    @if($submission)
                        <div class="hc-field"><span class="hc-label">{{ __('kobo.visit.person') }}</span><p style="margin:0">{{ $form['people']->firstWhere('id', (int) $person)->name ?? '—' }}</p></div>
                    @else
                        <x-hc.field :label="__('kobo.visit.person')" for="kv-person" :error="$errors->first('person')" required>
                            <select class="hc-select" id="kv-person" wire:model.live="person">
                                @foreach($form['people'] as $p)<option value="{{ $p->id }}">{{ $p->name }}@if(! $p->beneficiary) · {{ $p->role ?: __('visits.me.partner') }}@endif</option>@endforeach
                            </select>
                        </x-hc.field>
                    @endif
                @endif
            </div>
            @if($stageNote)<p class="hc-hint" style="margin:8px 0 0">{{ in_array($f->visit_category, ['agriculture', 'livestock'], true) && $f->visit_type !== 'final' ? __('kobo.visit.stage_production') : __('kobo.visit.stage_fixed') }}</p>@endif
        </x-hc.card>

        @php $section = null; $shown = []; @endphp
        @foreach($spec['fields'] as $field)
            @continue(in_array($field['role'], \App\Services\Kobo\KoboAutofill::ROLES, true) || ($field['group'] !== null && (isset($shown[$field['group']]) || isset($hidden['groups'][$spec['groups'][$field['group']]]))) || ($field['group'] === null && isset($hidden['flat'][$field['index']])))
            @if($field['section'] !== $section)
                @if($section !== null)</div></div></section>@endif
                @php $section = $field['section']; @endphp
                <section class="hc-card"><header class="hc-card-head"><div><h2>{{ $section ?: __('kobo.visit.other_section') }}</h2></div></header><div class="hc-card-body"><div class="hc-form-grid">
            @endif
            @if($field['group'] === null)
                @include('livewire.partials.kobo-field', ['field' => $field, 'model' => 'a.'.$field['index'], 'manage' => $manage, 'uid' => $spec['uid'], 'auto' => $form['auto'][$field['index']] ?? null])
            @else
                @php $g = $spec['groups'][$field['group']]; $shown[$field['group']] = true; $groupFields = array_values(array_filter($spec['fields'], fn ($x) => $x['group'] === $field['group'])); @endphp
                <div style="grid-column:1/-1" class="hc-grid" wire:key="group-{{ $g }}">
                    @foreach(($r[$g] ?? []) as $row => $values)
                        <div class="hc-card" style="padding:12px" wire:key="group-{{ $g }}-{{ $row }}">
                            <div class="hc-form-grid">
                                @foreach($groupFields as $gf)
                                    @continue(isset($hidden['rows'][$g][$row][$gf['index']]))
                                    @include('livewire.partials.kobo-field', ['field' => $gf, 'model' => 'r.'.$g.'.'.$row.'.'.$gf['index'], 'manage' => $manage, 'uid' => $spec['uid'], 'auto' => null])
                                @endforeach
                            </div>
                            @if($manage && count($r[$g]) > 1)<x-hc.button variant="ghost" size="sm" icon="x" type="button" wire:click="removeRow({{ $g }}, {{ $row }})" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('kobo.visit.remove_row') }}</x-hc.button>@endif
                        </div>
                    @endforeach
                    @if($manage)<div><x-hc.button variant="ghost" size="sm" icon="plus" type="button" wire:click="addRow({{ $g }})">{{ __('kobo.visit.add_row') }}</x-hc.button></div>@endif
                </div>
            @endif
        @endforeach
        @if($section !== null)</div></div></section>@endif

        <x-hc.card :title="__('visits.fields.visitors')">
            <div class="hc-form-grid">
                @foreach(range(0, \App\Services\Kobo\KoboVisitService::MAX_VISITORS - 1) as $i)
                    <x-hc.field :label="__('visits.fields.visitor', ['n' => $i + 1])" :for="'kv-visitor-'.$i" :required="$i === 0">
                        <select class="hc-select" id="kv-visitor-{{ $i }}" wire:model="visitors.{{ $i }}" @disabled(! $manage)>
                            <option value="">—</option>
                            @foreach($form['visitorOptions'] as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach
                        </select>
                    </x-hc.field>
                @endforeach
            </div>
        </x-hc.card>

        @if($manage)
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <x-hc.button type="submit" icon="check" wire:loading.attr="disabled" wire:target="save" :disabled="(bool) $warning">{{ __('visits.save') }}</x-hc.button>
                @if($form['canDelete'])
                    <x-hc.button variant="ghost" icon="x" type="button" wire:click="delete" wire:confirm="{{ __('kobo.visit.delete_confirm') }}" wire:loading.attr="disabled" wire:target="delete">{{ __('visits.delete') }}</x-hc.button>
                @endif
            </div>
            @if($form['canDelete'])<p class="hc-hint" style="margin:0">{{ __('visits.delete_hint') }}</p>@endif
        @endif
    </form>
    @endif
</div>

@script
<script>
    // M4.14b device draft: the answers are kept on this device while the form is edited and after a lost connection, and sent only after a click.
    // X10 T8: the key carries the account, so a draft is never offered to (or wiped for) another account on a shared device.
    const account = @js((int) auth()->id());
    const projectId = @js((int) $projectId);
    const isNew = @js($submissionId === null);
    const key = @js('kobo-draft:'.(int) auth()->id().':'.$projectId.':'.($submissionId ?? 'new'));
    // The old-format key (before X10) moves to the account-qualified key when that one is empty; then it is removed.
    try {
        const oldKey = @js('kobo-draft:'.$projectId.':'.($submissionId ?? 'new'));
        const oldValue = localStorage.getItem(oldKey);
        if (oldValue !== null) {
            if (localStorage.getItem(key) === null) { localStorage.setItem(key, oldValue); }
            localStorage.removeItem(oldKey);
        }
    } catch (e) {}
    const offlineUrl = @js(route('offline.visits', ['locale' => app()->getLocale()]));
    const text = @js(['found' => __('kobo.draft.found'), 'lost' => __('kobo.draft.lost'), 'restore' => __('kobo.draft.restore'), 'send' => __('kobo.draft.send')]);
    const props = ['formUid', 'person', 'date', 'a', 'r', 'visitors'];
    const banner = document.getElementById('kobo-draft');
    const store = {
        get() { try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { return null; } },
        set(v) { try { localStorage.setItem(key, JSON.stringify(v)); } catch (e) {} },
        clear() { try { localStorage.removeItem(key); } catch (e) {} },
    };
    const snapshot = () => Object.fromEntries(props.map(p => [p, JSON.parse(JSON.stringify($wire[p] ?? null))]));
    let baseline = JSON.stringify(snapshot());
    let timer = null;
    let mode = null;
    const show = (kind, message, label, act) => {
        mode = kind;
        banner.querySelector('[data-draft-text]').textContent = message;
        const primary = banner.querySelector('[data-draft-act=primary]');
        primary.textContent = label;
        primary.onclick = act;
        banner.hidden = false;
    };
    const offlineBtn = banner.querySelector('[data-draft-act=offline]');
    const hide = () => { banner.hidden = true; mode = null; offlineBtn.hidden = true; };
    // "Continue offline": a new visit only, when the downloaded pack of this account holds this project and the chosen form.
    offlineBtn.onclick = async () => {
        offlineBtn.disabled = true;
        const snap = snapshot();
        const row = window.mpOffline ? await window.mpOffline.continueOffline(account, projectId, snap) : null;
        if (row) { store.clear(); window.location.assign(offlineUrl); } else { offlineBtn.hidden = true; offlineBtn.disabled = false; }
    };
    const offerOffline = async () => {
        if (!isNew || !window.mpOffline) { return; }
        const snap = snapshot();
        if (await window.mpOffline.canContinue(account, projectId, snap.formUid) && mode === 'lost') { offlineBtn.hidden = false; }
    };
    banner.querySelector('[data-draft-act=discard]').onclick = () => { store.clear(); baseline = JSON.stringify(snapshot()); hide(); };
    const keep = () => {
        const now = JSON.stringify(snapshot());
        if (now !== baseline) { store.set({ at: Date.now(), state: JSON.parse(now) }); }
    };
    props.forEach(p => $wire.$watch(p, () => { clearTimeout(timer); timer = setTimeout(keep, 800); }));
    const saved = store.get();
    if (saved && saved.state && Date.now() - saved.at < 14 * 86400000 && JSON.stringify(saved.state) !== baseline) {
        show('found', text.found.replace(':at', new Date(saved.at).toLocaleString()), text.restore, async () => {
            if (saved.state.formUid && $wire.formUid !== saved.state.formUid) { $wire.formUid = saved.state.formUid; await $wire.$refresh(); }
            props.forEach(p => { if (saved.state[p] !== undefined && p !== 'formUid') { $wire[p] = saved.state[p]; } });
            hide();
            await $wire.$refresh();
        });
    } else if (saved) { store.clear(); }
    const lost = () => { keep(); if (store.get()) { show('lost', text.lost, text.send, () => { hide(); $wire.save(); }); offerOffline(); } };
    window.addEventListener('offline', lost);
    window.addEventListener('online', () => { if (mode === 'lost') { banner.hidden = false; } });
    if (!window.__koboDraftHook) {
        window.__koboDraftHook = true;
        Livewire.interceptRequest(({ onFailure }) => { onFailure(() => window.dispatchEvent(new Event('kobo-draft-lost'))); });
    }
    window.addEventListener('kobo-draft-lost', lost);
    // Number questions take digits only, as in Kobo. Capture phase: the box is cleaned before Livewire reads it.
    $wire.$el.addEventListener('input', (event) => {
        const input = event.target;
        const kind = input.dataset ? input.dataset.numeric : undefined;
        if (!kind) { return; }
        const refused = kind === 'integer' ? /[^0-9٠-٩-]/g : /[^0-9٠-٩.٫-]/g;
        const cleaned = input.value.replace(refused, '');
        const hint = input.parentElement.querySelector('[data-numeric-hint]');
        if (hint) { hint.hidden = cleaned === input.value; }
        if (cleaned !== input.value) { input.value = cleaned; }
    }, true);
    $wire.on('kobo-saved', () => { store.clear(); baseline = JSON.stringify(snapshot()); hide(); });
</script>
@endscript
