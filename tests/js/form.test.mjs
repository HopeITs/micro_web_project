import { test } from 'node:test';
import assert from 'node:assert/strict';
import { askedForm } from '../../resources/js/offline/form.js';
import { errors, hidden } from '../../resources/js/offline/rules.js';

const field = (index, path, extra = {}) => ({ index, path, kind: 'text', group: null, role: null, choices: [], ...extra });
const form = {
    uid: 'f',
    fields: [field(0, 'donor'), field(1, 'career'), field(2, 'name'), field(3, 'other')],
    groups: {},
    rules: { donor: { required: true }, career: { required: true }, name: { required: true }, other: { relevant: ["${donor} != ''"] } },
};
const auto = { 0: { value: 'D', locked: true }, 1: { value: '-', locked: true } };

test('locked prefilled questions are not asked: no required error for them', () => {
    const view = askedForm(form, auto);
    assert.deepEqual(errors(view, { 2: 'x' }, {}).map((e) => e.key), []);
    // without the merge the phone would refuse the visit forever
    assert.deepEqual(errors(form, { 2: 'x' }, {}).map((e) => e.key).sort(), ['a.0', 'a.1']);
    assert.deepEqual(errors(view, {}, {}).map((e) => e.key), ['a.2']);
});

test('the full form is untouched and show-if on a locked question reads as the server does (unanswered)', () => {
    const view = askedForm(form, auto);
    assert.equal(form.fields.length, 4);
    assert.equal(view.fields.length, 2);
    assert.deepEqual(hidden(view, { 2: 'x' }, {}).flat, hidden(view, { 2: 'x', 0: 'ignored' }, {}).flat);
});
