import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { FakeIDBFactory } from './fake-idb.mjs';
import * as db from '../../resources/js/offline/db.js';
import * as q from '../../resources/js/offline/queue.js';

const DAY = 24 * 3600 * 1000;
const T0 = Date.UTC(2026, 11, 1);

const pack = (tag, base = 0) => ({
    meta: { projectCount: 2 },
    forms: [{ uid: 'f1', title: `form ${tag}` }, { uid: 'f2', title: 'other' }],
    projects: [
        { id: base + 1, number: 'ALP-001', name: `Alpha ${tag}` },
        { id: base + 2, number: 'ALP-010', name: 'Beta school' },
    ],
    cityData: { lookups: [tag] },
});

const visit = (over = {}) => ({ project: 1, city: 'alp', formUid: 'f1', projectNumber: 'ALP-001', beneficiaryName: 'X', answers: { a: 1 }, ...over });

beforeEach(() => {
    db.useFactory(new FakeIDBFactory());
});

test('account separation: packs and queue', async () => {
    await db.savePack('a1', 'alp', pack('one'), T0);
    await db.savePack('a2', 'alp', pack('two'), T0);
    assert.equal((await db.getForms('a1', 'alp'))[0].title, 'form one');
    assert.equal((await db.getForms('a2', 'alp'))[0].title, 'form two');
    assert.equal((await db.getProject('a1', 1)).name, 'Alpha one');
    assert.equal(await db.getProject('a3', 1), null);
    assert.deepEqual(await db.getCityData('a2', 'alp'), { lookups: ['two'] });
    assert.equal((await db.searchProjects('a3', 'alp')).length, 0);

    const v = await q.addVisit('a1', visit(), T0);
    assert.equal((await q.listVisits('a2')).length, 0);
    assert.equal(await q.getVisit('a2', v.uuid), null);
    assert.equal(await q.updateVisit('a2', v.uuid, { date: 'x' }, T0), null);
    assert.equal(await q.setStatus('a2', v.uuid, 'ready', null, T0), null);
    assert.equal(await q.discardVisit('a2', v.uuid), false);
    assert.equal(await q.waitingCount('a2'), 0);
    assert.equal(await q.waitingCount('a1'), 1);
});

test('search by number or name, optional city', async () => {
    await db.savePack('a1', 'alp', pack('one'), T0);
    await db.savePack('a1', 'dam', { projects: [{ id: 9, number: 'DAM-001', name: 'Alpha camp' }] }, T0);
    assert.deepEqual((await db.searchProjects('a1', 'alp-0')).map((p) => p.id), [1, 2]);
    assert.deepEqual((await db.searchProjects('a1', 'ALPHA')).map((p) => p.id).sort(), [1, 9]);
    assert.deepEqual((await db.searchProjects('a1', 'alpha', { city: 'dam' })).map((p) => p.id), [9]);
    assert.equal((await db.searchProjects('a1', '', { limit: 2 })).length, 2);
    assert.equal((await db.getForm('a1', 'alp', 'f2')).title, 'other');
    assert.equal((await db.getMetas('a1')).length, 2);
});

test('pack replace swaps one account+city in one go', async () => {
    await db.savePack('a1', 'alp', pack('old'), T0);
    await db.savePack('a1', 'dam', pack('dam', 100), T0);
    await db.savePack('a2', 'alp', pack('other'), T0);
    await db.savePack('a1', 'alp', { forms: [{ uid: 'f3', title: 'new' }], projects: [{ id: 5, number: 'ALP-050', name: 'New' }] }, T0 + DAY);
    assert.deepEqual((await db.getForms('a1', 'alp')).map((f) => f.uid), ['f3']);
    assert.equal(await db.getProject('a1', 1), null);
    assert.equal((await db.getProject('a1', 5)).name, 'New');
    assert.equal((await db.getMeta('a1', 'alp')).downloadedAt, T0 + DAY);
    assert.equal(await db.getCityData('a1', 'alp'), null);
    assert.equal((await db.getForms('a1', 'dam')).length, 2);
    assert.equal((await db.getForms('a2', 'alp')).length, 2);
});

