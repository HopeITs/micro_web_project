/**
 * Offline port of the Kobo XLSForm rule engine: KoboRules (test / term / shown) and the hidden-map, required and constraint logic of
 * KoboVisitService (hidden / hiddenPaths / applyRules / answers). Behaviour must stay identical to PHP; tests/js/rules.test.mjs checks
 * it against tests/Fixtures/kobo-rule-vectors.json (made by tools/kobo/export-rule-vectors.php).
 *
 * Expected `form` shape (the forms endpoint must deliver it):
 *   {
 *     uid?: string,
 *     fields: [{ index: number, path: string, group: string|null, role: string|null, kind?: string }],   // in form order
 *     groups: { [repeatGroupPath: string]: number },        // repeat group path -> group number g used in `r`
 *     rules:  { [path: string]: { required?: boolean, relevant?: string[], constraint?: string, message?: string } }  // = form-rules.json[uid]
 *   }
 * `kind` ("select_one", "select_multiple", "integer", "decimal", "geopoint", "text", ...) is the first word of the catalogue type;
 * it is only needed to clean select_multiple / number answers and to exempt geopoint from "required". A missing kind acts as text.
 * Answers: `a` = { [fieldIndex]: string | string[] } flat answers; `r` = { [g]: [ { [fieldIndex]: string | string[] } ] } repeat rows.
 */

/** Roles the page fills by itself (KoboAutofill::ROLES): never asked, never validated, but still reported by hidden(). */
export const ROLES = ['project', 'person', 'visitor'];

/** PHP trim() default character set. @param {string} s @returns {string} */
function phpTrim(s) {
    return s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
}

const ASCII_WS = '[ \\t\\n\\v\\f\\r]';
const OR_SPLIT = new RegExp(`${ASCII_WS}+or${ASCII_WS}+`);
const AND_SPLIT = new RegExp(`${ASCII_WS}+and${ASCII_WS}+`);
const WS_SPLIT = new RegExp(`${ASCII_WS}+`);
const SELECTED = /^selected\(\s*\$\{([^}]+)\}\s*,\s*'([^']*)'\s*\)$/u;
const COMPARE = /^\$\{([^}]+)\}\s*(!=|=)\s*(?:'([^']*)'|\$\{([^}]+)\})$/u;

/** One term of an expression; unsupported grammar returns true. */
function term(text, value) {
    let m = SELECTED.exec(text);
    if (m) {
        return phpTrim(value(m[1])).split(WS_SPLIT).filter((x) => x !== '').includes(m[2]);
    }
    m = COMPARE.exec(text);
    if (m) {
        const left = value(m[1]);
        const right = m[4] !== undefined && m[4] !== '' ? value(m[4]) : (m[3] ?? '');
        return m[2] === '=' ? left === right : left !== right;
    }
    return true;
}

/**
 * Evaluates a show-if / constraint expression (`or` of `and` of terms).
 * @param {string} expr expression with ${path} already resolved to field paths
 * @param {(path: string) => string} lookup current answer of a path ('' when unanswered or hidden)
 * @returns {boolean}
 */
export function test(expr, lookup) {
    const value = (p) => String(lookup(p) ?? '');
    for (const any of phpTrim(expr).split(OR_SPLIT)) {
        let all = true;
        for (const t of any.split(AND_SPLIT)) {
            if (!term(phpTrim(t), value)) {
                all = false;
                break;
            }
        }
        if (all) {
            return true;
        }
    }
    return false;
}

/**
 * Whether a question is shown: every `relevant` expression of its rule must hold.
 * @param {{relevant?: string[]}} rule
 * @param {(path: string) => string} lookup
 * @returns {boolean}
 */
export function shown(rule, lookup) {
    return (rule?.relevant ?? []).every((expr) => test(expr, lookup));
}

const ruleOf = (form, path) => form.rules?.[path] ?? {};

/** The answer text KoboVisitService::hidden() reads: arrays joined by a space, text trimmed. */
function textOf(v) {
    return Array.isArray(v) ? v.map(String).join(' ') : phpTrim(String(v ?? ''));
}

/** @returns {Set<string>} paths hidden by their show-if (a hidden question reads as unanswered for the ones after it) */
function hiddenPaths(form, fields, given, outer = {}) {
    const hid = new Set();
    for (const f of fields) {
        const lookup = (p) => (hid.has(p) ? '' : String(given[p] ?? outer[p] ?? ''));
        if (!shown(ruleOf(form, f.path), lookup)) {
            hid.add(f.path);
        }
    }
    return hid;
}

const groupList = (form) => Object.entries(form.groups ?? {}).sort((x, y) => x[1] - y[1]);
const inGroup = (form, group) => form.fields.filter((f) => f.group === group);
const byNumber = (x, y) => x - y;

/**
 * What the page hides right now, from its current answers (port of KoboVisitService::hidden()).
 * @param {object} form see the file header
 * @param {Object<number, string|string[]>} a flat answers by field index
 * @param {Object<number, Array<Object<number, string|string[]>>>} r repeat rows by group number
 * @returns {{flat: number[], rows: Object<number, Object<number, number[]>>, groups: number[]}} ascending field indexes; `groups` = repeat groups with nothing to ask
 */
