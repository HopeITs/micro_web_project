import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ruleForm, toPaths, toIndexes, errorsToPaths, fieldKey } from '../../resources/js/offline/answers.js';
import { offeredForms, stageNumber, usedNumber, detailProblems, sendOrder, localDate } from '../../resources/js/offline/choose.js';

const def = {
    uid: 'F',
    spec: {
        fields: [
            { index: 0, path: 'g/project', label: 'Project', kind: 'text', group: null, role: 'project' },
            { index: 1, path: 'g/q1', label: 'Q1', kind: 'select_one', group: null, role: null },
            { index: 2, path: 'g/q2', label: 'Q2', kind: 'select_multiple', group: null, role: null },
            { index: 3, path: 'rep/x', label: 'X', kind: 'text', group: 'rep', role: null },
            { index: 4, path: 'rep/y', label: 'Y', kind: 'integer', group: 'rep', role: null },
        ],
        groups: { rep: 0 },
    },
    rules: { 'g/q1': { required: true } },
};
const form = ruleForm(def);

test('ruleForm takes fields, groups and rules from the definition', () => {
    assert.equal(form.uid, 'F');
    assert.equal(form.fields.length, 5);
    assert.deepEqual(form.groups, { rep: 0 });
    assert.deepEqual(form.rules, def.rules);
});

test('index answers become path answers without blanks, and back', () => {
    const stored = toPaths(form, { 1: 'yes', 2: ['a', 'b'], 0: '' }, { 0: [{ 3: 'one', 4: '5' }, { 3: '', 4: [] }] });
    assert.deepEqual(stored, { a: { 'g/q1': 'yes', 'g/q2': ['a', 'b'] }, r: { rep: [{ 'rep/x': 'one', 'rep/y': '5' }, {}] } });
    const back = toIndexes(form, stored);
    assert.deepEqual(back, { a: { 1: 'yes', 2: ['a', 'b'] }, r: { 0: [{ 3: 'one', 4: '5' }, {}] }, dropped: [] });
});

test('a reordered catalogue files each answer under its own question', () => {
    const stored = toPaths(form, { 1: 'yes', 2: ['a'] }, { 0: [{ 4: '7' }] });
    const newer = ruleForm({
        uid: 'F',
        spec: {
            fields: [
                { index: 0, path: 'g/new', kind: 'text', group: null },
                { index: 1, path: 'g/q2', kind: 'select_multiple', group: null },
                { index: 2, path: 'g/q1', kind: 'select_one', group: null },
                { index: 3, path: 'other/z', kind: 'text', group: 'other' },
                { index: 4, path: 'rep/y', kind: 'integer', group: 'rep' },
            ],
            groups: { other: 0, rep: 1 },
        },
    });
    assert.deepEqual(toIndexes(newer, stored), { a: { 2: 'yes', 1: ['a'] }, r: { 1: [{ 4: '7' }] }, dropped: [] });
});

test('answers whose question left the form are dropped and reported', () => {
    const smaller = ruleForm({ uid: 'F', spec: { fields: [{ index: 0, path: 'g/q1', kind: 'select_one', group: null }], groups: {} } });
    const out = toIndexes(smaller, { a: { 'g/q1': 'no', 'g/gone': 'x' }, r: { rep: [{ 'rep/x': 'y' }] } });
    assert.deepEqual(out.a, { 0: 'no' });
    assert.deepEqual(out.r, {});
    assert.deepEqual(out.dropped, ['g/gone', 'rep']);
    assert.deepEqual(toIndexes(form, null), { a: {}, r: {}, dropped: [] });
});

test('server refusal keys map to path keys and the rest stays general', () => {
    const out = errorsToPaths(form, { 'a.1': 'required', 'r.0.2.4': 'number', visitors: 'choose', 'a.99': 'odd' });
    assert.deepEqual(out.fields, { 'g/q1': 'required', [fieldKey('rep/y', 2)]: 'number' });
    assert.equal(out.labels['g/q1'], 'Q1');
    assert.deepEqual(out.general, { visitors: 'choose', 'a.99': 'odd' });
    assert.equal(fieldKey('p'), 'p');
    assert.equal(fieldKey('p', 0), 'p#0');
});

