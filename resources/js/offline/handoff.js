/**
 * X10 T8 — "Continue offline": turns the online visit form's snapshot (answers by field INDEX) into a draft in the phone's waiting list
 * (answers by field PATH), using the form definition kept in the downloaded pack. Loaded on demand from app.js; nothing is read from
 * or sent to the server here.
 */
import { getForm, getMeta, getProject } from './db.js';
import { addVisit, packState } from './queue.js';
import { ruleForm, toPaths } from './answers.js';

/**
 * The pack row of a project, its form and a usable (not expired) city pack, or null when the visit cannot be continued offline.
 * @param {string|number} account
 * @param {string|number} projectId
 * @param {string} formUid
 * @returns {Promise<{project: object, def: object}|null>}
 */
async function find(account, projectId, formUid) {
    if (!formUid) return null;
    const project = await getProject(account, Number(projectId));
    if (!project) return null;
    const state = packState(await getMeta(account, project.city), Date.now());
    if (state === 'none' || state === 'expired') return null;
    const def = await getForm(account, project.city, formUid);
    return def ? { project, def } : null;
}

/** @returns {Promise<boolean>} true when this project and form are in this account's non-expired pack */
export async function canContinue(account, projectId, formUid) {
    return (await find(account, projectId, formUid)) !== null;
}

/**
 * Store the snapshot as a draft visit.
 * @param {string|number} account
 * @param {string|number} projectId
 * @param {{formUid: string, person?: any, date?: string, a?: object, r?: object, visitors?: any[]}} snap
 * @returns {Promise<object|null>} the stored row, or null when the form is not in the pack
 */
export async function continueOffline(account, projectId, snap) {
    const found = await find(account, projectId, snap.formUid);
    if (!found) return null;
    const { project, def } = found;
    return addVisit(account, {
        project: Number(project.id), city: Number(project.city), formUid: def.uid, formName: def.name, formType: def.type,
        projectNumber: project.number, beneficiaryName: project.beneficiary,
        answers: toPaths(ruleForm(def), snap.a ?? {}, snap.r ?? {}),
        person: String(snap.person ?? ''), date: String(snap.date ?? ''),
        visitors: (snap.visitors ?? []).map((v) => String(v ?? '')),
    }, Date.now());
}
