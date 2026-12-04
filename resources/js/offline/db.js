/**
 * IndexedDB wrapper for the offline visits pack (database `mp-offline`).
 *
 * Every row is keyed by the account id, and every read goes through an account,
 * so one account never sees another account's rows on a shared phone.
 *
 * Stores:
 *  - meta      key [account, city]        pack header (downloadedAt, counts ...)
 *  - forms     key [account, key]         key = "city:uid"; index `city` [account, city]
 *  - projects  key [account, id]          indexes `city` [account, city], `number` [account, number]
 *  - cityData  key [account, city]        lookups needed by the form for that city
 *  - queue     key uuid                   visits written on the phone; index `account`
 *
 * Plain promise wrapper, no library. The IndexedDB factory is injectable (useFactory).
 */

export const DB_NAME = 'mp-offline';
export const DB_VERSION = 1;
/** Stores that make up a downloaded pack (everything except the visit queue). */
export const PACK_STORES = ['meta', 'forms', 'projects', 'cityData'];

let factory = null;
let opening = null;

/**
 * Use another IndexedDB factory (tests pass a fake). Closes any open connection.
 * @param {IDBFactory|null} f null returns to `globalThis.indexedDB`.
 */
export function useFactory(f) {
    closeDb();
    factory = f;
}

/** Close the cached connection (the next call reopens it). */
export function closeDb() {
    if (opening) {
        opening.then((db) => db.close()).catch(() => {});
    }
    opening = null;
}

/**
 * Promise for an IDBRequest.
 * @param {IDBRequest} request
 * @returns {Promise<any>}
 */
export function req(request) {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

function upgrade(db) {
    const have = (n) => db.objectStoreNames.contains(n);
    if (!have('meta')) {
        db.createObjectStore('meta', { keyPath: ['account', 'city'] }).createIndex('account', 'account');
    }
    if (!have('forms')) {
        const s = db.createObjectStore('forms', { keyPath: ['account', 'key'] });
        s.createIndex('account', 'account');
        s.createIndex('city', ['account', 'city']);
    }
    if (!have('projects')) {
        const s = db.createObjectStore('projects', { keyPath: ['account', 'id'] });
        s.createIndex('account', 'account');
        s.createIndex('city', ['account', 'city']);
        s.createIndex('number', ['account', 'number']);
    }
    if (!have('cityData')) {
        db.createObjectStore('cityData', { keyPath: ['account', 'city'] }).createIndex('account', 'account');
    }
    if (!have('queue')) {
        db.createObjectStore('queue', { keyPath: 'uuid' }).createIndex('account', 'account');
    }
}

/**
 * Open (once) and return the database connection.
 * @returns {Promise<IDBDatabase>}
 */
export function openDb() {
    if (!opening) {
        const f = factory || globalThis.indexedDB;
        opening = new Promise((resolve, reject) => {
            if (!f) {
                reject(new Error('IndexedDB is not available'));
                return;
            }
            const r = f.open(DB_NAME, DB_VERSION);
            r.onupgradeneeded = () => upgrade(r.result);
            r.onsuccess = () => {
                const conn = r.result;
                // Another tab upgrades the database: let go of this connection so it is not blocked; the next call reopens.
                conn.onversionchange = () => {
                    conn.close();
                    opening = null;
                };
                resolve(conn);
            };
            r.onerror = () => reject(r.error);
            r.onblocked = () => reject(new Error('IndexedDB is blocked by another open tab: close the other tabs of this site'));
        });
        opening.catch(() => {
            opening = null;
        });
    }
    return opening;
}

/**
 * Run `fn` inside one transaction and resolve with its result once the transaction completed.
 * Inside `fn` only await IndexedDB requests (via `req`), never other async work.
 * @param {string[]} names store names
 * @param {'readonly'|'readwrite'} mode
 * @param {(stores: Object<string, IDBObjectStore>) => Promise<any>} fn
 * @returns {Promise<any>}
 */
export async function withStores(names, mode, fn) {
    const db = await openDb();
    return new Promise((resolve, reject) => {
        const tx = db.transaction(names, mode);
        const stores = {};
        names.forEach((n) => {
            stores[n] = tx.objectStore(n);
        });
        let result;
        tx.oncomplete = () => resolve(result);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error || new Error('Transaction aborted'));
        Promise.resolve()
            .then(() => fn(stores))
            .then((v) => {
                result = v;
            })
            .catch((e) => {
                try {
                    tx.abort();
                } catch (_) {
                    /* already finished */
                }
                reject(e);
            });
    });
}

/** Ask the browser to keep the storage (call on download). Resolves false when unsupported. */
export async function requestPersistence() {
    try {
        return (await globalThis.navigator?.storage?.persist?.()) === true;
    } catch (_) {
        return false;
    }
}

/**
 * Save a downloaded city pack for an account, replacing that account+city's previous
 * meta, forms, projects and city data in one transaction. Other cities and accounts are untouched.
 * @param {string|number} account
 * @param {string|number} city
 * @param {{meta?: object, forms?: Array<{uid: string}>, projects?: Array<{id: string|number, number?: string, name?: string}>, cityData?: any}} pack
 * @param {number} now epoch ms, stored as meta.downloadedAt
 * @returns {Promise<object>} the stored meta row
 */
