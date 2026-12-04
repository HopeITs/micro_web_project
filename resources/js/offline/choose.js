/**
 * X10 T6 — pure choices of the offline visit page: which forms a project may get (KoboVisitService::forms() and the city flags of the
 * pack), the "number already used" warning (KoboVisitService::warning() without the production-stage case, which the server decides),
 * the checks of the visit details (date, person, visitors) and the order of sending. Advisory only: the server decides.
 */

const TYPE_ORDER = { opening: 0, monitoring: 1, final: 2 };
export const MAX_VISITORS = 4;
const PRODUCTION = ['agriculture', 'livestock'];

/**
 * The forms a project may get offline, best first; an opening form whose opening visit is already recorded is `taken` (shown, not
 * chosen). Vehicle forms go to vehicle projects only; opening forms need the city's `opening` flag, the others its `monitoring` flag.
 * @param {Array<{uid: string, name: string, type: string, category: string}>} forms the city's downloaded forms
 * @param {{vehicle: boolean, category: string, opened?: string[]}} project
 * @param {{opening?: boolean, monitoring?: boolean}} city pack flags
 * @returns {Array<{uid: string, name: string, type: string, category: string, taken: boolean, suggested: boolean}>}
 */
export function offeredForms(forms, project, city) {
    const opened = project.opened ?? [];
    return forms
        .filter((f) => (f.category === 'vehicle') === Boolean(project.vehicle))
        .filter((f) => (f.type === 'opening' ? city?.opening : city?.monitoring))
        .map((f) => ({
            uid: f.uid, name: f.name, type: f.type, category: f.category,
            taken: f.type === 'opening' && opened.includes(f.category === 'vehicle' ? 'V-op' : 'O-op'),
            suggested: f.category === project.category,
        }))
        .sort((x, y) => (x.taken - y.taken) || ((x.suggested ? 0 : 1) - (y.suggested ? 0 : 1))
            || ((TYPE_ORDER[x.type] ?? 3) - (TYPE_ORDER[y.type] ?? 3)) || String(x.name).localeCompare(String(y.name)));
}

/** "M2" or "M&E_2" → 2, else null (KoboVisitService::stageNumber()). @param {any} value @returns {number|null} */
export function stageNumber(value) {
    const m = /^(?:M|M&E_)([1-4])$/.exec(String(value ?? '').trim().toUpperCase());
    return m ? Number(m[1]) : null;
}

/**
 * The visit number already recorded for this person (so the visit would be refused), or null.
 * @param {{type: string, category: string, fixed_stage?: number|null, spec?: {fields: object[]}}} def
 * @param {{used?: Array<{person: number, kind: string, number: string}>}} project
 * @param {number|string} person
 * @param {Object<number, any>} a current flat answers by index (the stage question)
 * @returns {number|null}
 */
export function usedNumber(def, project, person, a = {}) {
    if (def.type === 'opening' || !person) return null;
    let stage;
    if (def.type === 'final') stage = 4;
    else if (PRODUCTION.includes(def.category)) return null;
    else if (def.fixed_stage !== null && def.fixed_stage !== undefined) stage = Number(def.fixed_stage);
    else {
        const field = (def.spec?.fields ?? []).find((f) => f.role === 'stage');
        stage = field ? stageNumber(a?.[field.index]) : null;
    }
    if (stage === null) return null;
    const kind = def.category === 'vehicle' ? 'v' : 'o';
    return (project.used ?? []).some((u) => String(u.person) === String(person) && u.kind === kind && String(u.number) === String(stage)) ? stage : null;
}

/**
 * The device's date as yyyy-mm-dd (local time).
 * @param {Date} [d]
 * @returns {string}
 */
export function localDate(d = new Date()) {
    const p = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

/**
 * What is wrong with the visit details: `date` (missing, after today or before the loan date), `person` (a monitoring or final visit
 * without one), `visitors` (none chosen) and `visitors_twice` (one chosen twice).
 * @param {{date?: string, person?: any, visitors?: any[]}} visit
 * @param {{type: string}} def
 * @param {{loan_date?: string|null}} project
 * @param {string} today yyyy-mm-dd
 * @returns {string[]}
 */
export function detailProblems(visit, def, project, today) {
    const out = [];
    const date = String(visit.date ?? '');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || date > today || (project.loan_date && date < project.loan_date)) out.push('date');
    if (def.type !== 'opening' && !visit.person) out.push('person');
    const chosen = (visit.visitors ?? []).map((v) => String(v ?? '')).filter((v) => v !== '');
    if (chosen.length === 0) out.push('visitors');
    if (new Set(chosen).size !== chosen.length) out.push('visitors_twice');
    return out;
}

/**
 * The visits to send now: the `ready` ones, per project in visit-date order (then the order they were written).
 * @param {Array<{status: string, project: any, date?: string, createdAt?: number}>} visits
 * @returns {object[]}
 */
export function sendOrder(visits) {
    return visits
        .filter((v) => v.status === 'ready')
        .sort((x, y) => String(x.project).localeCompare(String(y.project), undefined, { numeric: true })
            || String(x.date ?? '').localeCompare(String(y.date ?? '')) || (x.createdAt ?? 0) - (y.createdAt ?? 0));
}
