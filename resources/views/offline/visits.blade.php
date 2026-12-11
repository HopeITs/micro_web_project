{{--
    X10 T6: Kobo visit forms filled without internet (docs/planning/x10-offline-visits/plan.md, "Phone"). Interface strings only: no
    account, project, person or city appears in this markup (the service worker keeps a copy). resources/js/offline/visits.js fills it
    from IndexedDB and the JSON endpoints.
--}}
@php
    $strings = __('offline.page') + [
        'results' => __('offline.results') + ['form_missing' => __('offline.page.form_missing')],
        'types' => __('kobo.types'), 'categories' => __('kobo.categories'), 'opening_taken' => __('kobo.visit.opening_taken'),
        'required' => __('kobo.errors.required'), 'constraint' => __('kobo.errors.constraint'), 'repeat_max' => __('kobo.errors.repeat_max'), 'number_used' => __('kobo.errors.number_used'),
    ];
@endphp
<x-layouts.offline :title="__('offline.page.title')">
<script type="application/json" id="offline-strings">@json($strings)</script>
<div class="hc-grid hc-ov" x-data="offlineVisits">
    <div class="hc-page-head">
        <div>
            <h1>{{ __('offline.page.title') }}</h1>
            <p>{{ __('offline.page.intro') }}</p>
        </div>
    </div>

    {{-- Connection, waiting count and the two actions --}}
    <section class="hc-card"><div class="hc-card-body hc-ov-bar">
        <span class="hc-badge" :class="online ? 'hc-badge-ok' : 'hc-badge-warn'" role="status">
            <span x-show="online">{{ __('offline.page.online') }}</span><span x-show="!online" x-cloak>{{ __('offline.page.offline') }}</span>
        </span>
        <span class="hc-badge hc-badge-info" x-show="waiting > 0" x-cloak x-text="fmt(t.waiting, { count: waiting })"></span>
        <span class="hc-ov-actions">
            <button type="button" class="hc-btn hc-btn-ghost" @click="download()" :disabled="busy !== null || !online"><x-hc.icon name="download" :size="18"/>{{ __('offline.page.download') }}</button>
            <button type="button" class="hc-btn hc-btn-primary" @click="send()" :disabled="busy !== null || account === null || readyCount === 0 || ed !== null"><x-hc.icon name="upload" :size="18"/>{{ __('offline.page.send') }}<span class="num" x-show="readyCount > 0" x-cloak x-text="'(' + readyCount + ')'"></span></button>
        </span>
    </div></section>

    <template x-if="!ed && readyCount === 0 && draftCount > 0">
        <div class="hc-alert hc-alert-warning" role="status"><x-hc.icon name="warning"/><div><p x-text="fmt(t.drafts_hint, { count: draftCount })"></p></div></div>
    </template>
    <template x-if="note">
        <div :class="'hc-alert hc-alert-' + note.type" :role="note.type === 'danger' || note.type === 'warning' ? 'alert' : 'status'">
            <x-hc.icon name="info"/>
            <div><p x-text="note.text"></p>
                <p x-show="signedOut" style="margin-block-start:8px"><a class="hc-btn hc-btn-primary hc-btn-sm" :href="signInUrl()">{{ __('offline.page.sign_in') }}</a></p>
            </div>
        </div>
    </template>
    <template x-if="signedOut && !note">
        <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/>
            <div><p>{{ __('offline.page.sign_in_needed') }}</p><p style="margin-block-start:8px"><a class="hc-btn hc-btn-primary hc-btn-sm" :href="signInUrl()">{{ __('offline.page.sign_in') }}</a></p></div>
        </div>
    </template>

    {{-- iPhone / iPad outside the installed app: how to install, and why --}}
    <template x-if="ios && !installed">
        <section class="hc-card"><div class="hc-card-body">
            <h2 class="hc-ov-h">{{ __('offline.page.install_title') }}</h2>
            <ol class="hc-ov-steps">
                <li>{{ __('hc.pwa_ios_step1') }} <span class="hc-install-share"><x-hc.icon name="share" :size="18"/></span></li>
                <li>{{ __('hc.pwa_ios_step2') }}</li>
                <li>{{ __('hc.pwa_ios_step3') }}</li>
            </ol>
            <p class="hc-error" style="margin:8px 0 0">{{ __('offline.page.install_warning') }}</p>
        </div></section>
    </template>
    <template x-if="!ios && !installed && prompt">
        <div class="hc-alert hc-alert-info" role="status"><x-hc.icon name="install"/>
            <div><p>{{ __('offline.page.install_android') }}</p><p style="margin-block-start:8px"><button type="button" class="hc-btn hc-btn-primary hc-btn-sm" @click="install()">{{ __('offline.page.install') }}</button></p></div>
        </div>
    </template>

    <template x-if="ready && !storage">
        <div class="hc-alert hc-alert-danger" role="alert"><x-hc.icon name="warning"/><div><p>{{ __('offline.page.storage_off') }}</p></div></div>
    </template>
    <template x-if="ready && account === null && online">
        <div class="hc-alert hc-alert-info" role="status"><x-hc.icon name="info"/><div><p>{{ __('offline.page.no_account') }}</p></div></div>
    </template>
    <template x-if="ready && account === null && !online">
        <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/><div><p>{{ __('offline.page.sign_in_first') }}</p></div></div>
    </template>

    {{-- ============================================================ the form --}}
    <template x-if="ed">
        <div class="hc-grid" x-effect="ed.refresh()">
            <section class="hc-card"><div class="hc-card-body">
                <dl class="hc-dl">
                    <div><dt>{{ __('offline.page.number') }}</dt><dd class="ltr num" x-text="ed.project.number"></dd></div>
                    <div><dt>{{ __('offline.page.beneficiary') }}</dt><dd x-text="ed.project.beneficiary || '—'"></dd></div>
                    <div><dt>{{ __('offline.page.project') }}</dt><dd x-text="ed.project.name || '—'"></dd></div>
                    <div><dt>{{ __('kobo.form') }}</dt><dd><strong x-text="ed.def.name"></strong> <span class="muted" x-text="'· ' + (t.types?.[ed.def.type] ?? ed.def.type) + ' · ' + (t.categories?.[ed.def.category] ?? ed.def.category)"></span></dd></div>
                </dl>
            </div></section>

            <template x-if="ed.serverGeneral.length">
                <div class="hc-alert hc-alert-danger" role="alert"><x-hc.icon name="warning"/><div><template x-for="m in ed.serverGeneral"><p x-text="m"></p></template></div></div>
            </template>
            <template x-if="ed.used !== null">
                <div class="hc-alert hc-alert-danger" role="alert"><x-hc.icon name="warning"/><div><p x-text="t.number_used.replace(':number', ed.used)"></p></div></div>
            </template>

            <section class="hc-card">
                <header class="hc-card-head"><div><h2>{{ __('kobo.visit.basics') }}</h2></div></header>
                <div class="hc-card-body"><div class="hc-form-grid">
                    <div class="hc-field">
                        <label class="hc-label" for="ov-date">{{ __('offline.page.date') }}<span class="req" aria-hidden="true">*</span></label>
                        <input class="hc-input num ltr" type="date" id="ov-date" x-model="ed.date" :max="ed.today" :min="ed.project.loan_date || null">
                    </div>
                    <template x-if="!ed.opening">
                        <div class="hc-field">
                            <label class="hc-label" for="ov-person">{{ __('offline.page.person') }}<span class="req" aria-hidden="true">*</span></label>
                            <select class="hc-select" id="ov-person" @change="ed.person = $event.target.value">
                                <template x-for="p in ed.people" :key="p.id">
                                    <option :value="p.id" :selected="String(p.id) === String(ed.person)" x-text="p.name + (p.beneficiary ? '' : ' · ' + (p.role || ''))"></option>
                                </template>
                            </select>
                        </div>
                    </template>
                </div></div>
            </section>

            <template x-for="sec in ed.sections" :key="sec.key">
                <template x-if="ed.sectionShown(sec)">
                    <section class="hc-card">
                        <header class="hc-card-head"><div><h2 x-text="sec.title || @js(__('kobo.visit.other_section'))"></h2></div></header>
                        <div class="hc-card-body"><div class="hc-form-grid">
                            <template x-for="item in sec.items" :key="item.key">
                                <div class="hc-ov-item" :class="item.group !== null && 'is-group'">
                                    <template x-if="item.group === null && !ed.isHidden(item.field)">
                                        <div x-data="{ g: null, i: null, f: item.field }">@include('offline.partials.field')</div>
                                    </template>
                                    <template x-if="item.group !== null && !ed.groupHidden(item.group)">
                                        <div class="hc-grid" x-data="{ g: item.group }">
                                            <template x-for="(row, i) in ed.rows(g)" :key="g + '-' + i">
                                                <div class="hc-card hc-ov-row">
                                                    <div class="hc-form-grid">
                                                        <template x-for="f in item.fields" :key="f.index">
                                                            <template x-if="!ed.rowHidden(g, i, f)">
                                                                <div>@include('offline.partials.field')</div>
                                                            </template>
                                                        </template>
                                                    </div>
                                                    <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" x-show="ed.rows(g).length > 1" @click="window.confirm(@js(__('people.confirm_delete_row'))) && ed.removeRow(g, i)"><x-hc.icon name="x" :size="18"/>{{ __('kobo.visit.remove_row') }}</button>
                                                </div>
                                            </template>
                                            <div><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" @click="ed.addRow(g)" :disabled="ed.rows(g).length >= 30"><x-hc.icon name="plus" :size="18"/>{{ __('kobo.visit.add_row') }}</button></div>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div></div>
                    </section>
                </template>
            </template>

            <section class="hc-card">
                <header class="hc-card-head"><div><h2>{{ __('offline.page.visitors') }}</h2></div></header>
                <div class="hc-card-body"><div class="hc-form-grid">
                    <template x-for="(v, n) in ed.visitors" :key="n">
                        <div class="hc-field">
                            <label class="hc-label" :for="'ov-visitor-' + n"><span x-text="fmt(t.visitor, { n: n + 1 })"></span><span class="req" aria-hidden="true" x-show="n === 0">*</span></label>
                            <select class="hc-select" :id="'ov-visitor-' + n" @change="ed.visitors[n] = $event.target.value">
                                <option value="">—</option>
                                <template x-for="o in ed.visitorOptions" :key="o.id">
                                    <option :value="o.id" :selected="String(o.id) === String(ed.visitors[n])" x-text="o.name"></option>
                                </template>
                            </select>
                        </div>
                    </template>
                </div></div>
            </section>

            <template x-if="edNote">
                <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/>
                    <div><p><span x-text="edNote.text"></span> <span class="num" x-show="edNote.list.length" x-text="'(' + edNote.list.length + ')'"></span></p>
                        <p x-show="edNote.list.length" style="margin:4px 0 0">{{ __('offline.page.draft_how') }}</p>
                        <ul class="hc-ov-missing"><template x-for="(p, n) in edNote.list" :key="n"><li><button type="button" class="hc-ov-jump" @click="jump(p)" :disabled="!p.id"><strong x-show="p.label" x-text="p.label + ': '"></strong><span x-text="p.message"></span></button></li></template></ul>
                    </div>
                </div>
            </template>

            <div class="hc-ov-actions">
                <button type="button" class="hc-btn hc-btn-primary" @click="save()" :disabled="saving"><x-hc.icon name="check" :size="18"/>{{ __('offline.page.save') }}</button>
                <button type="button" class="hc-btn hc-btn-ghost" @click="closeForm()">{{ __('offline.page.back') }}</button>
            </div>
        </div>
    </template>

    {{-- ============================================================ search, project, waiting list --}}
    <template x-if="!ed && account !== null">
        <div class="hc-grid">
            <section class="hc-card">
                <header class="hc-card-head"><div><h2>{{ __('offline.page.packs') }}</h2></div></header>
                <div class="hc-card-body">
                    <p class="muted" style="margin:0" x-show="cities.length === 0">{{ __('offline.page.no_pack') }}</p>
                    <ul class="hc-ov-list">
                        <template x-for="c in cities" :key="c.city">
                            <li>
                                <strong x-text="c.name"></strong>
                                <span class="muted num" x-text="fmt(t.projects_count, { count: c.projects ?? 0 })"></span>
                                <span :class="c.state === 'fresh' ? 'hc-badge hc-badge-ok' : 'hc-badge hc-badge-warn'"
                                      x-text="fmt(c.state === 'fresh' ? t.pack_fresh : t.pack_stale, { date: packDate(c) })"></span>
                            </li>
                        </template>
                    </ul>
                </div>
            </section>

            <section class="hc-card" x-show="cities.length > 0">
                <header class="hc-card-head"><div><h2>{{ __('offline.page.search') }}</h2></div></header>
                <div class="hc-card-body hc-grid">
                    <div class="hc-form-grid">
                        <div class="hc-field">
                            <label class="hc-label" for="ov-q">{{ __('offline.page.search') }}</label>
                            <input class="hc-input" id="ov-q" type="search" x-model="q" @input.debounce.250ms="search()" placeholder="{{ __('offline.page.search_placeholder') }}" autocomplete="off">
                        </div>
                        <template x-if="cities.length > 1">
                            <div class="hc-field">
                                <label class="hc-label" for="ov-city">{{ __('offline.page.city') }}</label>
                                <select class="hc-select" id="ov-city" x-model="city" @change="search()">
                                    <option value="">{{ __('offline.page.all_cities') }}</option>
                                    <template x-for="c in cities" :key="c.city"><option :value="String(c.city)" x-text="c.name"></option></template>
                                </select>
                            </div>
                        </template>
                    </div>
                    <p class="muted" style="margin:0" x-show="results.length === 0">{{ __('offline.page.no_results') }}</p>
                    <ul class="hc-ov-results">
                        <template x-for="p in results" :key="p.id">
                            <li><button type="button" @click="pickProject(p)" :aria-pressed="project && project.id === p.id">
                                <span class="ltr num" x-text="p.number"></span>
                                <span class="hc-ov-name" x-text="p.beneficiary || '—'"></span>
                                <span class="muted" x-text="p.name"></span>
                            </button></li>
                        </template>
                    </ul>
                </div>
            </section>

            <template x-if="project">
                <section class="hc-card" id="ov-project">
                    <header class="hc-card-head"><div><h2>{{ __('offline.page.new_visit') }}</h2></div></header>
                    <div class="hc-card-body hc-grid">
                        <dl class="hc-dl">
                            <div><dt>{{ __('offline.page.number') }}</dt><dd class="ltr num" x-text="project.number"></dd></div>
                            <div><dt>{{ __('offline.page.beneficiary') }}</dt><dd x-text="project.beneficiary || '—'"></dd></div>
                            <div><dt>{{ __('offline.page.project') }}</dt><dd x-text="project.name || '—'"></dd></div>
                            <div x-show="cities.length > 1"><dt>{{ __('offline.page.city') }}</dt><dd x-text="cityName(project.city)"></dd></div>
                        </dl>
                        <template x-if="cityState(project.city) !== 'fresh'">
                            <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/><div><p>{{ __('offline.page.stale_city') }}</p></div></div>
                        </template>
                        <template x-if="cityState(project.city) === 'fresh'">
                            <div>
                                <h3 class="hc-ov-h">{{ __('offline.page.choose_form') }}</h3>
                                <p class="muted" x-show="forms.length === 0">{{ __('offline.page.no_forms') }}</p>
                                <ul class="hc-ov-results">
                                    <template x-for="f in forms" :key="f.uid">
                                        <li><button type="button" @click="openNew(f.uid)" :disabled="f.taken"><span x-text="formLabel(f)"></span></button></li>
                                    </template>
                                </ul>
                            </div>
                        </template>
                    </div>
                </section>
            </template>

            <section class="hc-card">
                <header class="hc-card-head"><div><h2>{{ __('offline.page.list') }}</h2></div></header>
                <div class="hc-card-body">
                    <p class="muted" style="margin:0" x-show="visits.length === 0">{{ __('offline.page.list_empty') }}</p>
                    <ul class="hc-ov-queue">
                        <template x-for="v in visits" :key="v.uuid">
                            <li>
                                <div class="hc-ov-queue-head">
                                    <span class="ltr num" x-text="v.projectNumber"></span>
                                    <strong x-text="v.beneficiaryName || '—'"></strong>
                                    <span :class="statusTone(v.status)" x-text="t.status?.[v.status] ?? v.status"></span>
                                </div>
                                <p class="muted" style="margin:0"><span x-text="v.formName || v.formUid"></span> · <span class="num ltr" x-text="v.date"></span></p>
                                <ul class="hc-ov-reasons" x-show="reasons(v).length"><template x-for="(m, n) in reasons(v)" :key="n"><li x-text="m"></li></template></ul>
                                <p class="hc-hint" style="margin:0" x-show="perVisit[v.uuid]" x-text="perVisit[v.uuid]"></p>
                                <p class="hc-hint" style="margin:0" x-show="locked(v)" x-text="t.cannot_resend"></p>
                                <div class="hc-ov-actions">
                                    <template x-if="v.status === 'accepted' && v.result && v.result.url"><a class="hc-btn hc-btn-ghost hc-btn-sm" :href="v.result.url">{{ __('offline.page.open') }}</a></template>
                                    <template x-if="v.status !== 'accepted' && !locked(v)"><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" @click="openVisit(v)"><x-hc.icon name="edit" :size="18"/>{{ __('offline.page.edit') }}</button></template>
                                    <template x-if="v.status !== 'accepted'"><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" @click="discard(v)"><x-hc.icon name="x" :size="18"/>{{ __('offline.page.discard') }}</button></template>
                                </div>
                            </li>
                        </template>
                    </ul>
                </div>
            </section>
        </div>
    </template>
</div>
</x-layouts.offline>
