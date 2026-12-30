{{--
    M4.14b one Kobo visit in the look of X17.5: the basics, the parts of the form and the visitors as a list with one open at a time and one
    save bar. Questions, order, conditions and the device draft are unchanged; without the capability every answer is text.
--}}
@php
    $h = $form['header'];
    $manage = $form['canManage'];
    $f = $form['form'];
    $spec = $form['spec'];
    $opening = $f && $f->visit_type === 'opening';
    $submission = $form['submission'];
    $category = fn ($c) => trans()->has('kobo.categories.'.$c) ? __('kobo.categories.'.$c) : $c;
    $blocked = $form['blocked'];
    $stageNote = $f && ! $opening && ($f->visit_type === 'final' || $f->fixed_stage !== null || in_array($f->visit_category, ['agriculture', 'livestock'], true));
    $visitorName = fn ($id) => (string) (collect($form['visitorOptions'])->first(fn ($o) => (string) $o->id === (string) $id)?->name ?? '—');
    $editing = $f && $spec && ! $blocked;

    // The parts of the form, in its own order; a part whose questions are all hidden by the answers is left out.
    $parts = [];
    $steps = [];
    if ($editing) {
        $runs = [];
        foreach ($spec['fields'] as $field) {
            if (in_array($field['role'], \App\Services\Kobo\KoboAutofill::ROLES, true)) {
                continue;
            }
            if ($runs === [] || $runs[array_key_last($runs)]['section'] !== $field['section']) {
                $runs[] = ['section' => $field['section'], 'fields' => []];
            }
            $runs[array_key_last($runs)]['fields'][] = $field;
        }
        $step = fn (string $key, string $title, int $filled, array $missing, int $bad) => ['key' => $key, 'anchor' => $key, 'title' => $title, 'filled' => $filled, 'total' => 0, 'missing' => $manage ? $missing : [], 'errors' => $bad];
        $has = fn ($value) => is_array($value) ? $value !== [] : trim((string) $value) !== '';
        $count = fn (array $keys) => collect($errors->keys())->filter(fn ($e) => in_array($e, $keys, true))->count();
        $prefix = 'k'.substr(md5((string) $spec['uid']), 0, 6).'-';
        $steps[] = $step($prefix.'basics', __('kobo.visit.basics'), (int) ($date !== '') + (int) ($person !== ''), $date === '' ? [__('visits.fields.date')] : [], $count(['date', 'person']));
        $shown = [];
        foreach ($runs as $number => $run) {
            $items = [];
            $filled = 0;
            $missing = [];
            $keys = [];
            $check = function (array $field, mixed $value, string $key) use (&$filled, &$missing, &$keys, $spec, $has) {
                $keys[] = $key;
                if ($has($value)) {
                    $filled++;
                } elseif ((\App\Services\Kobo\KoboRules::for($spec['uid'], $field['path'])['required'] ?? false) && $field['kind'] !== 'geopoint') {
                    $missing[] = $field['label'];
                }
            };
            foreach ($run['fields'] as $field) {
                if ($field['group'] !== null) {
                    if (isset($shown[$field['group']]) || isset($hidden['groups'][$spec['groups'][$field['group']]])) {
                        continue;
                    }
                    $shown[$field['group']] = true;
                    $g = $spec['groups'][$field['group']];
                    $groupFields = array_values(array_filter($spec['fields'], fn ($x) => $x['group'] === $field['group']));
                    foreach (($r[$g] ?? []) as $row => $values) {
                        foreach ($groupFields as $gf) {
                            isset($hidden['rows'][$g][$row][$gf['index']]) || $check($gf, $values[$gf['index']] ?? '', 'r.'.$g.'.'.$row.'.'.$gf['index']);
                        }
                    }
                    $items[] = ['field' => $field, 'group' => $g, 'fields' => $groupFields];
                } elseif (! isset($hidden['flat'][$field['index']])) {
                    $fixed = ($form['auto'][$field['index']]['locked'] ?? false);
                    $check($field, $fixed ? '1' : ($a[$field['index']] ?? ''), 'a.'.$field['index']);
                    $items[] = ['field' => $field, 'group' => null];
                }
            }
            if ($items !== []) {
                $key = $prefix.$number;
                $title = $run['section'] ?: __('kobo.visit.other_section');
                $parts[$key] = ['title' => $title, 'items' => $items];
                $steps[] = $step($key, $title, $filled, $missing, $count($keys));
            }
        }
        $steps[] = $step($prefix.'visitors', __('visits.fields.visitors'), count(array_filter($visitors)), $visitors[0] === '' ? [__('visits.fields.visitor', ['n' => 1])] : [], collect($errors->keys())->filter(fn ($e) => str_starts_with($e, 'visitors'))->count());
    }
