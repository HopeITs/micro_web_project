/**
 * X10 T6 — the waiting list keeps a visit's answers by field PATH, so a later change of the form catalogue cannot file an answer under
 * another question. The page and the server work by field INDEX (`a` = {index: value}, `r` = {g: [{index: value}]}, see rules.js).
 * This module converts both ways against a form definition, and maps the server's refusal keys back to paths. Pure: no DOM, no storage.
 *
 * Stored shape: `{ a: { [path]: value }, r: { [repeatGroupPath]: [ { [path]: value } ] } }`; value = string or list of codes.
 */

/**
 * The rules.js form object from a stored / downloaded definition (OfflinePack::forms(): {uid, spec: {fields, groups}, rules}).
 * @param {{uid: string, spec: {fields: object[], groups: Object<string, number>}, rules?: object}} def
 * @returns {{uid: string, fields: object[], groups: Object<string, number>, rules: object}}
 */
export function ruleForm(def) {
    return { uid: def.uid, fields: def.spec?.fields ?? [], groups: def.spec?.groups ?? {}, rules: def.rules ?? {} };
}

/** A plain copy of one answer (lists of codes stay lists; Alpine proxies become plain values). */
function plain(v) {
    if (Array.isArray(v)) return v.map((x) => String(x));
    if (v === null || v === undefined) return '';
    return String(v);
}

const blank = (v) => v === '' || (Array.isArray(v) && v.length === 0);

/**
 * Index-keyed answers → path-keyed answers for storing. Blank answers are left out.
 * @param {{fields: object[], groups: Object<string, number>}} form
 * @param {Object<number, any>} a
 * @param {Object<number, Array<Object<number, any>>>} r
 * @returns {{a: Object<string, any>, r: Object<string, Array<Object<string, any>>>}}
 */
export function toPaths(form, a = {}, r = {}) {
    const out = { a: {}, r: {} };
    for (const f of form.fields) {
        if (f.group !== null) continue;
        const v = plain(a?.[f.index]);
        if (!blank(v)) out.a[f.path] = v;
    }
    for (const [group, g] of Object.entries(form.groups ?? {})) {
        const fields = form.fields.filter((f) => f.group === group);
        const rows = (r?.[g] ?? []).map((row) => {
            const o = {};
            for (const f of fields) {
                const v = plain(row?.[f.index]);
                if (!blank(v)) o[f.path] = v;
            }
            return o;
        });
        if (rows.length) out.r[group] = rows;
    }
    return out;
}

/**
 * Path-keyed answers → index-keyed `a` / `r` against a (possibly newer) form. Answers whose path or repeat group is no longer in the
 * form are reported in `dropped` and not sent.
 * @param {{fields: object[], groups: Object<string, number>}} form
 * @param {{a?: object, r?: object}|null} answers
 * @returns {{a: Object<number, any>, r: Object<number, Array<Object<number, any>>>, dropped: string[]}}
 */
export function toIndexes(form, answers) {
    const byPath = new Map(form.fields.map((f) => [f.path, f]));
    const out = { a: {}, r: {}, dropped: [] };
    for (const [path, v] of Object.entries(answers?.a ?? {})) {
        const f = byPath.get(path);
        if (f && f.group === null) out.a[f.index] = plain(v);
        else out.dropped.push(path);
    }
    for (const [group, rows] of Object.entries(answers?.r ?? {})) {
        const g = form.groups?.[group];
        if (g === undefined) {
            out.dropped.push(group);
            continue;
        }
        out.r[g] = (rows ?? []).map((row) => {
            const o = {};
            for (const [path, v] of Object.entries(row ?? {})) {
                const f = byPath.get(path);
                if (f && f.group === group) o[f.index] = plain(v);
                else out.dropped.includes(path) || out.dropped.push(path);
            }
            return o;
        });
    }
    return out;
}

/**
 * The key of one question on the page by path: `path` for a flat question, `path#row` inside a repeat group.
 * @param {string} path
 * @param {number|null} [row]
 * @returns {string}
 */
export function fieldKey(path, row = null) {
    return row === null || row === undefined ? path : `${path}#${row}`;
}

/**
 * The server's refusal `{key: message}` (keys `a.N`, `r.g.i.N`, or `visit`, `form`, `person`, `visitors`, `date`, `r` ...) → messages
 * by path key (kept with the visit, so they still point at the right question after the form changes) and the other messages.
 * @param {{fields: object[], groups: Object<string, number>}} form the definition the visit was sent against
 * @param {Object<string, string>|null} errors
 * @returns {{fields: Object<string, string>, labels: Object<string, string>, general: Object<string, string>}}
 */
export function errorsToPaths(form, errors) {
    const byIndex = new Map(form.fields.map((f) => [String(f.index), f]));
    const out = { fields: {}, labels: {}, general: {} };
    for (const [key, message] of Object.entries(errors ?? {})) {
        let m = /^a\.(\d+)$/.exec(key);
        let f = m ? byIndex.get(m[1]) : null;
        let row = null;
        if (!m) {
            m = /^r\.(\d+)\.(\d+)\.(\d+)$/.exec(key);
            if (m) {
                f = byIndex.get(m[3]);
                row = Number(m[2]);
            }
        }
        if (f) {
            const k = fieldKey(f.path, row);
            out.fields[k] = String(message);
            out.labels[k] = String(f.label ?? f.path);
        } else {
            out.general[key] = String(message);
        }
    }
    return out;
}
