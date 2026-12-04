# X10 — Kobo visit forms filled offline in the installed site

Approved by the owner on 4 December 2026. Status of each task: `docs/delivery/task-board.md` (X10).

## Owner decisions (4 December 2026)

1. Full offline inside the website itself, installed on the phone or tablet (Android through Chrome, iPhone and iPad through Safari "Add to Home Screen"). Not the Kobo application.
2. The phone downloads every funded project that is not finished, cancelled or closed, in the cities where the account may record visits. A finished or closed project is visited online only.
3. Visits are sent only when the visitor presses "ترحيل / Send". Nothing is sent automatically.
4. No application PIN: the phone's screen lock is enough.
5. The project address is part of the download (it prefills the form).

These are an exception, for visits only, to "online with draft recovery, no committed offline transactions" (`p0-4-scope-contract.md` :62 and D05) and to F1 in `ux-borrowed-features-2026-11.md`. Pages holding people's data are still never cached by the service worker; visit data lives in IndexedDB only.

Out of scope: editing or deleting a stored visit offline, background sending, the old `VisitForm` / `MeVisitForm`. No schema change: the existing `kobo_submissions.root_uuid` carries the visit id generated on the phone.

## Server

New `app/Http/Controllers/OfflineVisitController.php`, routes inside the signed-in group of `routes/web.php` after the Kobo routes.

| Route | Work |
|---|---|
| `GET /{locale}/offline/session` | `{account:{id,username}, csrf, cities:[{id,code,name,opening,monitoring}], forms_version}`. JSON 401 when signed out, never a redirect |
| `GET /{locale}/offline/pack/{city}` | one city's pack (`app/Services/Kobo/OfflinePack.php`), `throttle:6,1`, audit event `offline.pack_downloaded` with `projects` and `bytes` |
| `GET /{locale}/offline/forms` | form definitions and rules, ETag = `forms_version` |
| `POST /{locale}/offline/visits` | one visit (`app/Services/Kobo/OfflineVisitSend.php`), `throttle:60,1` |
| `GET /{locale}/offline/visits` | the offline page: no Livewire, no account name, no data, only interface strings |

### Pack (T2)

- Cities: `AccountAccess::citiesWithAll($account, ['applications.view','visits.view'])`, kept where `visits.manage` (flag `opening`) or `me_visits.manage` (flag `monitoring`) holds. Any other city: 403, audited.
- Projects: those where `KoboVisitService::blocked()` would be null (funded, not rehabilitation) AND the state is not finished, cancelled or closed. Computed in batch, not one call per project.
- Per project: `id`, `number` (display), `name`, `beneficiary` (name only), `loan_date`, `vehicle`, `category`, `opened` (existing `visits.kind` values), `people:[{id,name,role,beneficiary}]`, `used:[{person,kind,number}]` from `me_visits`, `known:{donor,career,area,address,plate,car_type}` (the `KoboAutofill::known()` strings; add a batch `knownFor(iterable $projects)`).
- Per city: `visitors:[{id,name}]` from `VisitSupport::visitorOptions($city)`, and `today` (server date).
- Never in the pack, for any role including the administrator: mobile, national number, amounts, e-mail, other identity fields beyond the display name.
- Response `no-store, private`. Target: under 1 KB per project.

### Forms (T2)

For each active `kobo_forms` row of the pack cities: the columns the phone needs, the output of `KoboVisitService::spec($form)`, and each field's `KoboRules::for()` entry (required, relevant, constraint, message, hint, appearance). Keyed `city:uid` because roles depend on the city's row. `forms_version` = sha1 of the hashes of `resources/kobo/question-catalog.json` and `form-rules.json` plus the `kobo_forms` rows' `updated_at`.

### Send (T3)

Body `{uuid, forms_version, project, form, person, date, a, r, visitors}`.

1. Validate the shape (uuid v4, the same limits as `KoboVisitForm::save`). A different `forms_version` gives `form_changed`.
2. `VisitSupport::project()` and `require()` before any transaction, so the refusal audit row is kept.
3. In one transaction: `VisitSupport::lock($project)`; look up `kobo_submissions.root_uuid`, soft-deleted rows included. Same project and live: `already_sent`. Soft-deleted: `deleted_on_server`. Another project: `uuid_conflict`. Otherwise compute `$service->version($project, null)` under the lock and call `$service->save(...)` with `root_uuid` in the input.

The version stamp computed under the lock always matches, so a visit added by somebody else meanwhile does not refuse an offline visit by itself. Real duplicates are refused by the untouched checks (`opening_exists`, `number_used`, the stage sequence, state, form kind, date, visitors, person).

Only two edits in `KoboVisitService`: `version()` becomes public, and the line that sets `root_uuid` takes `$input['root_uuid']` when given, else `Str::uuid()` as today.

Results, HTTP 200 JSON except 401 and 419: `accepted {submission_id, url}`, `already_sent`, `refused {errors:{key:message}}` (keys `a.N`, `r.g.i.N`, `visit`, `form`, `person`, `visitors`, `date`), `forbidden`, `gone`, `form_changed`, `deleted_on_server`, `uuid_conflict`. Audit: `kobo.visit_saved` as today, plus `offline.visit_refused` without answers. A refusal leaves no rows.

## Phone

`resources/js/offline/`, a separate Vite entry `visits.js` with `alpinejs` as its own dependency (the page runs without Livewire).