test('packState 14 / 30 day boundaries', () => {
    const m = { downloadedAt: T0 };
    assert.equal(q.packState(null, T0), 'none');
    assert.equal(q.packState(m, T0 + 14 * DAY), 'fresh');
    assert.equal(q.packState(m, T0 + 14 * DAY + 1), 'stale');
    assert.equal(q.packState(m, T0 + 30 * DAY), 'stale');
    assert.equal(q.packState(m, T0 + 30 * DAY + 1), 'expired');
});

test('purgeExpired deletes only expired packs; unsent visits never', async () => {
    await db.savePack('a1', 'alp', pack('old'), T0);
    await db.savePack('a1', 'dam', pack('new', 100), T0 + 29 * DAY);
    const d = await q.addVisit('a1', visit(), T0);
    const r = await q.addVisit('a1', visit(), T0);
    const rf = await q.addVisit('a1', visit(), T0);
    await q.setStatus('a1', r.uuid, 'ready', null, T0);
    await q.setStatus('a1', rf.uuid, 'refused', 'dup', T0);
    const out = await q.purgeExpired('a1', T0 + 40 * DAY);
    assert.deepEqual(out, { packs: ['alp'], visits: 0 });
    assert.equal(await db.getMeta('a1', 'alp'), null);
    assert.equal((await db.getForms('a1', 'alp')).length, 0);
    assert.ok(await db.getProject('a1', 101));
    assert.equal(await db.getProject('a1', 1), null);
    assert.ok(await db.getMeta('a1', 'dam'));
    assert.equal((await q.listVisits('a1')).length, 3);
    assert.equal(await q.waitingCount('a1'), 3);
    assert.ok(await q.getVisit('a1', d.uuid));
});

test('accepted visit drops answers at once and is purged after 24 h', async () => {
    const v = await q.addVisit('a1', visit(), T0);
    const unsent = await q.addVisit('a1', visit(), T0);
    const acc = await q.setStatus('a1', v.uuid, 'accepted', { id: 7 }, T0 + 1000);
    assert.equal(acc.answers, null);
    assert.deepEqual(acc.result, { id: 7 });
    assert.equal(await q.waitingCount('a1'), 1);
    assert.deepEqual(await q.purgeExpired('a1', T0 + 1000 + DAY - 1), { packs: [], visits: 0 });
    assert.ok(await q.getVisit('a1', v.uuid));
    assert.deepEqual(await q.purgeExpired('a1', T0 + 1000 + DAY), { packs: [], visits: 1 });
    assert.equal(await q.getVisit('a1', v.uuid), null);
    assert.ok(await q.getVisit('a1', unsent.uuid));
    await assert.rejects(q.setStatus('a1', unsent.uuid, 'bogus', null, T0));
});

test('add / update / discard', async () => {
    const v = await q.addVisit('a1', visit(), T0);
    assert.equal(v.status, 'draft');
    assert.match(v.uuid, /^[0-9a-f-]{36}$/);
    const u = await q.updateVisit('a1', v.uuid, { answers: { a: 2 }, status: 'accepted', account: 'a2' }, T0 + 5);
    assert.deepEqual(u.answers, { a: 2 });
    assert.equal(u.status, 'draft');
    assert.equal(u.account, 'a1');
    assert.equal(u.updatedAt, T0 + 5);
    assert.equal(await q.discardVisit('a1', v.uuid), true);
    assert.equal((await q.listVisits('a1')).length, 0);
});

test('wipePack removes the pack but keeps the queue', async () => {
    await db.savePack('a1', 'alp', pack('x'), T0);
    await db.savePack('a1', 'dam', pack('y', 100), T0);
    await db.savePack('a2', 'alp', pack('z'), T0);
    await q.addVisit('a1', visit(), T0);
    await q.wipePack('a1');
    assert.equal((await db.getMetas('a1')).length, 0);
    assert.equal((await db.getForms('a1', 'alp')).length, 0);
    assert.equal(await db.getProject('a1', 1), null);
    assert.equal(await db.getCityData('a1', 'dam'), null);
    assert.equal((await q.listVisits('a1')).length, 1);
    assert.equal((await db.getMetas('a2')).length, 1);
});