export function savePack(account, city, pack, now) {
    const meta = { ...(pack.meta || {}), account, city, downloadedAt: now };
    return withStores([...PACK_STORES, 'queue'], 'readwrite', async (s) => {
        // Projects that waiting visits (draft, ready, refused) of this account and city refer to stay, marked `stale`, even when the new pack dropped them.
        const waiting = (await req(s.queue.index('account').getAll(account)))
            .filter((v) => v.status !== 'accepted' && String(v.city) === String(city))
            .map((v) => String(v.project));
        const newIds = new Set((pack.projects || []).map((p) => String(p.id)));
        const keep = [];
        for (const row of await req(s.projects.index('city').getAll([account, city]))) {
            if (waiting.includes(String(row.id)) && !newIds.has(String(row.id))) keep.push({ ...row, stale: true });
        }
        const formKeys = await req(s.forms.index('city').getAllKeys([account, city]));
        for (const k of formKeys) {
            await req(s.forms.delete(k));
        }
        for (const k of await req(s.projects.index('city').getAllKeys([account, city]))) {
            await req(s.projects.delete(k));
        }
        await req(s.meta.put(meta));
        await req(s.cityData.put({ account, city, data: pack.cityData ?? null }));
        for (const f of pack.forms || []) {
            await req(s.forms.put({ ...f, account, city, key: `${city}:${f.uid}` }));
        }
        for (const p of pack.projects || []) {
            await req(s.projects.put({ ...p, account, city }));
        }
        for (const row of keep) {
            await req(s.projects.put(row));
        }
        return meta;
    });
}

/**
 * Pack headers of an account.
 * @param {string|number} account
 * @returns {Promise<object[]>} one meta row per downloaded city
 */
export function getMetas(account) {
    return withStores(['meta'], 'readonly', (s) => req(s.meta.index('account').getAll(account)));
}

/**
 * Pack header of one city, or null.
 * @param {string|number} account
 * @param {string|number} city
 * @returns {Promise<object|null>}
 */
export function getMeta(account, city) {
    return withStores(['meta'], 'readonly', async (s) => (await req(s.meta.get([account, city]))) ?? null);
}

/**
 * Forms of a city.
 * @param {string|number} account
 * @param {string|number} city
 * @returns {Promise<object[]>}
 */
export function getForms(account, city) {
    return withStores(['forms'], 'readonly', (s) => req(s.forms.index('city').getAll([account, city])));
}

/**
 * One form by uid, or null.
 * @param {string|number} account
 * @param {string|number} city
 * @param {string} uid
 * @returns {Promise<object|null>}
 */
export function getForm(account, city, uid) {
    return withStores(['forms'], 'readonly', async (s) => (await req(s.forms.get([account, `${city}:${uid}`]))) ?? null);
}

/**
 * Lookup data of a city, or null.
 * @param {string|number} account
 * @param {string|number} city
 * @returns {Promise<any|null>}
 */
export function getCityData(account, city) {
    return withStores(['cityData'], 'readonly', async (s) => (await req(s.cityData.get([account, city])))?.data ?? null);
}

/**
 * One project by id, or null.
 * @param {string|number} account
 * @param {string|number} id
 * @returns {Promise<object|null>}
 */
export function getProject(account, id) {
    return withStores(['projects'], 'readonly', async (s) => (await req(s.projects.get([account, id]))) ?? null);
}

/**
 * Search the account's projects (projects kept only for waiting visits, `stale`, are not offered): the query is a case-insensitive substring of the number or the name.
 * An empty query lists the first projects. Sorted by number.
 * @param {string|number} account
 * @param {string} query
 * @param {{city?: string|number, limit?: number}} [opts]
 * @returns {Promise<object[]>}
 */
export function searchProjects(account, query, opts = {}) {
    const q = String(query ?? '').trim().toLowerCase();
    const limit = opts.limit ?? 50;
    return withStores(['projects'], 'readonly', async (s) => {
        const rows =
            opts.city !== undefined && opts.city !== null
                ? await req(s.projects.index('city').getAll([account, opts.city]))
                : await req(s.projects.index('account').getAll(account));
        return rows
            .filter((p) => !p.stale && (!q || String(p.number ?? '').toLowerCase().includes(q) || String(p.name ?? '').toLowerCase().includes(q)))
            .sort((a, b) => String(a.number ?? '').localeCompare(String(b.number ?? ''), undefined, { numeric: true }))
            .slice(0, limit);
    });
}

/**
 * Delete the pack rows (meta, forms, projects, cityData) of an account, optionally one city only.
 * The visit queue is never touched here.
 * @param {string|number} account
 * @param {string|number} [city] all cities when omitted
 * @returns {Promise<void>}
 */
export function deletePackRows(account, city) {
    return withStores(PACK_STORES, 'readwrite', async (s) => {
        for (const name of PACK_STORES) {
            const keys =
                city === undefined
                    ? await req(s[name].index('account').getAllKeys(account))
                    : name === 'meta' || name === 'cityData'
                      ? [[account, city]]
                      : await req(s[name].index('city').getAllKeys([account, city]));
            for (const k of keys) {
                await req(s[name].delete(k));
            }
        }
    });
}

/**
 * Delete the pack rows of every account except `account` (`null` deletes every pack row). Never touches the queue.
 * @param {string|number} account
 * @returns {Promise<void>}
 */
export function deletePackRowsExcept(account) {
    return withStores(PACK_STORES, 'readwrite', async (s) => {
        for (const name of PACK_STORES) {
            const keys = await req(s[name].getAllKeys());
            for (const k of keys) {
                if (k[0] !== account) {
                    await req(s[name].delete(k));
                }
            }
        }
    });
}
