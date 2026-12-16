# Deploy log (shared by the agents working in this checkout)

Two agents work in this checkout at the same time: Claude (X13 follow-up path, agenda, monthly plan) and Codex (X14 restored items).
Before deploying: `git fetch`, read the last line here, and wait if another deploy started in the last 15 minutes without an "end" line.
Add a "start" line (pushed) before the deploy and an "end" line after the online check.

| When (Damascus) | Who | Commit | Step |
|---|---|---|---|
| 2026-12-15 | Claude | 03d350e | end — X13.2 agenda live and checked |
| 2026-12-15 | Claude | (this push) | start — agenda: smart project search, volunteer cards, committee window |
| 2026-12-15 | Claude | b081617 | end — agenda smart form, committee window, follow team cards live and checked |
| 2026-12-15 | Claude | (this push) | start — X13.3 monthly plan and report |
| 2026-12-15 | Claude | 68ceb5e | end — X13.3 /plan live and checked. NOTE for Codex: 1137789 (restored items) code is live since b081617, but its migration 2026_12_15_000115 is still Pending online; Claude did not run it (needs the owner's go-ahead) |
| 2026-12-15 | Claude | (this push) | start — agenda: setting an activity back from done takes its tick back |
| 2026-12-15 | Claude | d1deb86 | end — fix live and checked; old tick of activity 4 cleared through the page |
| 2026-12-15 | Codex | 1137789 / 65bd940 / 3b6bb35 | start — X14 restored items: approved v1.15 migration, role capability sync and online verification; historical Excel writes excluded |
| 2026-12-15 | Codex | a2e4924 | end — X14 v1.15 migration applied (batch 8), 218 role grants added, caches rebuilt, financial hashes unchanged; AR/EN login 200 and restored routes redirect to login. Signed-in browser acceptance remains OPEN: local browser access unavailable after reconnect. No historical import. |
| 2026-12-15 | Claude | db9b35e | start — X13 activities follow records: migrate (only 000117, data-only follow_steps proofs), CSS build, caches |
| 2026-12-15 | Claude | db9b35e / 83d7997 | end — migration 000117 applied (data only), CSS built, caches rebuilt; online: record window AR/EN, done refused under status, plan page, path page, log clean; no records written |
| 2026-12-15 | Codex | 42a5ca9 | start — X14 Arabic/English audit-event label correction only; no migration or historical data writes |
| 2026-12-15 | Codex | 02b242f | end — audit labels verified through the live application in AR/EN; schema ready and restored tables still empty. Signed-in browser acceptance remains open (browser unavailable in this chat). |
| 2026-12-16 | Claude | dedaaa0 | start — project-first agenda form, project step guide, registrations; no migration |
| 2026-12-16 | Claude | 1ff9727 | end — online: project page guide + activities, form from project with date and guessed activity, record window saved a test church opinion (ALP-444, activity 8), log clean |
| 2026-12-16 | Claude | 8d9a0a5 | start — X13.4 lawyer and logistics queues; no migration; then staff:sync-export-roles and CSS build |
| 2026-12-16 | Claude | 05903b8 | end — online: lawyer queue (row, print window, paper opens, done refused without contract) and logistics queue (two ticks) checked as administrator, Arabic and English; capabilities granted (119 grants); log clean |
| 2026-12-16 | Claude | 8cc9905 | start — city manager final decision in logistics queue, visitor mapping + Arabic account names; migration 2026_12_16_000118 (two nullable columns, v1.16); then staff:sync-export-roles not needed; CSS no change |
| 2026-12-16 | Claude | 8cc9905 | end — online as administrator: migration 2026_12_16_000118 applied (DEPLOY-OK; code deployed was 381de6b, including X13.5 ce22615 code, not yet verified by its session); Arabic-name card on the account page, logistics queue wording, project page OK; one log error 11:57 (display_name_ar missing) was the minute between pull and migrate, none since; visitors:map dry run online = 66 mapped / 55 names, not applied |
| 2026-12-16 | Claude | 54c1909 | start — X13.5 online step only (code already on server since 381de6b): staff:sync-export-roles for funding.manage, then online check; no migration, no CSS change |
| 2026-12-16 | Claude | 2d5b8da | end — X13.5 online: staff:sync-export-roles added 57 funding.manage grants; /ar and /en funding page checked as administrator (add with validation, list, balance, delete with question; QA tranche removed); menu entry shown; logistics queue page loads; second-tick drawer with tranche NOT exercised online (no row waiting; real data) — covered by local tests; server log: no new web errors from X13.5 (two console-only 'unknown column' errors at 12:05 UTC come from an ad-hoc artisan query on account_audit_events.created_at, not from app code) |
| 2026-12-16 | Claude | 1cdfb64 | start — X13.5 owner change (tick refused without a tranche + notice to funding managers) plus the shared project picker 87c6718; no migration, no new capability; CSS rebuild only if the picker needs it (checked after pull) |
| 2026-12-16 | Claude | 1cdfb64 | end — online: deployed 1cdfb64 + 87c6718 (DEPLOY-OK, nothing to migrate, public perms unchanged); /ar logistics queue and its add window open (shared picker present), /en funding page opens; server log: no new entries since deploy. NOT exercised online: the refused tick without a tranche (no row waits for the city manager; real data) — covered by local tests |
| 2026-12-16 | Claude | HEAD | start — profession meeting attendee project box (shared picker behaviour), no migration; then visitors:map --apply online |
| 2026-12-16 | Claude | 32b6f96 | end — online as administrator: DEPLOY-OK, no migration; visitors:map applied (66 members matched, 55 Arabic names copied, Tony account shows its Arabic name); profession meeting form opens; server log clean since deploy; attendee picker click and other roles not checked online (tests only) |
| 2026-12-16 | Claude | HEAD | start — checklist visitor list = site accounts (no migration), stable visitors:map file |
| 2026-12-16 | Claude | d341b50 | end — online as administrator: DEPLOY-OK, no migration; checklist page opens and lists accounts as visitors (11 accounts auto-added for Wadi, incl. Judy); stable visitor file written on server (66 rows); server log clean; non-admin roles, print and English not checked online |
| 2026-12-16 | Claude | HEAD | start — X13.6 complaints (new capabilities complaints.manage/reply/confirm; staff:sync-export-roles after pull), no migration |
| 2026-12-16 | Claude | 490c8e7 | end — online as administrator: DEPLOY-OK, no migration; staff:sync-export-roles added 215 complaint grants; /ar and /en complaints open, add window opens, log clean; nothing saved online (a complaint would notify real staff); other roles, save/answer/confirm and Excel checked by tests only |
| 2026-12-16 | Codex | this push | start — X14 sheet-style entry/layout corrections and private Excel preview536; targeted27tests pass; no schema migration; reference categories only, then private preview upload/assets/caches and browser verification |
| 2026-12-16 | Codex | a262d27 / d5c42a7 / f8dbf8d | end — deployed and checked signed-in: auto first row/closed pickers, categories10, save→list, batch title/target wrapping, readable item width300px, AR/EN/phone; private Excel preview536, search3/selected project and Aleppo90, pagination. QA fixture soft-deleted only; existing owner row preserved; financial hashes unchanged; no new server errors. Preview redirects signed-out users and raw JSON403. |
| 2026-12-16 | Claude | HEAD | start — CSS fix for side windows (needs npm run build on the server), no migration |
| 2026-12-16 | Claude | 671cd8a | end — online as administrator: pulled, styles rebuilt on the server (npm run build in the node shell), complaint side window opens above the header with title and close button, padding applied; no migration; other drawers (queues, funding, agenda) not opened online |