@endphp
<div x-data="formPage()" class="fm-form">
    <div id="kobo-draft" wire:ignore hidden class="hc-alert hc-alert-info" role="status" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;justify-content:space-between">
        <span data-draft-text></span>
        <span class="fm-after"><button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" data-draft-act="primary"></button><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" data-draft-act="offline" hidden>{{ __('offline.page.continue_offline') }}</button><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" data-draft-act="discard">{{ __('kobo.draft.discard') }}</button></span>
    </div>
    @foreach(['version', 'visit', 'form', 'person', 'visitors', 'date', 'r'] as $key)
        @error($key)<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @endforeach
    @error('a')<x-hc.alert type="danger">{{ $message }}</x-hc.alert>@enderror
    @if($form['locked'])<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('kobo.visit.synced_locked') }}</p>
    @elseif(! $manage && $f)<p class="fm-note"><x-hc.icon name="eye" :size="17"/> {{ __('visits.read_only') }}</p>@endif
    @if($submission)<p class="hc-hint">{{ __('kobo.submitted', ['by' => $submission->submitted_by ?: '—', 'at' => substr((string) $submission->submitted_at, 0, 16)]) }} @if($form['synced'])· {{ __('kobo.visit.from_kobo') }}@else · {{ __('kobo.visit.from_web') }}@endif</p>@endif

    @if($blocked)
        <x-hc.alert type="danger"><strong>{{ __('kobo.visit.blocked_title') }}</strong> {{ __('kobo.errors.'.$blocked) }}</x-hc.alert>
    @elseif(! $submission)
        <section class="hc-card fm-section" aria-labelledby="kv-choose">
            <h2 id="kv-choose">{{ __('kobo.visit.choose_form') }}</h2>
            @if($form['forms'] === [])
                <x-hc.empty :title="__('kobo.visit.no_forms')">{{ __('kobo.visit.no_forms_hint') }}</x-hc.empty>
            @else
                {{-- Choosing a form saves nothing by itself. --}}
                <x-hc.field :label="__('kobo.form')" for="kv-form" data-form-skip>
                    <select class="hc-select" id="kv-form" wire:model.live="formUid">
                        <option value="">—</option>
                        @foreach($form['forms'] as $option)
                            <option value="{{ $option->uid }}" @disabled($option->taken)>{{ $option->name }} · {{ __('kobo.types.'.$option->type) }} · {{ $category($option->category) }}@if($option->taken) — {{ __('kobo.visit.opening_taken') }}@elseif($option->suggested) ★@endif</option>
                        @endforeach
                    </select>
                </x-hc.field>
                <p class="hc-hint">{{ __('kobo.visit.choose_hint') }}</p>
            @endif
        </section>
    @else
        <p><strong>{{ $submission->form_name ?: $f?->form_name }}</strong>
            @if($f)<span class="muted"> · {{ __('kobo.types.'.$f->visit_type) }} · {{ $category($f->visit_category) }}</span>@endif</p>
    @endif

    @if($editing)
    @if($warning)<x-hc.alert type="danger">{{ $warning }}</x-hc.alert>@endif
    <div class="fm-body">
    <x-form.steps :steps="$steps" :label="__('forms.page.sections')"/>
    <form wire:submit="save" class="fm-main">
        @if($errors->any())<x-form.errors :count="count($errors->all())"/>@endif

        <x-form.section :id="$prefix.'basics'" :title="__('kobo.visit.basics')" first wire:key="{{ $prefix }}basics">
            <div class="fm-grid">
                <x-form.field :label="__('visits.fields.date')" for="kv-date" size="s" :error="$errors->first('date')" required :read="! $manage" :value="$date">
                    <input class="hc-input num ltr" type="date" id="kv-date" @if($submission || $opening) wire:model="date" @else wire:model.live="date" @endif @if($h['loan_date']) min="{{ $h['loan_date'] }}" @endif max="{{ now()->toDateString() }}">
                </x-form.field>
                @if(! $opening)
                    <x-form.field :label="__('kobo.visit.person')" for="kv-person" size="m" :error="$errors->first('person')" :required="! $submission" :read="$submission || ! $manage" :value="$form['people']->firstWhere('id', (int) $person)->name ?? ''">
                        <select class="hc-select" id="kv-person" wire:model.live="person">
                            @foreach($form['people'] as $p)<option value="{{ $p->id }}">{{ $p->name }}@if(! $p->beneficiary) · {{ $p->role ?: __('visits.me.partner') }}@endif</option>@endforeach
                        </select>
                    </x-form.field>
                @endif
            </div>
            @if($stageNote)<p class="hc-hint">{{ in_array($f->visit_category, ['agriculture', 'livestock'], true) && $f->visit_type !== 'final' ? __('kobo.visit.stage_production') : __('kobo.visit.stage_fixed') }}</p>@endif
        </x-form.section>

        @foreach($parts as $key => $part)
            <x-form.section :id="$key" :title="$part['title']" wire:key="{{ $key }}">
                <div class="fm-grid">
                @foreach($part['items'] as $item)
                    @php($field = $item['field'])
                    @if($item['group'] === null)
                        @include('livewire.partials.kobo-field', ['field' => $field, 'model' => 'a.'.$field['index'], 'manage' => $manage, 'uid' => $spec['uid'], 'auto' => $form['auto'][$field['index']] ?? null])
                    @else
                        @php($g = $item['group'])
                        <div class="fm-w fm-repeat" wire:key="group-{{ $g }}">
                            @foreach(($r[$g] ?? []) as $row => $values)
                                <div class="fm-repeat-row" wire:key="group-{{ $g }}-{{ $row }}">
                                    <div class="fm-grid">
                                        @foreach($item['fields'] as $gf)
                                            @continue(isset($hidden['rows'][$g][$row][$gf['index']]))
                                            @include('livewire.partials.kobo-field', ['field' => $gf, 'model' => 'r.'.$g.'.'.$row.'.'.$gf['index'], 'manage' => $manage, 'uid' => $spec['uid'], 'auto' => null])
                                        @endforeach
                                    </div>
                                    @if($manage && count($r[$g]) > 1)<x-hc.button variant="ghost" size="sm" icon="x" type="button" data-changes wire:click="removeRow({{ $g }}, {{ $row }})" wire:confirm="{{ __('people.confirm_delete_row') }}">{{ __('kobo.visit.remove_row') }}</x-hc.button>@endif
                                </div>
                            @endforeach
                            @if($manage)<div><x-hc.button variant="secondary" size="sm" icon="plus" type="button" data-changes wire:click="addRow({{ $g }})">{{ __('kobo.visit.add_row') }}</x-hc.button></div>@endif
                        </div>
                    @endif
                @endforeach
                </div>
            </x-form.section>
        @endforeach

        <x-form.section :id="$prefix.'visitors'" :title="__('visits.fields.visitors')" wire:key="{{ $prefix }}visitors">
            <div class="fm-grid">
                @foreach(range(0, \App\Services\Kobo\KoboVisitService::MAX_VISITORS - 1) as $i)
                    <x-form.field :label="__('visits.fields.visitor', ['n' => $i + 1])" :for="'kv-visitor-'.$i" size="m" :required="$i === 0" :read="! $manage" :value="$visitors[$i] === '' ? '' : $visitorName($visitors[$i])">
                        <select class="hc-select" id="kv-visitor-{{ $i }}" wire:model="visitors.{{ $i }}">
                            <option value="">—</option>
                            @foreach($form['visitorOptions'] as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach
                        </select>
                    </x-form.field>
                @endforeach
            </div>
        </x-form.section>
        <x-form.pager/>

        @if($manage)
            @if($form['canDelete'])<p class="hc-hint">{{ __('visits.delete_hint') }}</p>@endif
            <x-form.bar>
                <x-slot:state>@if($notice !== '')<x-hc.icon name="check" :size="16"/>{{ $notice }}@elseif($submission){{ __('forms.page.saved') }}@endif</x-slot:state>
                @if($form['canDelete'])
                    <x-slot:more>
                        <x-hc.button variant="ghost" class="fm-danger" type="button" wire:click="delete" wire:confirm="{{ __('kobo.visit.delete_confirm') }}" wire:loading.attr="disabled" wire:target="delete">{{ __('visits.delete') }}</x-hc.button>
                    </x-slot:more>
                @endif
                <x-hc.button type="submit" wire:loading.attr="disabled" wire:target="save" :disabled="(bool) $warning">{{ __('visits.save') }}</x-hc.button>
            </x-form.bar>
        @endif
    </form>
    </div>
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
        // A restored draft is typed and not saved (forms.js).
        primary.toggleAttribute('data-changes', kind === 'found');
        banner.hidden = false;
    };
    const offlineBtn = banner.querySelector('[data-draft-act=offline]');
    const hide = () => { banner.hidden = true; mode = null; offlineBtn.hidden = true; };
    // "Continue offline": a new visit only, when the downloaded pack of this account holds this project and the chosen form.
    offlineBtn.onclick = async () => {
        offlineBtn.disabled = true;
        const snap = snapshot();
        const row = window.mpOffline ? await window.mpOffline.continueOffline(account, projectId, snap) : null;
        if (row) { store.clear(); window.dispatchEvent(new Event('form-saved')); window.location.assign(offlineUrl); } else { offlineBtn.hidden = true; offlineBtn.disabled = false; }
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
