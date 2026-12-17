# M1 unified schema — approval record

- **Approved by the user:** 19 November 2026, in reply to the review page, with the word "موافق".
- **What was approved:** `unified-schema-v1` as presented in [m1-schema-review.html](m1-schema-review.html):
  - 137 tables and 1,398 columns.
  - The project-number rules: the original number is kept and is unique per city; the next number is suggested and can be edited; the check and reservation happen under a lock; numbers are shown as `CITY-####`.
  - Lookups merged by name, with `lookup_legacy_map` linking each city's old ids to the new values.
  - The transfer rules (M1.6) and the list of source tables that are not imported.
- **Approved SHA-256:** `89d34b148216158425ec3d769ff31c297062ab4807c0b7c14b14d5d94edd3688`.
  - It covers [unified-schema-v1.json](unified-schema-v1.json), built from [unified-schema-v1.php](unified-schema-v1.php) by [build-schema.php](build-schema.php).
- **What this allows:** M2.1 may write the migrations for exactly this schema without asking again.
- **What needs a new approval:** any change to tables, columns, keys or transfer rules. The changed version gets a new SHA and its own approval.
- **Not covered by this approval:** production activation, hosting, and importing the real data into a shared environment.
- **Open item:** the complete Aleppo backup. The 19 November Aleppo file has only 95 tables, so Aleppo's design comes from its 22 October backup. A complete backup will be checked against this schema before M5.

## Addendum v1.1 — account tables

- **Approved by the user:** 19 November 2026, with the word "موافق", after reviewing [m1-schema-review-v1.1.html](m1-schema-review-v1.1.html).
- **What it does:** the account tables become explicit definitions linked to the unified schema.
  - New table `legacy_staff_users` replaces `web_principals`.
  - `web_accounts`, `account_legacy_links`, `account_city_tasks`, `audit_events` and `web_notices` are re-linked.
  - `web_principals`, `principal_capabilities` and `source_publications` are removed.
  - No data, permission rule or transfer rule changes.
- **Approved SHA-256:** `a783e7f335baac175f1fa3bd01905725200b54978c53a4a4b6f7f72b6e93047e`, covering [unified-schema-v1.1.json](unified-schema-v1.1.json) (138 tables). v1 is unchanged and keeps its SHA.
- **What this allows:** M2 implements v1.1 without asking again.

## Addendum v1.2 — corrections found by the real-data transfer

- **Approved by the user:** 20 November 2026, with the word "موافق", after reviewing [m1-schema-review-v1.2.html](m1-schema-review-v1.2.html).
- **What it changes:**
  - A person's education status links to `education_levels`; `education_grades` (desktop `level`, unused by the program) is removed.
  - The checklist professional tester links to `checklist_members`.
  - `web_notices.legacy_pay_key` keeps the desktop notice codes.
  - Longer national number, phone, work-years and desktop-log fields.
  - The added transfer rules.
- **Checked before approval:** the desktop code links `Level_ID` to `educationlevel` (Search_Form.cs:2312) and fills the tester list from the visitor members (CheckList_Form.cs:305).
- **Approved SHA-256:** `7cbd347ebd5f3db58796724c01ab9339b263a1e1e300d7be4287fdde2098266a`, covering [unified-schema-v1.2.json](unified-schema-v1.2.json) (137 tables, 1,485 columns). v1 and v1.1 are unchanged.
- **What this allows:** M2/M3 implement v1.2 without asking again.

## Addendum v1.3 — change details in the audit log (M4.19)

- **Approved by the user:** 21 November 2026, with the word "موافق", after reviewing [m1-schema-review-v1.3.html](m1-schema-review-v1.3.html).
- **What it changes:** one optional column, `account_audit_events.details` (JSON).
  - Change events only (add, edit, save, delete, state change): the fields that changed, each with its value before and after.
  - Up to 60 fields; each value up to 200 characters (a longer value is cut and marked).
  - Views and sign-ins carry no details.
- **Never stored:** passwords and their hashes, tokens, one-time passwords, encrypted draft contents, attachment contents.
  - The national number is recorded as "changed" only, without its values.