test('forgetOtherPacks deletes other accounts packs, keeps all queue rows', async () => {
    await db.savePack('a1', 'alp', pack('x'), T0);
    await db.savePack('a2', 'alp', pack('z'), T0);
    await q.addVisit('a1', visit(), T0);
    await q.addVisit('a2', visit(), T0);
    await q.forgetOtherPacks('a1');
    assert.equal((await db.getMetas('a2')).length, 0);
    assert.equal((await db.getForms('a2', 'alp')).length, 0);
    assert.equal(await db.getProject('a2', 1), null);
    assert.equal((await db.getMetas('a1')).length, 1);
    assert.equal((await q.listVisits('a2')).length, 1);
    assert.equal((await q.listVisits('a1')).length, 1);
});

test('wipeDrafts removes only this account kobo-draft keys', () => {
    const data = new Map([
        ['kobo-draft:a1:5:new', '1'],
        ['kobo-draft:a1:6:9', '1'],
        ['kobo-draft:a10:5:new', '1'],
        ['kobo-draft:a2:5:new', '1'],
        ['other', '1'],
    ]);
    const storage = {
        get length() { return data.size; },
        key: (i) => [...data.keys()][i] ?? null,
        removeItem: (k) => data.delete(k),
    };
    assert.equal(q.wipeDrafts('a1', storage), 2);
    assert.deepEqual([...data.keys()].sort(), ['kobo-draft:a10:5:new', 'kobo-draft:a2:5:new', 'other']);
});

test('an accepted visit refuses update and status change', async () => {
    const v = await q.addVisit('a1', visit(), T0);
    await q.setStatus('a1', v.uuid, 'accepted', { id: 7 }, T0 + 1);
    assert.equal(await q.updateVisit('a1', v.uuid, { answers: { a: 9 } }, T0 + 2), null);
    assert.equal(await q.setStatus('a1', v.uuid, 'ready', null, T0 + 3), null);
    assert.equal((await q.getVisit('a1', v.uuid)).status, 'accepted');
});

test('savePack keeps projects that waiting visits refer to, stale and not offered for new visits', async () => {
    await db.savePack('a1', 'alp', pack('x'), T0);
    await q.addVisit('a1', visit({ project: 1, city: 'alp' }), T0);
    const done = await q.addVisit('a1', visit({ project: 2, city: 'alp' }), T0);
    await q.setStatus('a1', done.uuid, 'accepted', null, T0);
    await db.savePack('a1', 'alp', { forms: [], projects: [{ id: 5, number: 'ALP-050', name: 'New' }] }, T0 + DAY);
    assert.equal((await db.getProject('a1', 1)).stale, true);
    assert.equal(await db.getProject('a1', 2), null);
    assert.deepEqual((await db.searchProjects('a1', '')).map((p) => p.id), [5]);
    assert.equal((await db.searchProjects('a1', 'ALP-001')).length, 0);
});

test('uuid fallback is a version 4 uuid', () => {
    const fake = { getRandomValues: (b) => { b.fill(255); return b; } };
    assert.match(q.newUuid(fake), /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    assert.match(q.newUuid(undefined), /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    assert.notEqual(q.newUuid({ getRandomValues: (b) => b }), q.newUuid({ getRandomValues: (b) => { b.fill(1); return b; } }));
});

test('forgetOtherPacks(null) deletes every pack row and no queue row', async () => {
    await db.savePack('a1', 'alp', pack('x'), T0);
    await q.addVisit('a1', visit(), T0);
    await q.forgetOtherPacks(null);
    assert.equal((await db.getMetas('a1')).length, 0);
    assert.equal((await q.listVisits('a1')).length, 1);
});
