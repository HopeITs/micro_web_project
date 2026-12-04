import { test as t } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test, hidden, firstError, errors } from '../../resources/js/offline/rules.js';

const load = (p) => JSON.parse(readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8'));
const vectors = load('tests/Fixtures/kobo-rule-vectors.json');
const rules = load('resources/kobo/form-rules.json');
const catalog = load('resources/kobo/question-catalog.json');

/** The fixture's form objects carry no rules / kind: add them from the same files PHP reads. */
const formOf = (uid) => {
    const f = vectors.forms[uid];
    return {
        uid,
        groups: f.groups,
        rules: rules[uid] ?? {},
        fields: f.fields.map((x) => ({ ...x, kind: String(catalog[uid].fields[x.index].type).split(' ')[0] })),
    };
};
const rowsOf = (r) => Object.fromEntries(Object.entries(r).map(([g, rows]) => [g, rows]));

for (const e of vectors.expressions) {
    t(`expression [${e.kind}] ${e.expr}`, () => {
        for (const c of e.cases) {
            assert.equal(test(e.expr, (p) => c.ctx[p] ?? ''), c.result, JSON.stringify(c.ctx));
        }
    });
}

for (const uid of Object.keys(vectors.forms)) {
    t(`form ${uid}`, () => {
        const form = formOf(uid);
        for (const c of vectors.forms[uid].cases) {
            const h = hidden(form, c.a, rowsOf(c.r));
            assert.deepEqual(h.flat, c.hidden.flat, `${c.name}: hidden.flat`);
            assert.deepEqual(h.groups, c.hidden.groups, `${c.name}: hidden.groups`);
            assert.deepEqual(h.rows, c.hidden.rows, `${c.name}: hidden.rows`);
            assert.equal(firstError(form, c.a, rowsOf(c.r)), c.error, `${c.name}: error`);
        }
    });
}

t('errors() lists every error with a reason and starts with the first error', () => {
    const uid = Object.keys(vectors.forms).find((u) => vectors.forms[u].cases.some((c) => c.name === 'empty' && c.error));
    const form = formOf(uid);
    const all = errors(form, {}, {});
    assert.ok(all.length >= 1);
    assert.ok(all.every((x) => ['required', 'constraint'].includes(x.reason)));
    assert.equal(all[0].key, vectors.forms[uid].cases.find((c) => c.name === 'empty').error);
});