- **Readers:** the same as the audit log (holders of `accounts.manage` in the event's city).
  - The log stays append-only.
- **Approved SHA-256:** `2d9b4f9d15287ac5c3f7c049ccc252245e3639446d258f7a8cd2a379dc5c6baf`, covering [unified-schema-v1.3.json](unified-schema-v1.3.json) (137 tables, 1,486 columns). Earlier versions are unchanged.
- **What this allows:** the migrations and models move to v1.3, and each module may record its change details, without asking again.

## Addendum v1.4 — "remember me" for the e-mail login

- **Decided by the user:** 21 November 2026. Staff sign in with the institution e-mail (`@hcsyria.org`), and the login page gets "remember me". The decision and its approval are written in the addendum inside [unified-schema-v1.4.php](unified-schema-v1.4.php) (`addendum_v1_4`). No separate review page was made, because only one column changes.
- **What it changes:** one optional column, `web_accounts.remember_token` (text, 100 characters).
  - This is Laravel's standard "remember me" token.
  - It is written when someone signs in with "remember me" ticked.
  - It is replaced on sign-out and when the password is changed or reset, so every remembered device is signed out.
  - It is not transferred from the desktop program.
- **Unchanged:** every other table and column. `web_accounts.email` already existed and is unique. Password reset uses the existing `account_password_resets`.
- **Approved SHA-256:** `6d95d4fc6e5375b9cb7975a58439be1e0105246f63ad3228a3fd89b6f46b7e61`. It covers [unified-schema-v1.4.json](unified-schema-v1.4.json) (137 tables, 1,487 columns). Earlier versions are unchanged.
- **What this allows:** the migrations move to v1.4 without asking again.

## Addendum v1.5 — saved views and AI query log

- **Approved by the user:** 21 November 2026 ("موافق"), after the draft was presented in the session. `database/schema/approved.php` declares v1.5.
- **Why:** the smart-search plan (`docs/planning/smart-search-plan-2026-11.md`, phase 1 item 2 and phase 4 audit) needs saved filtered views/reports per user, and an audit log with a daily per-user limit for AI queries. The decision text is in [unified-schema-v1.5.php](unified-schema-v1.5.php) (`addendum_v1_5`).
- **What it adds:** two new tables (139 tables, 1,509 columns; v1.4 had 137 and 1,487). Nothing existing changes.
  - `saved_views` (11 columns): `account_id` (FK `web_accounts`), `dataset`, `kind` (view|report), `name`, `spec` (JSON), `columns` (JSON, optional), `is_shared`, `is_default`, timestamps. Index (`account_id`, `dataset`); unique (`account_id`, `dataset`, `kind`, `name`). No soft delete (the user owns it and may delete it).
  - `ai_queries` (11 columns): `account_id`, `dataset`, `prompt` (stored only after local redaction of national numbers and names), `spec` (JSON, optional), `status` (ok|rejected|error), `model`, `input_tokens`, `output_tokens`, `duration_ms`, `created_at`. Append-only. Index (`account_id`, `created_at`) for the daily limit.
- **Privacy and city scoping:** views store field keys and lookup ids only, never personal data, national numbers or free-text search terms. Neither table has `city_id`: results are always computed at run time within the viewer's permitted cities and capabilities, so a shared view shares the filter, not the data.
- **Tooling note:** `build-schema.php` gained an optional per-table `indexes` key (composite indexes); v1.4 regenerates byte-identical (SHA unchanged).
- **Approved SHA-256:** `b734681deedda50f8ac4e4c4af3069a01f569a05c5f59525102ff13a3c63459d`, covering [unified-schema-v1.5.json](unified-schema-v1.5.json).
- **What this allows:** the migrations, models and code for saved views and the AI query log follow v1.5 without asking again.
- **Note:** the words "مسودة" (draft) inside `unified-schema-v1.5.php` are left as they were, because they are part of the approved JSON; changing them would change the approved SHA.

## Addendum v1.6 — data of the official papers (M4.20)

- **Approved by the user:** 23 November 2026 ("موافق"), after reviewing [m1-schema-review-v1.6.html](m1-schema-review-v1.6.html). `database/schema/approved.php` declares v1.6.
- **Why:** the owner's decisions of 21 November 2026 for printing every official paper from the site: a nationality field on the person picks the Syrian or non-Syrian version; branch details and signatories per city; one table per kind of paper data.
- **What it adds:** 18 new city tables and 6 optional columns on `people` (157 tables, 1,751 columns; v1.5 had 139 and 1,509). Nothing existing changes.
  - `people`: `nationality` (syrian|other), `id_document_type`, `id_document_number`, `id_issue_text`, `identity_info_1`, `identity_info_2`.
  - Per city: `city_paper_settings` (one row per city), `city_paper_signatories` (director, projects manager, finance manager, purchasing officer, legal representative with identity and validity).
  - Per project: `project_vehicles`, `project_solar_systems`, `project_equipment_items`, `project_deed_terms`, `sale_contracts`, `partnership_contracts`, `purchase_requests` (+ `purchase_request_items`), `price_quotes` (+ `price_quote_items`), `equipment_receipts`, `equipment_returns` (+ `equipment_return_items`), `disbursement_requests`, `skills_tests` (+ `skills_test_stages`).
- **Not included:** family members' work type and income (G8) and training tables (G9); training and course attendance sheets are printed from chosen projects without being stored.
- **Rules:** every new table is city-scoped with soft delete; changes are audited with the v1.3 details; no transfer source (they start empty).
- **Approved SHA-256:** `5db332961a9cbf1e5ef1f0a67f4167211b32a9b5c858d3397d982958239e2f5d`, covering [unified-schema-v1.6.json](unified-schema-v1.6.json) (157 tables, 1,751 columns).
- **What this allows:** the migrations and models move to v1.6, and each paper is built on its tables, without asking again.
- **Note:** the words "مسودة" (draft) inside `unified-schema-v1.6.php` are left as they were, because they are part of the approved JSON; changing them would change the approved SHA.

## Addendum v1.7 — corrections found by the M5 transfer rehearsal

- **Approved by the user:** 25 November 2026, by choosing each change in the session's questions. The user approved the changes as described there; the JSON file and its SHA were generated afterwards, and no separate review page was made.
- **Approved choices:**
  - Checklist opinions: "نعم، حسب البرنامج" — `person_checklistmembers.Opinion` is the opinion's `Index` (1 in favour, 0 against, -1 N/A), not its ID (rule `opinion_index`).
  - Kobo conflicts: "تعديل المخطط v1.7" — `kobo_sync_conflicts.visit_id` becomes `me_visit_id` (FK `me_visits`).
  - "زوار محذوفون" — a visit visitor whose desktop user was deleted is kept under the city's placeholder user (`legacy_user_id` 0, disabled, no roles).
  - "تواريخ Kobo واللقاءات" — `created_at`/`updated_at` of `kobo_submissions` and `profession_meetings` come from the source.
  - "خارج الخدمة" — an out-of-service user (role 6) gets no role and no capability.
- **Also recorded in this version** (decided or found the same day, no column change):
  - Lists merge only when name, parents and every transferred attribute are equal (the user approved the fix and asked to be consulted on obstacles).
  - A visit answer of value 0 is transferred (the earlier importer dropped it; this restores the "one row per answered question" rule).
  - An empty source file keeps its attachment row without a stored file and records `file_empty`.
- **Checklist per beneficiary** (user, 25 November 2026): the checklist belongs to the person; the website shows and records one for each beneficiary of a project. No schema change.
- **Databases built before v1.7:** migration `2026_11_25_000107` renames the conflict column; list, opinion, visit-answer and staff corrections need a new transfer.
- **Approved SHA-256:** `6379fa328bcdd6e88d5511807a8bd91eeec536979a3e2e100a84f3daf22bb146`, covering [unified-schema-v1.7.json](unified-schema-v1.7.json) (157 tables, 1,751 columns).

## Addendum v1.8 — one spelling for the current-job flag

- **Approved by the user:** 26 November 2026, choosing "توحيدها عند النقل" in the session's question. The JSON and its SHA were generated afterwards.
- **What it changes:** transfer rule `yes_no` on `person_work_experiences.status` (desktop `Yes`, `No`, `NO` → `yes`, `no`). No table or column changes. A new transfer is needed.
- **Same day, website rules (no schema change):** a stored checklist "Yes" without its desktop detail stays savable and is asked for only when newly recorded ("الإلزام للجديد فقط"); the monitoring visit result keeps being recalculated from the current marks ("إعادة الحساب كما هو").
- **Approved SHA-256:** `5bfa8420088da1e6fab4ad42bd1f7cf589447877f2dcc6799300c9fafb230bf9`, covering [unified-schema-v1.8.json](unified-schema-v1.8.json).

## Addendum v1.9 — saved reports of the Reports page (X6.3, task R4a)

- **Approved by the user:** 1 December 2026, with the words "نعم، أعتمده": the `reports` table exactly as presented in [reports-plan.md](../x6-simple-ui/reports-plan.md) §3, with its four rules. `database/schema/approved.php` declares v1.9.
- **Why:** `saved_views` holds the definition of one table and refuses free text; a report is a list of pages that includes text its author writes.
- **What it adds:** one table, `reports` (10 columns; 158 tables, 1,761 columns; v1.8 had 157 and 1,751): `account_id` (FK `web_accounts`), `name` (160), `template_key` (32, optional), `params` (JSON), `pages` (JSON), `is_shared`, `lock_version`, `created_at`, `updated_at`. Unique (`account_id`, `name`); index (`is_shared`). No transfer source (it starts empty). Nothing existing changes.
- **Rules approved with it:**
  1. A shared report is seen, read only, by whoever has the Reports page, with the figures of their own cities and permissions, and they may copy it. Only the owner changes or deletes it.
  2. Text is stored as written; saving is refused when it holds an 11-digit number (national number) or a mobile number.
  3. Creating, changing, deleting and downloading are recorded in the audit log.
  4. Single pivot tables stay in `saved_views`.
- **Privacy and city scoping:** `pages` holds author text and data definitions only, never computed values or records. No `city_id`: values are computed at view time.
- **Tooling note:** a table may declare `fk_index: false` (passed through by `build-schema.php`, honoured by `generate-migrations.php`), so `reports` gets no index beyond the approved ones: the unique (`account_id`, `name`) serves its foreign key. v1.8 regenerates byte-identical (SHA unchanged).
- **Approved SHA-256:** `ad4b7c778a28edce298bf483ef8c067f33220673e3248965e4a77c01eb5acf34`, covering [unified-schema-v1.9.json](unified-schema-v1.9.json).
- **What this allows:** the migration, model and code for saved reports follow v1.9 without asking again. No other table, column or index change is approved.

## Addendum v1.10 — project strength assessment (X9, merge of the Strength tool)

- **Approved by the user:** 4 December 2026, with the word "موافق", on the table `project_strength_assessments` with the columns presented in chat (first in principle on the plan, then on the final columns after the currency choice was added and new/existing was left to the project file).
- **What it adds:** one city table, one row per project (unique `project_id`): ten answer columns holding fixed keys, `currency` and `exchange_rate` as on loans, six amounts, `rules_version`, `lock_version`, `strength_uuid` (the id of a record moved from the old Strength database), and the accounts that created and last changed the row.
- **Not stored:** owner name, trade, project number, neighbourhood and new/existing (read from the project file); the score, status, risks and recommendations (computed from the answers with the rules of `config/strength.php`).
- **Approved SHA-256:** `9216ce142633d7d40cabb2a235c92875e104b62a511ceddd036bc032de40822d`, covering [unified-schema-v1.10.json](unified-schema-v1.10.json).
- **What this allows:** the migration, model and code of X9 follow v1.10 without asking again. No other table, column or index change is approved.

## Addendum v1.11 — "My desk" layout (X11)

- **Approved by the user:** 8 December 2026 ("موافقة على جدول مكتبي، كمّل"), on the table `desk_layouts` presented in chat.
- **What it adds:** one staff table, one row per account (unique `account_id`, FK to `web_accounts`): `layout` JSON, an ordered list of `{key, hidden}` where a key names a card, a saved view/report id or a followed project id, and the two timestamps. No `city_id` and no personal data; the list is checked against the account's permissions on every read.
- **Difference from what was presented:** the presentation said the foreign key deletes in cascade; it restricts, as every foreign key of this schema does.
- **Approved SHA-256:** `4c34355bf3a1cf23bc385c99d9e5271880ccedf87d5a31d6a028b33f5849bfc8`, covering [unified-schema-v1.11.json](unified-schema-v1.11.json).
- **What this allows:** the migration, model and code of X11 follow v1.11 without asking again. No other table, column or index change is approved.

## Addendum v1.12 — social media training on the Checklist

- **Asked for by the user:** 11 December 2026 ("تدريب سوشل ميديا اي متل الاداري حاليا"), answering the question whether it takes the shape of the management training.
- **What it adds:** five optional columns on `checklists`: `has_social_media_training`, `social_media_trainer`, `social_media_training_place`, `social_media_training_date`, `social_media_training_result`. No desktop source. Existing databases get them from `2026_12_11_000112_add_social_media_training_to_checklists`.
- **SHA-256:** `ede9b105723193f313071d8ba13318753c2858d48a2b0859426a9ddfcaf734b1`, covering [unified-schema-v1.12.json](unified-schema-v1.12.json).
- **What this allows:** these five columns only.

## Addendum v1.13 — the website story of a project

- **Approved by the user:** 11 December 2026 ("موافق، ابني التبويب"), after the table was narrowed to what no other table holds.
- **What it adds:** one table `website_stories`, one row per project: story, suffering, skills, latitude, longitude, website governorate, status, return note, sent date.
- **SHA-256:** `b13884515beffa7c36dd3bbb215813c20f6f8a53d158220de4c5a75a98c1ad13`, covering [unified-schema-v1.13.json](unified-schema-v1.13.json).
- **What this allows:** this table only. A database view for the website to read is not part of it.

## Addendum v1.14 — follow-up path, team agenda, queues, funding tranches and complaints (X13)

- **Approved by the user:** 14 December 2026 ("موافق، ابدأ"), on the plan `docs/planning/x13-follow-up-and-agenda/plan.md` that lists every table and column.
- **What it adds:** the column `projects.responsible_account_id` (existing databases get it from `2026_12_14_000114_add_responsible_account_to_projects`) and twelve tables: `follow_steps`, `project_follow_steps`, `legal_queue_items`, `funding_tranches`, `logistics_queue_items`, `activity_kinds`, `activities`, `activity_assignees`, `monthly_targets`, `monthly_report_notes`, `complaints`, `complaint_replies`.
- **SHA-256:** `79c0be9272ea98910c1577d1644e925c78e2427fb369df0f39ab73cb1042577c`, covering [unified-schema-v1.14.json](unified-schema-v1.14.json).
- **What this allows:** these tables and this column only. `project_tasks` and `task_definitions` are unchanged until the old task board is removed by a later decision.

## Addendum v1.15 — Restored Items (X14)

- **Approved by the user:** 15 December 2026, explicitly: "موافق على الملحق، تابع التنفيذ", after presenting [the physical schema proposal](../x14-restored-items/schema-proposal.md).
- **What it adds:** two city tables, `restored_items` (recovery lots) and `restored_dispositions` (partial sale, free handover or destruction), with the exact fields listed in that proposal, including `request_hash` alongside `operation_key`. `source_disposition_id` preserves later recovery from an existing receiving project. `import_key` and `source_refs` reserve stable provenance for the final approved historical import.
- **Existing-table change:** one column `purchases.is_historical BOOLEAN NOT NULL DEFAULT false`; historical purchase prices remain nullable. No loan, payment, disbursement or income row is created by recovery, disposition or this migration.
- **SHA-256:** `79790e65956cafa4dca0a71303748f86eaf023f549df5b65be17e4f5e67d3cc4`, covering [unified-schema-v1.15.json](unified-schema-v1.15.json): 175 tables and 2,001 columns. The canonical schema builder reports no validation errors.
- **Migration:** `2026_12_15_000115_create_restored_items_and_dispositions` adds the purchase column and both new tables, then installs the circular back-reference after both exist. Earlier deployed migrations are unchanged.
- **What this allows:** implementation, migrations and checks for these two tables and this column. It does not approve any other schema change or the production import of historical Excel rows; that remains the final separate phase after mapping and dry-run acceptance.

## Addendum v1.16 — Visitor mapping to accounts (X13.4)

- **Requested by the user:** 16 December 2026, after the question whether to add `checklist_members.account_id`: "اعطني جدول اذا ماعرفت تربط الاشخاص ب checklist members ب web users مشان نعمل mapping وخلص بتصير بتستعمل web users ... لازم ننسخ الاسماء للويب يوزر ونضيف هالشي بصفحة انشاء اليوزرات" (names must not print in English).
- **What it adds:** two nullable columns and no table: `checklist_members.account_id` (FK `web_accounts`: the account that matches this visitor) and `web_accounts.display_name_ar` (the person's Arabic name for printed papers; copied from the matched member and typed on the create-account and edit pages). Existing databases get them from `2026_12_16_000118_add_visitor_mapping_columns`.
- **SHA-256:** `e41ed513eb3888b87fb39071e3562aab17575a7dcf0ae396b6af490bf795a7d4`, covering [unified-schema-v1.16.json](unified-schema-v1.16.json): 175 tables and 2,003 columns; the canonical builder reports no validation errors.
- **What this allows:** these two columns and the reviewed mapping command only. Old `checklists.*_visitor_id` values keep pointing at `checklist_members`. Passwords are never read or changed.

## Addendum v1.17 — Website story export view (X12)

- **Requested by the user:** 17 December 2026, answering the question whether to build the view for the dashboard: "ابنيه للفيو" (build it for the view).
- **What it adds:** no table and no column. One read-only database view, `website_story_export`: one row per website story in the state `sent`, with the project's city code, number and website governorate, project name, the beneficiary's name parts, birth year and family size, category and donor (Arabic and English), the project state and whether it is funded, the funding date, the story and skills (Arabic), the coordinates, and the sent and last-change dates. No national number, mobile, address or attachment is in it.
- **Data rule decided with it:** the story and the hardship are one field. The migration joins `website_stories.suffering` to the story and empties it; the column stays.
- **SHA-256:** `17a1916717a3a26d1ff5d93148e7a68ec23de3b22be185f20980327383746c06`, covering [unified-schema-v1.17.json](unified-schema-v1.17.json): 175 tables and 2,003 columns; the canonical builder reports no validation errors.
- **What this allows:** the view and its migration `2026_12_17_000119_create_website_story_export_view`. The dashboard's database user gets `SELECT` on the view only, granted by the operator; the micro application never writes to the website database.

## Addendum v1.18 — Dynamic instalments and collective waivers (X15)

- **Requested and approved by the user:** 17 December 2026, after the proposal in [x15-installments/plan.md](../x15-installments/plan.md): "غير ذلك موافق على الخطة. نفذ". Decided with it: no message table; beneficiaries' mobile numbers are exported to Excel (leading zero kept, one number per row) and the file is e-mailed to an address typed in the waiver (IT, who forward it to the external message service).
- **What it adds:** five optional columns on `loan_installments` (`adjustment`, `kind`, `origin_id`, `original_due_on`, `waiver_id`) and one table `installment_waivers` (city). No mobile or national number is stored in either. Existing databases get them from `2026_12_17_000121_add_installment_adjustments`.
- **SHA-256:** `b0efdaaa886955d8541bef0d329ae479dc0a747d48433fe095934cd6dc753aa2`, covering [unified-schema-v1.18.json](unified-schema-v1.18.json): 176 tables and 2,027 columns; the canonical builder reports no validation errors.
- **What this allows:** these columns, this table, their migration and the services and screens of X15. It does not approve a message-sending provider.
