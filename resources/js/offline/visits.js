/**
 * X10 T6 — the offline visits page (resources/views/offline/visits.blade.php), its own Vite entry with its own Alpine (no Livewire).
 * Plan: docs/planning/x10-offline-visits/plan.md ("Phone"). Once loaded it works with no network: projects, forms and the waiting list
 * live in IndexedDB keyed by account (db.js, queue.js). The page markup holds interface strings only; everything about an account,
 * project or person comes from IndexedDB or the JSON endpoints. Nothing is sent before the visitor presses "Send".
 */
import Alpine from 'alpinejs';
import * as db from './db.js';
import * as queue from './queue.js';
import * as api from './api.js';
import { createEditor } from './form.js';
import { ruleForm, toIndexes, errorsToPaths } from './answers.js';
import { offeredForms, sendOrder, localDate } from './choose.js';

const ACCOUNT_KEY = 'mp-offline.account';
const PAGE_CACHE = 'mp-offline-pages-v1';
/** "Show all parts of a form": the same habit as on the online forms (resources/js/modules/forms.js). */
const ALL_KEY = 'mp.form.all-sections';

const readAccount = () => {
    try { return localStorage.getItem(ACCOUNT_KEY); } catch (_) { return null; }
};
const writeAccount = (id) => {
    try { localStorage.setItem(ACCOUNT_KEY, String(id)); } catch (_) { /* private mode */ }
};
/** Account ids are numbers in IndexedDB (the session gives numbers). */
const asId = (v) => (v === null || v === undefined || v === '' ? null : Number(v));

const standalone = () => window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
const appleMobile = () => /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

/** Keep a copy of this page and its built files for opening without network (the service worker serves it). Failures are ignored. */
async function cacheShell() {
    try {
        if (!('caches' in window)) return;
        const cache = await caches.open(PAGE_CACHE);
        const urls = new Set();
        document.querySelectorAll('link[rel="stylesheet"][href], link[rel="modulepreload"][href], script[src]').forEach((el) => {
            const u = new URL(el.href || el.src, location.href);
            if (u.origin === location.origin) urls.add(u.pathname);
        });
        ['/assets/fonts/SomarSans-Regular.otf', '/assets/fonts/SOMARSANS-MEDIUM.OTF', '/assets/fonts/SOMARSANS-BOLD.OTF', '/assets/brand/micro-projects.svg']
            .forEach((u) => urls.add(u));
        const add = (u) => cache.add(new Request(u, { credentials: 'same-origin' }));
        await Promise.all([...urls].map((u) => add(u).catch(() => undefined)));
        // The site may have been updated while this page stayed open: the page is stored only when the files it names are here (as public/sw.js).
        const filesOf = (html) => html.match(/\/build\/assets\/[\w.-]+\.(?:js|css)/g) ?? [];
        try {
            const page = await fetch(location.pathname, { credentials: 'same-origin' });
            if (page.ok && !page.redirected) {
                await Promise.all(filesOf(await page.clone().text()).map(async (u) => (await cache.match(u)) || add(u)));
                await cache.put(location.pathname, page);
            }
        } catch (_) { /* the stored page stays, with its files */ }
        // Drop built files that neither this page nor a stored one (Arabic, English) names.
        for (const req of await cache.keys()) {
            if (new URL(req.url).pathname.endsWith('/offline/visits')) filesOf(await (await cache.match(req)).text()).forEach((u) => urls.add(u));
        }
        for (const req of await cache.keys()) {
            const path = new URL(req.url).pathname;
            if (path.startsWith('/build/') && !urls.has(path)) await cache.delete(req).catch(() => false);
        }
    } catch (_) { /* no Cache API */ }
}

