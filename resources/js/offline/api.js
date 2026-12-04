/**
 * X10 T6 — the requests of the offline page (routes in routes/web.php, OfflineVisitController). Every call resolves, never throws:
 * `{status, data}` with status 0 when there is no network (or the request timed out). Same-origin cookies; JSON only; never cached.
 */

const TIMEOUT = 20000;

async function call(url, options = {}, timeout = TIMEOUT) {
    const ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    const timer = ctrl ? setTimeout(() => ctrl.abort(), timeout) : null;
    try {
        const res = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
            ...options,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(options.headers ?? {}) },
            signal: ctrl?.signal,
        });
        // A redirect (to the sign-in page) means the session ended.
        if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400 && res.status !== 304)) return { status: 401, data: null };
        let data = null;
        if ((res.headers.get('Content-Type') ?? '').includes('json')) {
            try { data = await res.json(); } catch (_) { data = null; }
        }
        return { status: res.status, data, etag: res.headers.get('ETag') };
    } catch (_) {
        return { status: 0, data: null };
    } finally {
        if (timer) clearTimeout(timer);
    }
}

/** GET /{locale}/offline/session → 200 {account, csrf, cities, forms_version} or 401. */
export const session = (locale, timeout) => call(`/${locale}/offline/session`, {}, timeout);

/** GET /{locale}/offline/forms → 200 {forms_version, forms: {"city:uid": def}}. */
export const forms = (locale) => call(`/${locale}/offline/forms`);

/** GET /{locale}/offline/pack/{city} → 200 {city, today, visitors, projects}. */
export const pack = (locale, city) => call(`/${locale}/offline/pack/${encodeURIComponent(city)}`);

/**
 * POST /{locale}/offline/visits, one visit. 200 {result, submission_id?, url?, errors?}; 401 = sign in; 419 = new token needed.
 * @param {string} locale
 * @param {string} csrf
 * @param {{uuid: string, forms_version: string, project: number, form: string, person: any, date: string, a: object, r: object, visitors: any[]}} body
 */
export const sendVisit = (locale, csrf, body) => call(`/${locale}/offline/visits`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
    body: JSON.stringify(body),
});