const forms = [
    { uid: 'o', name: 'Opening', type: 'opening', category: 'general' },
    { uid: 'ov', name: 'Opening car', type: 'opening', category: 'vehicle' },
    { uid: 'm', name: 'M visit', type: 'monitoring', category: 'general' },
    { uid: 'ma', name: 'Agri', type: 'monitoring', category: 'agriculture' },
    { uid: 'f', name: 'Final', type: 'final', category: 'general' },
];

test('forms offered follow vehicle, city flags, taken opening and the suggested category', () => {
    const project = { vehicle: false, category: 'agriculture', opened: ['O-op'] };
    const all = offeredForms(forms, project, { opening: true, monitoring: true });
    assert.deepEqual(all.map((f) => f.uid), ['ma', 'm', 'f', 'o']);
    assert.equal(all.find((f) => f.uid === 'o').taken, true);
    assert.deepEqual(offeredForms(forms, project, { opening: false, monitoring: true }).map((f) => f.uid), ['ma', 'm', 'f']);
    assert.deepEqual(offeredForms(forms, project, { opening: true, monitoring: false }).map((f) => f.uid), ['o']);
    assert.deepEqual(offeredForms(forms, { vehicle: true, category: 'vehicle' }, { opening: true, monitoring: true }).map((f) => f.uid), ['ov']);
});

test('stage numbers and the number-used warning', () => {
    assert.equal(stageNumber('m2'), 2);
    assert.equal(stageNumber('M&E_3'), 3);
    assert.equal(stageNumber('M5'), null);
    const project = { used: [{ person: 7, kind: 'o', number: '2' }, { person: 7, kind: 'o', number: '4' }] };
    const stageDef = { type: 'monitoring', category: 'general', fixed_stage: null, spec: { fields: [{ index: 3, role: 'stage' }] } };
    assert.equal(usedNumber(stageDef, project, 7, { 3: 'M2' }), 2);
    assert.equal(usedNumber(stageDef, project, 7, { 3: 'M3' }), null);
    assert.equal(usedNumber(stageDef, project, 8, { 3: 'M2' }), null);
    assert.equal(usedNumber({ type: 'monitoring', category: 'general', fixed_stage: 2 }, project, '7'), 2);
    assert.equal(usedNumber({ type: 'final', category: 'general' }, project, 7), 4);
    assert.equal(usedNumber({ type: 'final', category: 'vehicle' }, project, 7), null);
    assert.equal(usedNumber({ type: 'monitoring', category: 'agriculture', fixed_stage: 2 }, project, 7), null);
    assert.equal(usedNumber({ type: 'opening', category: 'general' }, project, 7), null);
});

test('visit details: date range, person, visitors', () => {
    const ok = { date: '2026-12-01', person: 5, visitors: ['3', '', '', ''] };
    assert.deepEqual(detailProblems(ok, { type: 'monitoring' }, { loan_date: '2026-01-01' }, '2026-12-04'), []);
    assert.deepEqual(detailProblems({ ...ok, date: '2026-12-05' }, { type: 'monitoring' }, {}, '2026-12-04'), ['date']);
    assert.deepEqual(detailProblems({ ...ok, date: '2025-12-31' }, { type: 'monitoring' }, { loan_date: '2026-01-01' }, '2026-12-04'), ['date']);
    assert.deepEqual(detailProblems({ ...ok, person: '' }, { type: 'opening' }, {}, '2026-12-04'), []);
    assert.deepEqual(detailProblems({ ...ok, person: '' }, { type: 'final' }, {}, '2026-12-04'), ['person']);
    assert.deepEqual(detailProblems({ ...ok, visitors: ['', ''] }, { type: 'opening' }, {}, '2026-12-04'), ['visitors']);
    assert.deepEqual(detailProblems({ ...ok, visitors: ['3', '3'] }, { type: 'opening' }, {}, '2026-12-04'), ['visitors_twice']);
});

test('sending order: ready visits per project by visit date', () => {
    const v = (uuid, project, date, status = 'ready', createdAt = 0) => ({ uuid, project, date, status, createdAt });
    const list = [v('a', 2, '2026-11-05'), v('b', 1, '2026-11-09'), v('c', 2, '2026-11-01'), v('d', 1, '2026-11-02', 'draft'), v('e', 1, '2026-11-09', 'ready', -1), v('f', 10, '2026-10-01')];
    assert.deepEqual(sendOrder(list).map((x) => x.uuid), ['e', 'b', 'c', 'a', 'f']);
});

test('local date is yyyy-mm-dd', () => {
    assert.equal(localDate(new Date(2026, 0, 5)), '2026-01-05');
});
