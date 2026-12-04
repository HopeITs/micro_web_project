import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fold, value, fill } from '../../resources/js/offline/autofill.js';

const donors = { kind: 'select_one', choices: [{ code: 'Caritas_Poland', label: 'Caritas Poland' }, { code: 'ACN', label: 'ACN' }] };
const area = { kind: 'select_one', choices: [{ code: 'a1', label: 'الأشرفية' }, { code: 'a2', label: 'حلب الجديدة' }] };

test('fold unifies Arabic variants and drops punctuation and case', () => {
    assert.equal(fold('الأشرفية'), fold('الاشرفيه'));
    assert.equal(fold('مدرسة'), fold('مدرسه'));
    assert.equal(fold('على'), fold('علي'));
    assert.equal(fold('Caritas  Poland!'), 'caritaspoland');
});

test('select_one matches by code or label, folded', () => {
    assert.equal(value(donors, ['caritas poland'], true), 'Caritas_Poland');
    assert.equal(value(donors, ['acn'], true), 'ACN');
    assert.equal(value(area, ['الاشرفيه'], false), 'a1');
});

test('unmatched select_one: kept by name when locked, left empty otherwise', () => {
    assert.equal(value(donors, ['New Donor'], true), 'New Donor');
    assert.equal(value(area, ['حي آخر'], false), null);
});

test('numbers need 1-15 ASCII digits; text and empty lists', () => {
    assert.equal(value({ kind: 'integer' }, ['2020'], false), '2020');
    assert.equal(value({ kind: 'integer' }, ['20x'], false), null);
    assert.equal(value({ kind: 'text' }, ['ABC 123', 'x'], false), 'ABC 123');
    assert.equal(value({ kind: 'text' }, [], false), null);
});

test('fill: locked saved answer stays, flat fields only', () => {
    const fields = [
        { index: 0, path: 'g/d', group: null, auto: 'donor', ...donors },
        { index: 1, path: 'g/p', group: null, auto: 'plate', kind: 'text' },
        { index: 2, path: 'r/p', group: 'r', auto: 'plate', kind: 'text' },
    ];
    const out = fill(fields, { donor: ['ACN'], plate: ['123456'] }, { 'g/d': 'Caritas_Poland' });
    assert.deepEqual(out[0], { value: 'Caritas_Poland', text: 'Caritas Poland', locked: true });
    assert.deepEqual(out[1], { value: '123456', text: '123456', locked: false });
    assert.equal(out[2], undefined);
});
