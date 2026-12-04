/**
 * Waiting visits (the `queue` store) and pack expiry rules.
 *
 * Rules: unsent visits (draft, ready, refused) are never deleted by any automatic function.
 * An accepted visit drops its answers at once and leaves the list 24 hours later.
 * No function returns queue rows of another account. Time is always passed in (`now`, epoch ms).
 */
import { deletePackRows, deletePackRowsExcept, getMetas, req, withStores } from './db.js';

export const HOUR = 3600 * 1000;
export const DAY = 24 * HOUR;
/** After this age the pack opens no new visit. */
export const STALE_AFTER = 14 * DAY;
/** After this age the pack is deleted. */
export const EXPIRE_AFTER = 30 * DAY;
/** Accepted visits stay listed this long. */
export const ACCEPTED_KEEP = DAY;
export const STATUSES = ['draft', 'ready', 'refused', 'accepted'];

/**
 * A version 4 uuid: crypto.randomUUID when present (secure contexts, newer browsers), else getRandomValues (iOS Safari before 15.4).
 * @param {Crypto} [c]
 * @returns {string}
 */
export function newUuid(c = globalThis.crypto) {
    if (c && typeof c.randomUUID === 'function') return c.randomUUID();
    const b = new Uint8Array(16);
    if (c && typeof c.getRandomValues === 'function') c.getRandomValues(b);
    else for (let i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

const own = (row, account) => (row && row.account === account ? row : null);

/**
 * Add a new draft visit.
 * @param {string|number} account
 * @param {{project: string|number, city: string|number, formUid: string, projectNumber?: string, beneficiaryName?: string, answers?: object, person?: any, date?: string, visitors?: any}} fields
 * @param {number} now
 * @returns {Promise<object>} the stored row (with `uuid`)
 */
export function addVisit(account, fields, now) {
    const row = {
        answers: {},
        ...fields,
        uuid: fields.uuid || newUuid(),
        account,
        status: 'draft',
        result: null,
        createdAt: now,
        updatedAt: now,
    };
    return withStores(['queue'], 'readwrite', async (s) => {
        await req(s.queue.put(row));
        return row;
    });
}

/**
 * Update the fields of a visit of this account (not its uuid, account, status or result: use setStatus).
 * @param {string|number} account
 * @param {string} uuid
 * @param {object} patch
 * @param {number} now
 * @returns {Promise<object|null>} the new row, or null when it is not this account's visit or is already accepted
 */
export function updateVisit(account, uuid, patch, now) {
    return withStores(['queue'], 'readwrite', async (s) => {
        const row = own(await req(s.queue.get(uuid)), account);
        if (!row || row.status === 'accepted') return null;
        const { uuid: _u, account: _a, status: _s, result: _r, ...rest } = patch;
        const next = { ...row, ...rest, updatedAt: now };
        await req(s.queue.put(next));
        return next;
    });
}

/**
 * One visit of this account, or null.
 * @param {string|number} account
 * @param {string} uuid
 * @returns {Promise<object|null>}
 */
export function getVisit(account, uuid) {
    return withStores(['queue'], 'readonly', async (s) => own(await req(s.queue.get(uuid)), account));
}

/**
 * Visits of this account, oldest first.
 * @param {string|number} account
 * @returns {Promise<object[]>}
 */
export function listVisits(account) {
    return withStores(['queue'], 'readonly', async (s) =>
        (await req(s.queue.index('account').getAll(account))).sort((a, b) => a.createdAt - b.createdAt),
    );
}

/**
 * Set the status of a visit. `accepted` removes its answers at once and stamps `acceptedAt`.
 * @param {string|number} account
 * @param {string} uuid
 * @param {'draft'|'ready'|'refused'|'accepted'} status
 * @param {any} [result] server result or refusal reason
 * @param {number} now
 * @returns {Promise<object|null>} the new row, or null when it is not this account's visit or is already accepted
 */
export function setStatus(account, uuid, status, result, now) {
    if (!STATUSES.includes(status)) {
        return Promise.reject(new Error(`Unknown status: ${status}`));
    }
    return withStores(['queue'], 'readwrite', async (s) => {
        const row = own(await req(s.queue.get(uuid)), account);
        if (!row || row.status === 'accepted') return null;
        const next = { ...row, status, result: result ?? null, updatedAt: now };
        if (status === 'accepted') {
            next.answers = null;
            next.acceptedAt = now;
        }
        await req(s.queue.put(next));
        return next;
    });
}

/**
 * Delete a visit of this account (an explicit user action).
 * @param {string|number} account
 * @param {string} uuid
 * @returns {Promise<boolean>} true when something was deleted
 */
export function discardVisit(account, uuid) {
    return withStores(['queue'], 'readwrite', async (s) => {
        if (!own(await req(s.queue.get(uuid)), account)) return false;
        await req(s.queue.delete(uuid));
        return true;
    });
}

/**
 * Number of visits not yet accepted (draft, ready, refused) for this account.
 * @param {string|number} account
 * @returns {Promise<number>}
 */
export async function waitingCount(account) {
    return (await listVisits(account)).filter((v) => v.status !== 'accepted').length;
}

/**
 * State of a pack by age.
 * @param {{downloadedAt: number}|null|undefined} meta
 * @param {number} now
 * @returns {'none'|'fresh'|'stale'|'expired'} none = no pack; stale = older than 14 days (no new visits); expired = older than 30 days (delete)
 */
export function packState(meta, now) {
    if (!meta || typeof meta.downloadedAt !== 'number') return 'none';
    const age = now - meta.downloadedAt;
    if (age > EXPIRE_AFTER) return 'expired';
    if (age > STALE_AFTER) return 'stale';
    return 'fresh';
}

/**
 * Automatic clean-up for one account: deletes expired city packs and accepted visits older than 24 h.
 * Unsent visits are never deleted.
 * @param {string|number} account
 * @param {number} now
 * @returns {Promise<{packs: Array<string|number>, visits: number}>} cities deleted and visits purged
 */
export async function purgeExpired(account, now) {
    const packs = [];
    for (const meta of await getMetas(account)) {
        if (packState(meta, now) === 'expired') {
            await deletePackRows(account, meta.city);
            packs.push(meta.city);
        }
    }
    const visits = await withStores(['queue'], 'readwrite', async (s) => {
        let n = 0;
        for (const v of await req(s.queue.index('account').getAll(account))) {
            if (v.status === 'accepted' && now - (v.acceptedAt ?? 0) >= ACCEPTED_KEEP) {
                await req(s.queue.delete(v.uuid));
                n++;
            }
        }
        return n;
    });
    return { packs, visits };
}

/**
 * Delete this account's whole downloaded pack (all cities). The queue is kept.
 * @param {string|number} account
 * @returns {Promise<void>}
 */
export function wipePack(account) {
    return deletePackRows(account);
}

/**
 * On boot: delete the packs of other accounts (`null`: every pack, when nobody is signed in). Their queue rows stay (and stay invisible to this account).
 * @param {string|number} account the signed-in account
 * @returns {Promise<void>}
 */
export function forgetOtherPacks(account) {
    return deletePackRowsExcept(account);
}

/**
 * Remove this account's `kobo-draft:{account}:*` keys from localStorage.
 * @param {string|number} account
 * @param {Storage} [storage]
 * @returns {number} keys removed
 */
export function wipeDrafts(account, storage = globalThis.localStorage) {
    const prefix = `kobo-draft:${account}:`;
    const keys = [];
    for (let i = 0; i < storage.length; i++) {
        const k = storage.key(i);
        if (k && k.startsWith(prefix)) keys.push(k);
    }
    keys.forEach((k) => storage.removeItem(k));
    return keys.length;
}