Alpine.data('offlineVisits', () => ({
    t: {},
    locale: document.documentElement.lang || 'ar',
    online: navigator.onLine,
    ready: false,
    storage: true,
    account: null,
    signedOut: false,
    note: null, // {type: info|success|warning|danger, text}
    busy: null, // 'download' | 'send' | null
    saving: false,
    cities: [], // pack metas with state
    city: '', // search city filter ('' = all)
    q: '',
    results: [],
    project: null,
    projectCity: null,
    forms: [],
    ed: null,
    edNote: null,
    visits: [],
    perVisit: {}, // uuid -> text of the last send attempt
    // How the open form is shown (the look of x-form.steps): its parts, the one on the screen, "all parts", the list on a phone, typed and not saved.
    steps: [],
    part: 'basics',
    all: false,
    list: false,
    touched: false,
    ios: false,
    installed: false,
    prompt: null,

    async init() {
        try { this.t = JSON.parse(document.getElementById('offline-strings')?.textContent || '{}'); } catch (_) { this.t = {}; }
        window.addEventListener('online', () => { this.online = true; });
        window.addEventListener('offline', () => { this.online = false; });
        this.installed = standalone();
        this.ios = appleMobile();
        try { this.all = localStorage.getItem(ALL_KEY) === '1'; } catch (_) { /* private mode */ }
        window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); this.prompt = e; });
        window.addEventListener('appinstalled', () => { this.prompt = null; this.installed = true; });
        const worker = document.querySelector('meta[name="mp-service-worker"]')?.content;
        if (worker && 'serviceWorker' in navigator && window.isSecureContext) navigator.serviceWorker.register(worker).catch(() => undefined);

        let id = asId(readAccount());
        if (navigator.onLine) {
            const s = await api.session(this.locale, 8000);
            if (s.status === 200 && s.data?.account) {
                id = asId(s.data.account.id);
                writeAccount(id);
            } else if (s.status === 401) {
                this.signedOut = true;
            }
        }
        this.account = id;
        try {
            // Second net of the sign-out wipe: packs of any account but the signed-in one go; with nobody known, every pack row goes (never queue rows).
            await queue.forgetOtherPacks(id);
            if (id !== null) {
                await queue.purgeExpired(id, Date.now());
                await this.reload();
            }
        } catch (_) {
            if (id !== null) this.storage = false;
        }
        this.ready = true;
    },

    say(type, text) { this.note = text ? { type, text } : null; },
    fmt(text, vars = {}) { return Object.entries(vars).reduce((s, [k, v]) => s.replaceAll(`:${k}`, String(v)), String(text ?? '')); },
    today() { return localDate(); },
    signInUrl() { return location.pathname; },

    async reload() {
        const now = Date.now();
        this.cities = (await db.getMetas(this.account)).map((m) => ({ ...m, state: queue.packState(m, now) }))
            .sort((x, y) => String(x.name ?? '').localeCompare(String(y.name ?? '')));
        if (this.city !== '' && !this.cities.some((c) => String(c.city) === String(this.city))) this.city = '';
        this.visits = await queue.listVisits(this.account);
        await this.search();
    },

    packDate(meta) { return meta?.downloadedAt ? new Date(meta.downloadedAt).toLocaleDateString(this.locale === 'ar' ? 'ar-SY' : 'en-GB') : ''; },
    get projectsTotal() { return this.cities.reduce((n, c) => n + Number(c.projects ?? 0), 0); },
    cityName(id) { return this.cities.find((c) => String(c.city) === String(id))?.name ?? ''; },
    cityState(id) { return this.cities.find((c) => String(c.city) === String(id))?.state ?? 'none'; },

    // ------------------------------------------------------------ download

    /** Session → forms → each city's pack, saved per city; cities no longer allowed are removed. */
    async download() {
        if (this.busy) return;
        if (!navigator.onLine) { this.say('warning', this.t.need_online); return; }
        this.busy = 'download';
        this.say('info', this.t.downloading);
        try {
            const s = await api.session(this.locale);
            if (s.status === 401) { this.signedOut = true; this.say('warning', this.t.sign_in_needed); return; }
            if (s.status === 429) { this.say('warning', this.t.rate_limited); return; }
            if (s.status !== 200 || !s.data?.account) { this.say('danger', s.status === 0 ? this.t.need_online : this.t.download_failed); return; }
            await this.useAccount(asId(s.data.account.id));
            this.signedOut = false;
            if (!s.data.cities?.length) { this.say('warning', this.t.no_cities); return; }
            const f = await api.forms(this.locale);
            if (f.status === 429) { this.say('warning', this.t.rate_limited); return; }
            if (f.status !== 200 || !f.data) { this.say('danger', f.status === 401 ? this.t.sign_in_needed : this.t.download_failed); return; }
            const defs = Object.values(f.data.forms ?? {});
            let projects = 0;
            // Fetch every city first, save afterwards: a failure (or the 6-per-minute limit of the pack route) leaves every previous pack untouched.
            const packs = [];
            for (const city of s.data.cities) {
                const p = await api.pack(this.locale, city.id);
                if (p.status === 429) { this.say('warning', this.t.rate_limited); return; }
                if (p.status !== 200 || !p.data) { this.say('danger', this.t.download_failed); return; }
                packs.push([city, p]);
            }
            for (const [city, p] of packs) {
                await db.savePack(this.account, city.id, {
                    meta: { name: city.name, code: city.code, opening: Boolean(city.opening), monitoring: Boolean(city.monitoring), formsVersion: f.data.forms_version, projects: p.data.projects.length },
                    forms: defs.filter((d) => Number(d.city) === Number(city.id)),
                    projects: p.data.projects,
                    cityData: { visitors: p.data.visitors ?? [], today: p.data.today ?? null },
                }, Date.now());
                projects += p.data.projects.length;
            }
            const allowed = s.data.cities.map((c) => Number(c.id));
            for (const meta of await db.getMetas(this.account)) {
                if (!allowed.includes(Number(meta.city))) await db.deletePackRows(this.account, meta.city);
            }
            await db.requestPersistence();
            await cacheShell();
            await this.reload();
            this.say('success', this.fmt(this.t.downloaded, { projects, cities: s.data.cities.length }));
        } catch (_) {
            this.say('danger', this.t.download_failed);
        } finally {
            this.busy = null;
        }
    },

    /** A different account signed in: show nothing of the previous one (its waiting visits stay stored, invisible). */
    async useAccount(id) {
        if (id === this.account) return;
        this.account = id;
        writeAccount(id);
        this.closeForm();
        this.project = null;
        this.perVisit = {};
        await queue.forgetOtherPacks(id);
        await queue.purgeExpired(id, Date.now());
        await this.reload();
    },

    // ------------------------------------------------------------ search and choose

    async search() {
        if (this.account === null) { this.results = []; return; }
        const opts = { limit: 30 };
        if (this.city !== '') opts.city = Number(this.city);
        this.results = await db.searchProjects(this.account, this.q, opts);
    },

    async pickProject(p) {
        this.project = p;
        this.projectCity = this.cities.find((c) => String(c.city) === String(p.city)) ?? null;
        const forms = await db.getForms(this.account, p.city);
        this.forms = offeredForms(forms, p, this.projectCity ?? {});
        this.$nextTick(() => document.getElementById('ov-project')?.scrollIntoView({ block: 'start', behavior: 'smooth' }));
    },

    /** The second line of a form in the list: its kind, then why it cannot be chosen or that it suits the project best. */
    formSub(f) {
        const type = this.t.types?.[f.type] ?? f.type;
        const cat = this.t.categories?.[f.category] ?? f.category;
        return `${type} · ${cat}${f.taken ? ` — ${this.t.opening_taken}` : f.suggested ? ' ★' : ''}`;
    },

    async openNew(uid) {
        if (!this.project || this.cityState(this.project.city) !== 'fresh') return;
        const def = await db.getForm(this.account, this.project.city, uid);
        if (!def) return;
        const cityData = await db.getCityData(this.account, this.project.city);
        this.edNote = null;
        this.ed = createEditor({ def, project: this.project, cityData, today: this.today(), t: this.t });
        this.showForm();
    },

    async openVisit(v) {
        if (v.status === 'accepted') return;
        const project = await db.getProject(this.account, v.project);
        const def = project ? await db.getForm(this.account, v.city, v.formUid) : null;
        if (!project || !def) { this.say('warning', this.t.pack_missing_for_visit); return; }
        const cityData = await db.getCityData(this.account, v.city);
        this.project = project;
        this.edNote = null;
        this.ed = createEditor({ def, project, cityData, visit: v, today: this.today(), t: this.t });
        this.showForm();
    },

    closeForm() { this.ed = null; this.edNote = null; this.touched = false; },

    // ------------------------------------------------------------ the parts of the open form

    showForm() { this.part = 'basics'; this.list = false; this.touched = false; this.scrollTop(); },
    /** Follows the answers: a part whose questions are all hidden leaves the list. */
    syncSteps() {
        if (!this.ed) return;
        const steps = this.ed.parts();
        this.steps = steps;
        if (!steps.some((s) => s.key === this.part)) this.part = steps[0].key;
    },
    stepAt() { return this.steps.findIndex((s) => s.key === this.part); },
    beside(way) { return this.steps[this.stepAt() + way] ?? null; },
    stepWords(s) { return s.missing ? this.fmt(s.sign === 'has-error' ? this.t.step_fix : this.t.step_missing, { count: s.missing }) : this.t[s.sign === 'is-done' ? 'step_started' : 'step_empty']; },
    showAll(all) {
        this.all = all;
        try { localStorage.setItem(ALL_KEY, all ? '1' : '0'); } catch (_) { /* private mode */ }
        this.goPart(this.part);
    },
    goPart(key) {
        this.part = key;
        this.list = false;
        this.$nextTick(() => {
            const section = document.getElementById(`ov-part-${key}`);
            (this.all ? section : document.getElementById('ov-form'))?.scrollIntoView({ block: 'start' });
            section?.querySelector('h2')?.focus({ preventScroll: true });
        });
    },
    /** Go to the question a "still missing" line speaks of (choice questions have no single input: their title is the target). */
    jump(p) {
        const el = p?.id ? document.getElementById(p.id) ?? document.getElementById(`${p.id}-l`) : null;
        if (!el) return;
        const part = el.closest('[data-part]')?.dataset.part;
        if (part) this.part = part;
        this.$nextTick(() => {
            el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            el.focus?.({ preventScroll: true });
        });
    },
    get draftCount() { return this.visits.filter((x) => x.status === 'draft').length; },
    scrollTop() { this.$nextTick(() => window.scrollTo({ top: 0, behavior: 'smooth' })); },

    /** Save into the waiting list: `ready` when nothing is missing, otherwise `draft` with the list of what is missing. */
    async save() {
        const ed = this.ed;
        if (!ed || this.saving) return;
        this.saving = true;
        const created = !ed.uuid;
        if (created) ed.uuid = queue.newUuid(); // before the first await: a second tap can never make a second row
        try {
            ed.tried = true;
            ed.refresh();
            const problems = ed.problems();
            const data = ed.snapshot();
            const now = Date.now();
            const base = {
                project: Number(ed.project.id), city: Number(ed.project.city), formUid: ed.def.uid, formName: ed.def.name, formType: ed.def.type,
                projectNumber: ed.project.number, beneficiaryName: ed.project.beneficiary, ...data,
            };
            let row;
            let message = null;
            if (created) {
                row = await queue.addVisit(this.account, { ...base, uuid: ed.uuid }, now);
            } else {
                row = await queue.updateVisit(this.account, ed.uuid, data, now);
                if (!row) {
                    const existing = await queue.getVisit(this.account, ed.uuid);
                    if (existing && existing.status === 'accepted') {
                        this.closeForm();
                        this.visits = await queue.listVisits(this.account);
                        this.say('warning', this.t.visit_locked);
                        return;
                    }
                    // Discarded in another tab: keep the edits as a new visit.
                    row = await queue.addVisit(this.account, base, now);
                    ed.uuid = row.uuid;
                    message = this.t.visit_readded;
                }
            }
            await queue.setStatus(this.account, row.uuid, problems.length ? 'draft' : 'ready', null, now);
            this.visits = await queue.listVisits(this.account);
            if (problems.length) {
                this.touched = false;
                this.edNote = { type: 'warning', text: message ? `${message} ${this.t.saved_draft}` : this.t.saved_draft, list: problems };
                this.$nextTick(() => this.jump(problems[0]));
            } else {
                this.closeForm();
                this.say('success', message ? `${message} ${this.t.saved_ready}` : this.t.saved_ready);
                this.scrollTop();
            }
        } catch (_) {
            if (created) ed.uuid = null;
            this.edNote = { type: 'warning', text: this.t.save_failed, list: [] };
        } finally {
            this.saving = false;
        }
    },

    // ------------------------------------------------------------ waiting list

    /** The chip of a state, with the hues of the lists (x-list.row-state): recorded is green, refused is red. */
    statusTone(s) { return 'hc-l-state is-chip hc-tone-' + ({ refused: 'danger', accepted: 'ok' }[s] ?? 'wait'); },
    reasons(v) {
        if (v.status !== 'refused' || !v.result) return [];
        const out = [];
        if (v.result.reason && v.result.reason !== 'refused') out.push(this.t.results?.[v.result.reason] ?? v.result.reason);
        for (const [k, m] of Object.entries(v.result.fields ?? {})) out.push(`${v.result.labels?.[k] ?? ''}: ${m}`);
        for (const m of Object.values(v.result.general ?? {})) out.push(m);
        return out;
    },
    /** A visit the site refused for good: it can never be sent again, only discarded. */
    locked(v) { return v.status === 'refused' && ['deleted_on_server', 'uuid_conflict'].includes(v.result?.reason); },
    get waiting() { return this.visits.filter((v) => v.status !== 'accepted').length; },
    get readyCount() { return this.visits.filter((v) => v.status === 'ready').length; },

    async discard(v) {
        if (!window.confirm(this.t.discard_confirm)) return;
        await queue.discardVisit(this.account, v.uuid);
        if (this.ed?.uuid === v.uuid) this.closeForm();
        this.visits = await queue.listVisits(this.account);
    },

    // ------------------------------------------------------------ send

    /** "Send": session first, then the ready visits one by one (per project by visit date), each converted against fresh forms. */
    async send() {
        if (this.busy || this.account === null) return;
        this.perVisit = {};
        if (!navigator.onLine) { this.say('warning', this.t.no_network); return; }
        this.busy = 'send';
        this.say('info', this.t.sending);
        try {
            let s = await api.session(this.locale);
            if (s.status === 0) { this.say('warning', this.t.no_network); return; }
            if (s.status === 401) { this.signedOut = true; this.say('warning', this.t.sign_in_needed); return; }
            if (s.status !== 200 || !s.data?.account) { this.say('danger', this.t.server_error); return; }
            if (asId(s.data.account.id) !== this.account) { await this.useAccount(asId(s.data.account.id)); this.say('warning', this.t.other_account); return; }
            this.signedOut = false;
            let csrf = s.data.csrf;
            let fresh = await api.forms(this.locale);
            if (fresh.status !== 200 || !fresh.data) { this.say(fresh.status === 0 ? 'warning' : 'danger', fresh.status === 0 ? this.t.no_network : this.t.server_error); return; }
            const list = sendOrder(await queue.listVisits(this.account));
            if (!list.length) { this.say('info', this.t.nothing_ready); return; }
            const count = { accepted: 0, refused: 0, waiting: 0 };
            let limited = false;
            for (const v of list) {
                let outcome = await this.sendOne(v, csrf, fresh.data);
                if (outcome.kind === 'csrf') {
                    s = await api.session(this.locale);
                    if (s.status === 200 && s.data?.csrf) { csrf = s.data.csrf; outcome = await this.sendOne(v, csrf, fresh.data); }
                }
                if (outcome.kind === 'form_changed') {
                    const again = await api.forms(this.locale);
                    if (again.status === 200 && again.data) { fresh = again; outcome = await this.sendOne(v, csrf, fresh.data); }
                }
                if (outcome.kind === 'ratelimit') { this.say('warning', this.t.rate_limited); count.waiting++; limited = true; break; }
                if (outcome.kind === 'signin') { this.signedOut = true; this.say('warning', this.t.sign_in_needed); break; }
                if (outcome.kind === 'offline') { count.waiting++; this.perVisit[v.uuid] = this.t.no_network; this.say('warning', this.t.no_network); break; }
                await this.record(v, outcome);
                count[outcome.kind === 'accepted' ? 'accepted' : outcome.kind === 'refused' ? 'refused' : 'waiting']++;
            }
            this.visits = await queue.listVisits(this.account);
            if (!this.signedOut && !limited && this.note?.text !== this.t.no_network) {
                this.say(count.refused || count.waiting ? 'warning' : 'success', this.fmt(this.t.sent_summary, { sent: count.accepted, refused: count.refused, waiting: this.readyCount }));
            }
        } catch (_) {
            this.say('danger', this.t.server_error);
        } finally {
            this.busy = null;
        }
    },

    /** One visit → {kind: accepted|refused|waiting|offline|signin|csrf|form_changed, ...}. */
    async sendOne(v, csrf, fresh) {
        const def = fresh.forms?.[`${v.city}:${v.formUid}`];
        if (!def) return { kind: 'refused', result: { reason: 'form_missing', fields: {}, labels: {}, general: {} } };
        const form = ruleForm(def);
        const { a, r } = toIndexes(form, v.answers);
        const res = await api.sendVisit(this.locale, csrf, {
            uuid: v.uuid, forms_version: fresh.forms_version, project: Number(v.project), form: v.formUid, person: v.person === '' ? null : v.person,
            date: v.date, a, r, visitors: (v.visitors ?? []).filter((x) => x !== ''),
        });
        if (res.status === 0) return { kind: 'offline' };
        if (res.status === 401) return { kind: 'signin' };
        if (res.status === 419) return { kind: 'csrf' };
        if (res.status === 429) return { kind: 'ratelimit' };
        if (res.status !== 200 || !res.data?.result) return { kind: 'waiting', text: this.t.server_error };
        const result = res.data.result;
        if (result === 'accepted' || result === 'already_sent') return { kind: 'accepted', result: { result, submission_id: res.data.submission_id ?? null, url: res.data.url ?? null } };
        if (result === 'form_changed') return { kind: 'form_changed', result: { reason: 'form_changed', fields: {}, labels: {}, general: {} } };
        const mapped = result === 'refused' ? errorsToPaths(form, res.data.errors ?? {}) : { fields: {}, labels: {}, general: {} };
        return { kind: 'refused', result: { reason: result, ...mapped } };
    },

    async record(v, outcome) {
        const now = Date.now();
        if (outcome.kind === 'accepted') {
            await queue.setStatus(this.account, v.uuid, 'accepted', outcome.result, now);
            this.perVisit[v.uuid] = this.t.results?.[outcome.result.result] ?? '';
        } else if (outcome.kind === 'refused' || outcome.kind === 'form_changed') {
            await queue.setStatus(this.account, v.uuid, 'refused', outcome.result, now);
        } else {
            this.perVisit[v.uuid] = outcome.text ?? this.t.server_error;
        }
    },

    // ------------------------------------------------------------ install

    async install() {
        if (!this.prompt) return;
        const p = this.prompt;
        this.prompt = null;
        await p.prompt();
        await p.userChoice.catch(() => undefined);
    },
}));

window.Alpine = Alpine;
Alpine.start();