- `rules.js` (T4): port of `KoboRules::test`/`term` and of the hidden/required/constraint/clean logic of `KoboVisitService`. `autofill.js`: port of `KoboAutofill::value()` and `fold()`. Checks on the phone are advisory; the server decides.
- Parity (T1): `tools/kobo/export-rule-vectors.php` writes `tests/Fixtures/kobo-rule-vectors.json` — every distinct expression of `form-rules.json` against generated contexts, plus one whole-form case per form `(uid, a, r) → hidden map + first error key`. `tests/Unit/KoboRuleVectorsTest.php` regenerates and compares; `tests/js/rules.test.mjs` reads the same file under `node --test` (npm script `test:js`).
- `db.js`, `queue.js` (T5): IndexedDB `mp-offline`, everything keyed by account id. Stores `meta`, `forms` (`[account, city:uid]`), `projects` (`[account, id]`, indexes on city and number), `cityData`, `queue` (key uuid: account, project, city, form uid, project number and beneficiary name, answers by field path, person, date, visitors, status `draft|ready|refused|accepted`, result, timestamps).
  - The pack opens no new visit after 14 days without a refresh and is deleted at 30. Unsent visits are never deleted automatically. An accepted visit drops its answers at once and leaves the list after 24 hours.
  - Sign-out deletes that account's pack; unsent online-form drafts (`kobo-draft:*`) and waiting visits stay on the device (with waiting visits it asks first). Another account on the same phone never sees them.
  - `navigator.storage.persist()` is requested on download.
- `form.js`, `visits.js`, `resources/views/offline/visits.blade.php` (T6): download, project search, form (all field kinds of `kobo-field.blade.php`, repeat rows up to 30, GPS), waiting list, send with per-visit results. Install instructions for iPhone and iPad and a warning when the site is not installed there.
- Send: first `GET /offline/session`. No network: a message. 401: "sign in to send", then back to the page with the list untouched. Answers are converted from field path to index against freshly fetched definitions just before sending. Order: visit date ascending per project. No password is ever handled.
- `public/sw.js` (T7): cache `mp-offline-pages-v1` for `/ar/offline/visits` and `/en/offline/visits` only (network first, 4 s timeout, only a 200 same-origin non-redirected response). Every other page as before. `public/offline.html` links to both; a manifest shortcut.
- Existing draft (T8): stays for the online form, key `kobo-draft:{account}:{project}:{sub|new}`. When the connection drops and a pack exists, "Continue offline" moves the draft into the waiting list.

## Tasks

| Id | Scope | Tests |
|---|---|---|
| T0 | records of the decisions: `AGENTS.md`, `p0-4-scope-contract.md`, `ux-borrowed-features-2026-11.md`, task board | — |
| T1 | `tools/kobo/export-rule-vectors.php`, `tests/Fixtures/kobo-rule-vectors.json`, `tests/Unit/KoboRuleVectorsTest.php` | the unit test |
| T2 | `OfflinePack`, `OfflineVisitController` (session, pack, forms), routes, `KoboAutofill::knownFor`, `lang/*/offline.php` | `tests/Feature/OfflinePackTest.php` |
| T3 | `OfflineVisitSend`, send route, the two edits in `KoboVisitService` | `tests/Feature/OfflineSendScenarioTest.php`, `KoboVisitScenarioTest` |
| T4 | `resources/js/offline/rules.js`, `autofill.js`, `tests/js/rules.test.mjs`, `package.json` script | `npm run test:js` |
| T5 | `resources/js/offline/db.js`, `queue.js`, `tests/js/db.test.mjs` | `node --test` |
| T6 | `visits.js`, `form.js`, the page and its layout, page route, `vite.config.js`, `alpinejs` | feature test: the page renders with no account data |
| T7 | `public/sw.js`, `public/offline.html`, `ManifestController.php` | `tests/Feature/InstallableAppTest.php` |
| T8 | `resources/js/app.js` (wipe on sign-out), `kobo-visit-form.blade.php` (draft key, "Continue offline"), link in `resources/views/kobo/index.blade.php` | browser |
| T9 | review of the whole diff, deployment, acceptance online | list below |

Order: T0, T1, T2, T5 together; T3 after T2; T4 after T1; T6 after T2, T4, T5; T7 and T8 after T6.

## Acceptance

Locally at 375 px, then online at https://mp.hcsyria-apps.org with the installed site in airplane mode, Arabic and English, on an Android phone, a tablet and an Apple device:

1. Online: download; IndexedDB holds no mobile or national number.
2. Offline: the page opens; an opening form (a show-if, a repeat row, GPS) and an M1 visit are filled and wait in the list.
3. Send while offline: "no connection".
4. Online with an expired session: asks to sign in, then both visits are accepted and their links open.
5. A second opening visit: refused with the reason, can be corrected.
6. Sign-out: the pack is gone; another account does not see the first account's visits.

Roles: administrator, data entry, monitoring (monitoring forms only), and one role without visit permissions (403, no pack). The visits appear on the project's visits page, the schedule and the print; no new errors in the server log.

## Known risks

- A lost phone shows names, addresses and unsent visits to whoever unlocks it. Protection: the smallest pack, expiry, wipe on sign-out, the screen lock.
- Safari may clear storage after about 7 days without use when the site is not installed.
- An old pack: changed people, visitors or project state are found at sending, and the server refuses with the reason.
- A repeated send is stopped by the project lock, not by a unique index.