export function hidden(form, a = {}, r = {}) {
    const flatFields = form.fields.filter((f) => f.group === null);
    const given = {};
    for (const f of flatFields) {
        given[f.path] = textOf(a[f.index]);
    }
    const byPath = {};
    for (const f of form.fields) {
        byPath[f.path] = f.index;
    }
    const hiddenFlat = hiddenPaths(form, flatFields, given);
    const out = { flat: [...hiddenFlat].map((p) => byPath[p]).sort(byNumber), rows: {}, groups: [] };
    const outer = {};
    for (const [p, v] of Object.entries(given)) {
        hiddenFlat.has(p) || (outer[p] = v);
    }
    for (const [group, g] of groupList(form)) {
        const groupFields = inGroup(form, group);
        if (hiddenPaths(form, groupFields, {}, outer).size === groupFields.length) {
            out.groups.push(g);
        }
        (r[g] ?? []).forEach((row, i) => {
            const values = {};
            for (const f of groupFields) {
                values[f.path] = textOf(row?.[f.index]);
            }
            const idx = [...hiddenPaths(form, groupFields, values, outer)].map((p) => byPath[p]).sort(byNumber);
            if (idx.length) {
                (out.rows[g] ??= {})[i] = idx;
            }
        });
    }
    out.groups.sort(byNumber);
    return out;
}

const ARABIC_DIGITS = { '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4', '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9', '٫': '.', ',': '', '٬': '' };

/** Port of KoboVisitService::clean() without the type validation: the trimmed answer or null when blank. */
function clean(field, value) {
    if (field.kind === 'select_multiple') {
        const codes = Array.isArray(value) ? value : phpTrim(String(value ?? '')).split(WS_SPLIT);
        const list = [...new Set(codes.map((c) => phpTrim(String(c ?? ''))).filter((c) => c !== ''))];
        return list.length ? list.join(' ') : null;
    }
    if (value === null || value === undefined || Array.isArray(value)) {
        return null;
    }
    let text = phpTrim(String(value));
    if (text === '') {
        return null;
    }
    if (field.kind === 'integer' || field.kind === 'decimal') {
        text = [...text].map((c) => ARABIC_DIGITS[c] ?? c).join('');
    }
    return text;
}

/** Port of applyRules(): pushes required / constraint errors, returns the answers that stay. */
function applyRules(form, fields, given, outer, key, errs) {
    const hid = hiddenPaths(form, fields, given, outer);
    const kept = {};
    for (const f of fields) {
        if (hid.has(f.path)) {
            continue;
        }
        const rule = ruleOf(form, f.path);
        const text = String(given[f.path] ?? '');
        if (text === '') {
            if (rule.required && f.kind !== 'geopoint') {
                errs.push({ key: key(f), reason: 'required' });
            }
            continue;
        }
        if (rule.constraint !== undefined && rule.constraint !== null) {
            const lookup = (p) => (hid.has(p) ? '' : String(given[p] ?? outer[p] ?? ''));
            if (!test(rule.constraint, lookup)) {
                errs.push({ key: key(f), reason: 'constraint', ...(rule.message ? { message: rule.message } : {}) });
            }
        }
        kept[f.path] = text;
    }
    return kept;
}

/**
 * All validation errors of the answers (port of KoboVisitService::answers(), required / constraint only), in the order PHP meets them.
 * Role fields (project / person / visitor) are not asked and never reported. A shown repeat group with no filled row needs its first row.
 * @param {object} form see the file header
 * @param {Object<number, string|string[]>} a
 * @param {Object<number, Array<Object<number, string|string[]>>>} r
 * @returns {Array<{key: string, reason: 'required'|'constraint'|'repeat_max', message?: string}>} key = "a.idx" or "r.g.row.idx" ("r" for repeat_max)
 */
export function errors(form, a = {}, r = {}) {
    const errs = [];
    const asked = (f) => !ROLES.includes(f.role);
    const flatFields = form.fields.filter((f) => f.group === null && asked(f));
    const given = {};
    for (const f of flatFields) {
        const v = clean(f, a[f.index]);
        v === null || (given[f.path] = v);
    }
    const out = applyRules(form, flatFields, given, {}, (f) => `a.${f.index}`, errs);
    for (const [group, g] of groupList(form)) {
        const groupFields = inGroup(form, group).filter(asked);
        let rows = 0;
        (r[g] ?? []).forEach((row, i) => {
            const values = {};
            for (const f of groupFields) {
                const v = clean(f, row?.[f.index]);
                v === null || (values[f.path] = v);
            }
            if (Object.keys(values).length) {
                rows++;
                applyRules(form, groupFields, values, out, (f) => `r.${g}.${i}.${f.index}`, errs);
            }
        });
        if (rows > 30) {
            errs.push({ key: 'r', reason: 'repeat_max' });
        }
        if (rows === 0) {
            applyRules(form, groupFields, {}, out, (f) => `r.${g}.0.${f.index}`, errs);
        }
    }
    return errs;
}

/**
 * The first validation error key, as the server would report it.
 * @param {object} form see the file header
 * @param {Object<number, string|string[]>} a
 * @param {Object<number, Array<Object<number, string|string[]>>>} r
 * @returns {string|null} "a.idx" | "r.g.row.idx" | null
 */
export function firstError(form, a = {}, r = {}) {
    return errors(form, a, r)[0]?.key ?? null;
}
