import { test } from 'node:test';
import assert from 'node:assert/strict';
import { askedForm, createEditor } from '../../resources/js/offline/form.js';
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

test('the parts of the form: what is missing, what is started, and an error only after a save was tried', () => {
    const def = {
        uid: 'v', name: 'v', type: 'monitoring', category: 'general',
        spec: { fields: [field(0, 'p/a', { label: 'A', kind: 'text', section: 'One' }), field(1, 'p/b', { label: 'B', kind: 'text', section: 'One' })], groups: {} },
        rules: { 'p/a': { required: true } },
    };
    const project = { id: 1, city: 1, people: [], visits: [], used: [] };
    const cityData = { visitors: [{ id: 7, name: 'V' }], team: [], lists: {} };
    const ed = createEditor({ def, project, cityData, today: '2026-12-30', t: { basics: 'Basics', visitors: 'Visitors', other_section: 'Other', required: 'Required' } });
    ed.refresh();
    const of = () => Object.fromEntries(ed.parts().map((p) => [p.title, `${p.sign} ${p.missing}`]));
    assert.equal(ed.parts()[0].key, 'basics');
    assert.equal(ed.parts().at(-1).key, 'visitors');
    const middle = ed.parts()[1].title;
    assert.equal(of()[middle], 'is-missing 1');
    assert.match(of().Visitors, /^is-missing/);
    ed.tried = true;
    ed.refresh();
    assert.equal(of()[middle], 'has-error 1');
    assert.match(of().Visitors, /^has-error/);
    ed.set(null, null, ed.sections[0].items[0].field, 'x');
    ed.refresh();
    assert.equal(of()[middle], 'is-done 0');
});
