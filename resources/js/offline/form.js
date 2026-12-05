/**
 * X10 T6 — one Kobo visit form filled on the phone without a connection: the offline twin of KoboVisitForm + kobo-field.blade.php.
 * Answers live by field index while the form is open (`a`, `r`, as rules.js and the server use them) and are stored by field path
 * (answers.js). Show-if, required and constraint messages come from rules.js on the device; the server decides when the visit is sent.
 */
import { hidden, errors, ROLES } from './rules.js';
import { fill } from './autofill.js';
import { ruleForm, toPaths, toIndexes, fieldKey } from './answers.js';
import { usedNumber, detailProblems, MAX_VISITORS } from './choose.js';

export const MAX_ROWS = 30;

const freeze = (o) => {
    if (o && typeof o === 'object' && !Object.isFrozen(o)) {
        Object.freeze(o);
        Object.values(o).forEach(freeze);
    }
    return o;
};

/**
 * The form the rules run on: flat questions the project file answers read-only (donor, career) are left out, as the server does
 * (KoboVisitService::answers(), `$asked`): they are not asked, not required, not checked, and they read as unanswered in other
 * questions' show-if rules. The server fills their stored value itself from the project file, so the phone never sends them.
 * @param {{fields: object[]}} form
 * @param {Object<number, {locked: boolean}>} auto
 */
export function askedForm(form, auto) {
    return { ...form, fields: form.fields.filter((f) => !(f.group === null && auto?.[f.index]?.locked)) };
}

/** Questions grouped by section, a repeat group as one item where its first question stands. Role questions are not asked. */
function layout(form) {
    const sections = [];
    const seen = new Set();
    let current = null;
    for (const f of form.fields) {
        if (ROLES.includes(f.role)) continue;
        if (f.group !== null && seen.has(f.group)) continue;
        const title = String(f.section ?? '');
        if (!current || current.title !== title) {
            current = { key: `s${sections.length}`, title, items: [] };
            sections.push(current);
        }
        if (f.group === null) {
            current.items.push({ key: `f${f.index}`, field: f, group: null });
        } else {
            seen.add(f.group);
            current.items.push({ key: `g${form.groups[f.group]}`, field: null, group: form.groups[f.group], fields: form.fields.filter((x) => x.group === f.group && !ROLES.includes(x.role)) });
        }
    }
    return sections;
}

/** How a question is drawn: select | radio (likert) | checks | number | date | geopoint | textarea | text (+ digits). */
function control(form, f) {
    const rule = form.rules?.[f.path] ?? {};
    const appearance = String(rule.appearance ?? '');
    const hasChoices = (f.choices ?? []).length > 0;
    if (f.kind === 'select_multiple') return 'checks';
    if (f.kind === 'select_one' && hasChoices) return appearance.includes('likert') ? 'radio' : 'select';
    if (f.kind === 'integer' || f.kind === 'decimal') return 'number';
    if (f.kind === 'date') return 'date';
    if (f.kind === 'geopoint') return 'geopoint';
    if (f.kind === 'text' && appearance.includes('multiline')) return 'textarea';
    return appearance.includes('numbers') ? 'digits' : 'text';
}

/**
 * A new editor.
 * @param {{def: object, project: object, cityData: object|null, visit?: object|null, today: string, t: object}} o
 *   def = stored form definition (OfflinePack::forms() row), project = pack project, visit = waiting-list row when editing
 */
