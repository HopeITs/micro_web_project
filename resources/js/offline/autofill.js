/**
 * Offline port of KoboAutofill::value() / fold(): the basic-information answers the project file already knows.
 * `known` = { donor, career, area, address, plate, car_type }, each a list of the file's value in its spellings (empty list = file holds none).
 */

/** Sources shown read-only; the others are only a starting value. */
const LOCKED = ['donor', 'career'];

const FOLD_MAP = { 'أ': 'ا', 'إ': 'ا', 'آ': 'ا', 'ة': 'ه', 'ى': 'ي' };

/**
 * Folds text for comparison: lower case, alef/ta-marbuta/alef-maqsura variants unified, everything but letters and digits removed.
 * @param {string} text
 * @returns {string}
 */
export function fold(text) {
    const s = String(text).toLowerCase().replace(/[أإآةى]/g, (c) => FOLD_MAP[c]);
    return s.replace(/[^\p{L}\p{N}]+/gu, '');
}

/**
 * The prefilled value of one question, or null.
 * @param {{kind: string, choices?: Array<{code: string, label: string}>}} field
 * @param {string[]} names the file's value, in its spellings
 * @param {boolean} locked read-only source (donor, career): an unmatched name is kept as given
 * @returns {string|null}
 */
export function value(field, names, locked) {
    if (!names || names.length === 0) {
        return null;
    }
    if (field.kind === 'select_one' && (field.choices ?? []).length) {
        const wanted = names.map(fold);
        for (const c of field.choices) {
            if (wanted.some((w) => w === fold(String(c.code)) || w === fold(String(c.label)))) {
                return String(c.code);
            }
        }
        return locked ? names[0] : null;
    }
    if (field.kind === 'integer' || field.kind === 'decimal') {
        return /^\d{1,15}$/.test(names[0]) ? names[0] : null;
    }
    return names[0];
}

/**
 * Prefilled answers for the flat questions that have an `auto` source (KoboAutofill::fill()).
 * @param {Array<{index: number, path: string, group: string|null, kind: string, choices?: Array, auto: string|null}>} fields
 * @param {Object<string, string[]>} known per source, the file's values
 * @param {Object<string, string>} [stored] a saved visit's answers by path; a read-only answer already saved stays as it was
 * @returns {Object<number, {value: string, text: string, locked: boolean}>} by field index
 */
export function fill(fields, known, stored = {}) {
    const out = {};
    for (const f of fields) {
        if (!f.auto || f.group !== null) {
            continue;
        }
        const locked = LOCKED.includes(f.auto);
        const prev = stored[f.path];
        const kept = locked && (typeof prev === 'string' || typeof prev === 'number') ? String(prev).trim() : '';
        const v = kept !== '' ? kept : value(f, known?.[f.auto] ?? [], locked);
        if (v === null) {
            continue;
        }
        const label = (f.choices ?? []).find((c) => String(c.code) === v)?.label;
        out[f.index] = { value: v, text: (f.kind === 'select_one' || f.kind === 'select_multiple') && label !== undefined ? String(label) : v, locked };
    }
    return out;
}
