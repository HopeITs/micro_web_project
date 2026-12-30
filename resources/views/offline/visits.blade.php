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
        'basics' => __('kobo.visit.basics'), 'other_section' => __('kobo.visit.other_section'),
        'step_missing' => __('forms.page.missing'), 'step_started' => __('forms.page.started'), 'step_empty' => __('forms.page.empty'),
    ];
@endphp
<x-layouts.offline :title="__('offline.page.title')">
<script type="application/json" id="offline-strings">@json($strings)</script>
<div class="hc-pf fm hc-ov" x-data="offlineVisits">
    {{-- What the page is, the connection, and the main action: send. While a form is open its own head and save bar take this place. --}}
    <header class="hc-ov-head">
        <div class="hc-pf-identity">
            <h1><span x-show="!ed">{{ __('offline.page.title') }}</span><template x-if="ed"><span x-text="ed.def.name"></span></template></h1>
            <template x-if="ed">
                <ul class="hc-pf-facts">
                    <li><strong x-text="ed.project.beneficiary || '—'"></strong></li>
                    <li><bdi x-text="ed.project.name || '—'"></bdi></li>
                    <li><bdi class="ltr num" x-text="ed.project.number"></bdi></li>
                    <li x-text="(t.types?.[ed.def.type] ?? ed.def.type) + ' · ' + (t.categories?.[ed.def.category] ?? ed.def.category)"></li>
                </ul>
            </template>
            <p class="hc-ov-net"><span role="status"><span class="hc-ov-net" x-show="online"><x-hc.icon name="wifi"/>{{ __('offline.page.online') }}</span><span class="hc-ov-net" x-show="!online" x-cloak><x-hc.icon name="wifi-off"/>{{ __('offline.page.offline') }}</span></span>
                <span x-show="waiting > 0" x-cloak><span aria-hidden="true">·</span><span x-text="fmt(t.waiting, { count: waiting })"></span></span></p>
        </div>
        <div class="hc-ov-acts" x-show="!ed">
            <button type="button" class="hc-btn hc-btn-primary" @click="send()" :disabled="busy !== null || account === null || readyCount === 0 || ed !== null"><x-hc.icon name="upload" :size="18"/>{{ __('offline.page.send') }}<span class="num" x-show="readyCount > 0" x-cloak x-text="'(' + readyCount + ')'"></span></button>
            <button type="button" class="hc-btn hc-btn-secondary" @click="download()" :disabled="busy !== null || !online"><x-hc.icon name="download" :size="18"/>{{ __('offline.page.download') }}</button>
        </div>
    </header>

    <template x-if="note && !(ed && note.type === 'success')">
        <div :class="'hc-alert hc-alert-' + note.type" :role="note.type === 'danger' || note.type === 'warning' ? 'alert' : 'status'">
            <x-hc.icon name="info"/>
            <div><p x-text="note.text"></p>
                <p class="hc-ov-alert-acts" x-show="signedOut"><a class="hc-btn hc-btn-secondary" :href="signInUrl()">{{ __('offline.page.sign_in') }}</a></p>
            </div>
        </div>
    </template>
    <template x-if="signedOut && !note">
        <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/>
            <div><p>{{ __('offline.page.sign_in_needed') }}</p><p class="hc-ov-alert-acts"><a class="hc-btn hc-btn-secondary" :href="signInUrl()">{{ __('offline.page.sign_in') }}</a></p></div>
        </div>
    </template>
    <template x-if="!ed && readyCount === 0 && draftCount > 0">
        <div class="hc-alert hc-alert-warning" role="status"><x-hc.icon name="warning"/><div><p x-text="fmt(t.drafts_hint, { count: draftCount })"></p></div></div>
    </template>

    {{-- iPhone / iPad outside the installed app: how to install, and why --}}
    <template x-if="!ed && ios && !installed">
        <section class="hc-card fm-section">
            <h2>{{ __('offline.page.install_title') }}</h2>
            <ol class="hc-ov-steps">
                <li>{{ __('hc.pwa_ios_step1') }} <span class="hc-install-share"><x-hc.icon name="share" :size="18"/></span></li>
                <li>{{ __('hc.pwa_ios_step2') }}</li>
                <li>{{ __('hc.pwa_ios_step3') }}</li>
            </ol>
            <p class="hc-error">{{ __('offline.page.install_warning') }}</p>
        </section>
    </template>
    <template x-if="!ed && !ios && !installed && prompt">
        <div class="hc-alert hc-alert-info" role="status"><x-hc.icon name="install"/>
            <div><p>{{ __('offline.page.install_android') }}</p><p class="hc-ov-alert-acts"><button type="button" class="hc-btn hc-btn-secondary" @click="install()">{{ __('offline.page.install') }}</button></p></div>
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

    {{-- ============================================================ the form, in the shape of livewire/kobo-visit-form --}}
    <template x-if="ed">
        <div class="hc-ov-form" x-effect="ed.refresh()">
            <template x-if="ed.serverGeneral.length">
                <div class="hc-alert hc-alert-danger" role="alert"><x-hc.icon name="warning"/><div><template x-for="m in ed.serverGeneral"><p x-text="m"></p></template></div></div>
            </template>
            <template x-if="ed.used !== null">
                <div class="hc-alert hc-alert-danger" role="alert"><x-hc.icon name="warning"/><div><p x-text="t.number_used.replace(':number', ed.used)"></p></div></div>
            </template>

            <div class="fm-body" id="ov-form" x-effect="syncSteps()">
                {{-- The parts of the form; the signs are those of x-form.steps. --}}
                <nav class="fm-steps" aria-label="{{ __('forms.page.sections') }}">
                    <button type="button" class="fm-steps-now" @click="list = !list" :aria-expanded="list" aria-controls="ov-steps">
                        <span class="fm-steps-n num" x-text="(stepAt() + 1) + ' / ' + steps.length"></span><strong x-text="steps[stepAt()]?.title"></strong><x-hc.icon name="chevron" :size="18"/>
                    </button>
                    <div class="fm-steps-list" id="ov-steps" :class="{ 'is-open': list }">
                        <ol>
                            <template x-for="(s, n) in steps" :key="s.key">
                                <li><button type="button" class="fm-step" :class="s.sign" @click="goPart(s.key)" :aria-current="part === s.key ? 'step' : null">
                                    <span class="fm-sign" aria-hidden="true"><i x-text="s.sign === 'has-error' ? '!' : s.sign === 'is-done' ? '✓' : ''"></i></span>
                                    <span class="t"><span class="num" x-text="(n + 1) + '.'"></span> <span x-text="s.title"></span> <small x-show="s.missing > 0" x-text="stepWords(s)"></small><span class="sr-only" x-show="s.missing === 0" x-text="' · ' + stepWords(s)"></span></span></button></li>
                            </template>
                        </ol>
                        <button type="button" class="hc-pf-link fm-all" @click="showAll(!all)"><span x-show="!all">{{ __('forms.page.all') }}</span><span x-show="all" x-cloak>{{ __('forms.page.one') }}</span></button>
                    </div>
                </nav>

                <div class="fm-main" @input="touched = true" @change="touched = true">
                    <section class="hc-card fm-section" id="ov-part-basics" data-part="basics" aria-labelledby="ov-part-basics-title" :data-closed="!all && part !== 'basics'">
                        <h2 id="ov-part-basics-title" tabindex="-1">{{ __('kobo.visit.basics') }}</h2>
                        <div class="fm-grid">
                            <div class="hc-field fm-s">
                                <label class="hc-label" for="ov-date">{{ __('offline.page.date') }}<span class="req" aria-hidden="true">*</span></label>
                                <input class="hc-input num ltr" type="date" id="ov-date" x-model="ed.date" :max="ed.today" :min="ed.project.loan_date || null">
                            </div>
                            <template x-if="!ed.opening">
                                <div class="hc-field fm-l">
                                    <label class="hc-label" for="ov-person">{{ __('offline.page.person') }}<span class="req" aria-hidden="true">*</span></label>
                                    <select class="hc-select" id="ov-person" @change="ed.person = $event.target.value">
                                        <template x-for="p in ed.people" :key="p.id">
                                            <option :value="p.id" :selected="String(p.id) === String(ed.person)" x-text="p.name + (p.beneficiary ? '' : ' · ' + (p.role || ''))"></option>
                                        </template>
                                    </select>
                                </div>
                            </template>
                        </div>
                    </section>

                    <template x-for="sec in ed.sections" :key="sec.key">
                        <template x-if="ed.sectionShown(sec)">
                            <section class="hc-card fm-section" :id="'ov-part-' + sec.key" :data-part="sec.key" :aria-labelledby="'ov-part-' + sec.key + '-title'" :data-closed="!all && part !== sec.key">
                                <h2 :id="'ov-part-' + sec.key + '-title'" tabindex="-1" x-text="sec.title || t.other_section"></h2>
                                <div class="fm-grid">
                                    <template x-for="item in sec.items" :key="item.key">
                                        <div :class="item.group !== null ? 'fm-w' : ed.size(item.field)" x-show="item.group !== null ? !ed.groupHidden(item.group) : !ed.isHidden(item.field)">
                                            <template x-if="item.group === null && !ed.isHidden(item.field)">
                                                <div x-data="{ g: null, i: null, f: item.field }">@include('offline.partials.field')</div>
                                            </template>
                                            <template x-if="item.group !== null && !ed.groupHidden(item.group)">
                                                <div class="fm-repeat" x-data="{ g: item.group }">
                                                    <template x-for="(row, i) in ed.rows(g)" :key="g + '-' + i">
                                                        <div class="fm-repeat-row">
                                                            <div class="fm-grid">
                                                                <template x-for="f in item.fields" :key="f.index">
                                                                    <template x-if="!ed.rowHidden(g, i, f)">
                                                                        <div :class="ed.size(f)">@include('offline.partials.field')</div>
                                                                    </template>
                                                                </template>
                                                            </div>
                                                            <button type="button" class="hc-btn hc-btn-ghost hc-btn-sm" x-show="ed.rows(g).length > 1" @click="if (window.confirm(@js(__('people.confirm_delete_row')))) { ed.removeRow(g, i); touched = true }"><x-hc.icon name="x" :size="18"/>{{ __('kobo.visit.remove_row') }}</button>
                                                        </div>
                                                    </template>
                                                    <div><button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="ed.addRow(g); touched = true" :disabled="ed.rows(g).length >= 30"><x-hc.icon name="plus" :size="18"/>{{ __('kobo.visit.add_row') }}</button></div>
                                                </div>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </section>
                        </template>
                    </template>

                    <section class="hc-card fm-section" id="ov-part-visitors" data-part="visitors" aria-labelledby="ov-part-visitors-title" :data-closed="!all && part !== 'visitors'">
                        <h2 id="ov-part-visitors-title" tabindex="-1">{{ __('offline.page.visitors') }}</h2>
                        <div class="fm-grid">
                            <template x-for="(v, n) in ed.visitors" :key="n">
                                <div class="hc-field fm-l">
                                    <label class="hc-label" :for="'ov-visitor-' + n"><span x-text="fmt(t.visitor, { n: n + 1 })"></span><span class="req" aria-hidden="true" x-show="n === 0">*</span></label>
                                    <select class="hc-select" :id="'ov-visitor-' + n" @change="ed.visitors[n] = $event.target.value">
                                        <option value="">—</option>
                                        <template x-for="o in ed.visitorOptions" :key="o.id">
                                            <option :value="o.id" :selected="String(o.id) === String(ed.visitors[n])" x-text="o.name"></option>
                                        </template>
                                    </select>
                                </div>
                            </template>
                        </div>
                    </section>

                    <div class="fm-pager" x-show="!all && steps.length > 1">
                        <button type="button" class="hc-btn hc-btn-ghost" x-show="beside(-1)" @click="goPart(beside(-1).key)"><x-hc.icon name="arrow" :size="16" class="hc-back-icon"/><span x-text="beside(-1)?.title"></span></button>
                        <button type="button" class="hc-btn hc-btn-secondary" x-show="beside(1)" @click="goPart(beside(1).key)"><span><span class="fm-next">{{ __('forms.page.next') }}</span> <span x-text="beside(1)?.title"></span></span><x-hc.icon name="arrow" :size="16"/></button>
                    </div>

                    <template x-if="edNote">
                        <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/>
                            <div><p><span x-text="edNote.text"></span> <span class="num" x-show="edNote.list.length" x-text="'(' + edNote.list.length + ')'"></span></p>
                                <p x-show="edNote.list.length">{{ __('offline.page.draft_how') }}</p>
                                <ul class="hc-ov-missing"><template x-for="(p, n) in edNote.list" :key="n"><li><button type="button" class="hc-ov-jump" @click="jump(p)" :disabled="!p.id"><strong x-show="p.label" x-text="p.label + ': '"></strong><span x-text="p.message"></span></button></li></template></ul>
                            </div>
                        </div>
                    </template>

                    <x-form.bar>
                        <x-slot:state><span x-show="edNote?.list.length" x-text="stepWords({ sign: 'is-missing', missing: edNote?.list.length })"></span></x-slot:state>
                        <button type="button" class="hc-btn hc-btn-ghost" @click="closeForm()">{{ __('offline.page.back') }}</button>
                        <button type="button" class="hc-btn hc-btn-primary" @click="save()" :disabled="saving">{{ __('offline.page.save') }}</button>
                    </x-form.bar>
                </div>
            </div>
        </div>
    </template>

    {{-- ============================================================ the visits of this phone, then a new one: the project, its form --}}
    <template x-if="!ed && account !== null">
        <div class="hc-ov-home">
            <section class="hc-card fm-section hc-ov-list">
                <h2>{{ __('offline.page.list') }}</h2>
                <p class="muted" x-show="visits.length === 0">{{ __('offline.page.list_empty') }}</p>
                <ul class="hc-ov-rows" x-show="visits.length > 0">
                    <template x-for="v in visits" :key="v.uuid">
                        <li class="hc-ov-visit">
                            <div class="hc-ov-text">
                                <strong x-text="v.beneficiaryName || '—'"></strong>
                                <span class="hc-ov-sub"><bdi class="ltr num" x-text="v.projectNumber"></bdi> · <bdi x-text="v.formName || v.formUid"></bdi> · <bdi class="num ltr" x-text="v.date"></bdi></span>
                            </div>
                            <span :class="statusTone(v.status)">
                                @foreach(['draft' => 'pencil', 'ready' => 'upload', 'refused' => 'warning', 'accepted' => 'check'] as $status => $icon)<template x-if="v.status === '{{ $status }}'"><x-hc.icon :name="$icon" :size="18"/></template>@endforeach
                                <span x-text="t.status?.[v.status] ?? v.status"></span>
                            </span>
                            <div class="hc-ov-visit-more" x-show="reasons(v).length || perVisit[v.uuid] || locked(v)">
                                <ul class="hc-ov-reasons" x-show="reasons(v).length"><template x-for="(m, n) in reasons(v)" :key="n"><li x-text="m"></li></template></ul>
                                <p class="hc-hint" x-show="perVisit[v.uuid]" x-text="perVisit[v.uuid]"></p>
                                <p class="hc-hint" x-show="locked(v)" x-text="t.cannot_resend"></p>
                            </div>
                            <div class="hc-ov-visit-acts">
                                <template x-if="v.status === 'accepted' && v.result && v.result.url"><a class="hc-btn hc-btn-secondary hc-btn-sm" :href="v.result.url">{{ __('offline.page.open') }}</a></template>
                                <template x-if="v.status !== 'accepted' && !locked(v)"><button type="button" class="hc-btn hc-btn-secondary hc-btn-sm" @click="openVisit(v)">{{ __('offline.page.edit') }}</button></template>
                                <template x-if="v.status !== 'accepted'"><button type="button" class="hc-btn hc-btn-ghost hc-btn-sm fm-danger" @click="discard(v)">{{ __('offline.page.discard') }}</button></template>
                            </div>
                        </li>
                    </template>
                </ul>
            </section>

            <template x-if="project">
                <section class="hc-card fm-section hc-ov-list" id="ov-project">
                    <h2>{{ __('offline.page.new_visit') }}</h2>
                    <ul class="hc-pf-facts">
                        <li><strong x-text="project.beneficiary || '—'"></strong></li>
                        <li><bdi x-text="project.name || '—'"></bdi></li>
                        <li><bdi class="ltr num" x-text="project.number"></bdi></li>
                        <li x-show="cities.length > 1" x-text="cityName(project.city)"></li>
                    </ul>
                    <template x-if="cityState(project.city) !== 'fresh'">
                        <div class="hc-alert hc-alert-warning" role="alert"><x-hc.icon name="warning"/><div><p>{{ __('offline.page.stale_city') }}</p></div></div>
                    </template>
                    <template x-if="cityState(project.city) === 'fresh'">
                        <h3>{{ __('offline.page.choose_form') }}</h3>
                    </template>
                    <template x-if="cityState(project.city) === 'fresh' && forms.length === 0">
                        <p class="muted">{{ __('offline.page.no_forms') }}</p>
                    </template>
                    <template x-if="cityState(project.city) === 'fresh' && forms.length > 0">
                        <ul class="hc-ov-rows">
                            <template x-for="f in forms" :key="f.uid">
                                <li><button type="button" class="hc-ov-row" @click="openNew(f.uid)" :disabled="f.taken"><span class="hc-ov-text"><strong x-text="f.name"></strong><span class="hc-ov-sub" x-text="formSub(f)"></span></span><x-hc.icon name="arrow" :size="18"/></button></li>
                            </template>
                        </ul>
                    </template>
                </section>
            </template>

            <section class="hc-card fm-section hc-ov-list" x-show="cities.length > 0">
                <h2 id="ov-search">{{ __('offline.page.search') }}</h2>
                <div class="fm-grid">
                    <input class="hc-input fm-l" id="ov-q" type="search" x-model="q" @input.debounce.250ms="search()" placeholder="{{ __('offline.page.search_placeholder') }}" aria-labelledby="ov-search" autocomplete="off">
                    <template x-if="cities.length > 1">
                        <select class="hc-select fm-m" id="ov-city" x-model="city" @change="search()" aria-label="{{ __('offline.page.city') }}">
                            <option value="">{{ __('offline.page.all_cities') }}</option>
                            <template x-for="c in cities" :key="c.city"><option :value="String(c.city)" x-text="c.name"></option></template>
                        </select>
                    </template>
                </div>
                <p class="muted" x-show="results.length === 0">{{ __('offline.page.no_results') }}</p>
                <ul class="hc-ov-rows" x-show="results.length > 0">
                    <template x-for="p in results" :key="p.id">
                        <li><button type="button" class="hc-ov-row" @click="pickProject(p)" :aria-pressed="project && project.id === p.id ? 'true' : 'false'">
                            <span class="hc-ov-text"><strong x-text="p.beneficiary || '—'"></strong><span class="hc-ov-sub"><bdi class="ltr num" x-text="p.number"></bdi> · <span x-text="p.name"></span></span></span>
                            <x-hc.icon name="arrow" :size="18"/>
                        </button></li>
                    </template>
                </ul>
            </section>

            {{-- The downloaded cities: one line, open by itself when one of them must be updated. --}}
            <p class="fm-note" x-show="cities.length === 0">{{ __('offline.page.no_pack') }}</p>
            <details class="fm-fold fm-panel" x-show="cities.length > 0" :open="cities.some((c) => c.state !== 'fresh')">
                <summary><span class="fm-fold-title">{{ __('offline.page.packs') }}</span><span class="fm-fold-note num" x-text="fmt(t.projects_count, { count: projectsTotal })"></span><x-hc.icon name="chevron" :size="18" class="chev"/></summary>
                <ul class="hc-ov-cities">
                    <template x-for="c in cities" :key="c.city">
                        <li>
                            <strong x-text="c.name"></strong>
                            <span class="hc-ov-sub num" x-text="fmt(t.projects_count, { count: c.projects ?? 0 })"></span>
                            <span class="hc-l-state is-chip" :class="c.state === 'fresh' ? 'hc-tone-ok' : 'hc-tone-warn'"><template x-if="c.state === 'fresh'"><x-hc.icon name="check" :size="18"/></template><template x-if="c.state !== 'fresh'"><x-hc.icon name="clock" :size="18"/></template><span x-text="fmt(c.state === 'fresh' ? t.pack_fresh : t.pack_stale, { date: packDate(c) })"></span></span>
                        </li>
                    </template>
                </ul>
            </details>
        </div>
    </template>

    <p class="fm-note" x-show="!ed">{{ __('offline.page.intro') }}</p>
</div>
</x-layouts.offline>