export function createEditor({ def, project, cityData, visit = null, today, t }) {
    // The page hands over Alpine's reactive proxies; freezing through a proxy breaks its `get` invariant, so work on plain copies.
    const plain = (o) => (o == null ? o : JSON.parse(JSON.stringify(o)));
    def = plain(def);
    project = plain(project);
    cityData = plain(cityData);
    visit = plain(visit);
    const form = freeze(ruleForm(def));
    const controls = {};
    form.fields.forEach((f) => { controls[f.index] = control(form, f); });
    const auto = fill(form.fields, project.known ?? {}, {});
    const asked = askedForm(form, auto);
    const multi = form.fields.filter((f) => f.kind === 'select_multiple');

    const blankRow = (g) => {
        const row = {};
        multi.forEach((f) => { if (f.group !== null && form.groups[f.group] === g) row[f.index] = []; });
        return row;
    };

    let a = {};
    let r = {};
    if (visit) {
        ({ a, r } = toIndexes(form, visit.answers));
    } else {
        for (const [index, x] of Object.entries(auto)) {
            if (!x.locked) a[index] = x.value;
        }
    }
    multi.forEach((f) => {
        if (f.group === null) {
            a[f.index] = Array.isArray(a[f.index]) ? a[f.index] : [];
        } else {
            (r[form.groups[f.group]] ?? []).forEach((row) => { row[f.index] = Array.isArray(row[f.index]) ? row[f.index] : []; });
        }
    });
    const people = project.people ?? [];
    const visitors = [...(visit?.visitors ?? [])].map((v) => String(v ?? ''));
    while (visitors.length < MAX_VISITORS) visitors.push('');

    return {
        def: freeze({ uid: def.uid, name: def.name, type: def.type, category: def.category, fixed_stage: def.fixed_stage ?? null, spec: def.spec }),
        form,
        sections: freeze(layout(form)),
        controls: freeze(controls),
        auto: freeze(auto),
        project: freeze({ ...project }),
        visitorOptions: freeze([...(cityData?.visitors ?? [])]),
        people: freeze([...people]),
        today,
        uuid: visit?.uuid ?? null,
        a,
        r,
        person: String(visit?.person ?? people[0]?.id ?? ''),
        date: String(visit?.date ?? today),
        visitors: visitors.slice(0, MAX_VISITORS),
        tried: false,
        hid: { flat: [], rows: {}, groups: [] },
        errs: {},
        used: null,
        numHint: {},
        locating: null,
        locateFailed: null,
        server: freeze({ ...(visit?.status === 'refused' ? visit.result?.fields ?? {} : {}) }),
        serverGeneral: freeze(Object.values(visit?.status === 'refused' ? visit.result?.general ?? {} : {})),

        get opening() { return this.def.type === 'opening'; },

        /** Recompute what is hidden, the rule errors and the warning; a shown repeat group always has its first row. */
        refresh() {
            const hid = hidden(asked, this.a, this.r);
            for (const g of Object.values(this.form.groups)) {
                if (!hid.groups.includes(g) && !(this.r[g]?.length > 0)) {
                    this.r[g] = [blankRow(g)];
                }
            }
            this.hid = hid;
            const errs = {};
            errors(asked, this.a, this.r).forEach((e) => { errs[e.key] ??= e; });
            this.errs = errs;
            this.used = usedNumber(this.def, this.project, this.person, this.a);
        },

        isHidden(f) { return this.hid.flat.includes(f.index); },
        sectionShown(sec) { return sec.items.some((it) => (it.group === null ? !this.isHidden(it.field) : !this.groupHidden(it.group))); },
        groupHidden(g) { return this.hid.groups.includes(g); },
        rowHidden(g, i, f) { return (this.hid.rows[g]?.[i] ?? []).includes(f.index); },
        rows(g) { return this.r[g] ?? []; },
        key(g, i, f) { return g === null ? `a.${f.index}` : `r.${g}.${i}.${f.index}`; },
        id(g, i, f) { return g === null ? `k-a-${f.index}` : `k-r-${g}-${i}-${f.index}`; },
        rule(f) { return this.form.rules?.[f.path] ?? {}; },
        required(f) { return Boolean(this.rule(f).required) && f.kind !== 'geopoint'; },
        lockedAuto(f) { return this.auto[f.index]?.locked ? this.auto[f.index] : null; },
        prefilled(f) { return this.auto[f.index] && !this.auto[f.index].locked; },

        get(g, i, f) {
            const v = g === null ? this.a[f.index] : this.r[g]?.[i]?.[f.index];
            return v ?? (f.kind === 'select_multiple' ? [] : '');
        },
        set(g, i, f, value) {
            if (g === null) this.a[f.index] = value;
            else if (this.r[g]?.[i]) this.r[g][i][f.index] = value;
        },
        has(g, i, f, code) {
            const v = this.get(g, i, f);
            return Array.isArray(v) && v.includes(String(code));
        },
        toggle(g, i, f, code, on) {
            const list = [...this.get(g, i, f)].map(String).filter((c) => c !== String(code));
            if (on) list.push(String(code));
            this.set(g, i, f, list);
        },
        /** Number questions take digits only, as in Kobo (Arabic digits too). */
        setNumber(event, g, i, f) {
            const input = event.target;
            const refused = f.kind === 'integer' ? /[^0-9٠-٩-]/g : /[^0-9٠-٩.٫-]/g;
            const cleaned = input.value.replace(refused, '');
            this.numHint[this.key(g, i, f)] = cleaned !== input.value;
            if (cleaned !== input.value) input.value = cleaned;
            this.set(g, i, f, cleaned);
        },
        locate(g, i, f) {
            const k = this.key(g, i, f);
            this.locateFailed = null;
            if (!navigator.geolocation) {
                this.locateFailed = k;
                return;
            }
            this.locating = k;
            navigator.geolocation.getCurrentPosition((p) => {
                this.set(g, i, f, `${p.coords.latitude.toFixed(6)} ${p.coords.longitude.toFixed(6)}`);
                this.locating = null;
            }, () => {
                this.locateFailed = k;
                this.locating = null;
            }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 });
        },
        addRow(g) {
            if (this.rows(g).length < MAX_ROWS) this.r[g] = [...this.rows(g), blankRow(g)];
        },
        removeRow(g, i) {
            this.r[g] = this.rows(g).filter((_, n) => n !== i);
        },

        /** The message under a question: a broken constraint at once, a missing answer after the first save, else the server's reason. */
        msg(g, i, f) {
            const e = this.errs[this.key(g, i, f)];
            if (e && e.reason === 'constraint') return e.message || t.constraint;
            if (e && e.reason === 'required' && this.tried) return t.required;
            return this.server[fieldKey(f.path, g === null ? null : i)] ?? '';
        },

        /** Everything that keeps the visit from being ready, in words: [{label, message, id}]; id = the page element to jump to. */
        problems() {
            const out = [];
            const byIndex = new Map(this.form.fields.map((f) => [String(f.index), f]));
            for (const e of Object.values(this.errs)) {
                const m = /(\d+)$/.exec(e.key);
                const f = e.key === 'r' ? null : byIndex.get(m?.[1]);
                const message = e.reason === 'repeat_max' ? t.repeat_max : e.reason === 'constraint' ? (e.message || t.constraint) : t.required;
                const row = /^r\.(.+)\.(\d+)\.\d+$/.exec(e.key);
                out.push({ label: f ? String(f.label ?? f.path) : '', message, id: f ? (row ? this.id(row[1], Number(row[2]), f) : this.id(null, null, f)) : null });
            }
            const where = { date: 'ov-date', person: 'ov-person', visitors: 'ov-visitor-0', visitors_twice: 'ov-visitor-0' };
            for (const p of detailProblems(this, this.def, this.project, this.today)) {
                out.push({ label: t['detail_' + p] ?? p, message: t['problem_' + p] ?? '', id: where[p] ?? null });
            }
            if (this.used !== null) out.push({ label: '', message: String(t.number_used ?? '').replace(':number', this.used), id: this.def.type === 'final' || this.def.fixed_stage !== null ? 'ov-person' : (() => { const s = this.form.fields.find((x) => x.role === 'stage'); return s ? this.id(null, null, s) : 'ov-person'; })() });
            return out;
        },

        /** What the waiting list stores (plain values, answers by path). */
        snapshot() {
            return {
                answers: toPaths(this.form, this.a, this.r),
                person: String(this.person ?? ''),
                date: String(this.date ?? ''),
                visitors: this.visitors.map((v) => String(v ?? '')),
            };
        },
    };
}
