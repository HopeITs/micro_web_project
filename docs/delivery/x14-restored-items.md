# X14 — Restored Items delivery evidence

## Behavior

The Restored Items list is part of Micro Web. Staff search an existing project or beneficiary, select purchased materials or add missing historical purchases, and recover several materials in one transaction. Historical unknown prices stay null. Missing historical purchases are visibly marked and excluded from new financial/legal autofill.

Recovery lots keep separate quantities for stock, sales, free handovers and destruction. Partial dispositions cannot exceed availability. Paid or free handover can reference an existing project in another permitted city; subsequent recovery links to that handover and the original purchase. Project pages show materials recovered from and received by the project. Original-city beneficiary/invoice details remain protected from other-city-only readers.

Manager/administrator, data entry, financial and logistics use city-scoped restored permissions. Legal and guest are not granted them. Existing purchasing permissions are unchanged. Currency is SYP or USD; values remain tracking-only and do not write loans, instalments, disbursements or income.

## Physical changes and implementation map

- Approved schema v1.15: `restored_items`, `restored_dispositions`, `purchases.is_historical`; additive migration `2026_12_15_000115_create_restored_items_and_dispositions`. Earlier migrations are unchanged. Approval is in `docs/planning/m1/schema-approval.md`.
- `app/Services/RestoredItems`: transactional business rules, reviewed-manifest import, and read-only XLSX candidate review.
- `RestoredItemsController`, `RestoredItemsList`, `RestoredItemsEditor`, `ProjectRestoredItems`, `RestoredItemsDataset`, two city models and Blade views under `restored-items` implement the list, export, batch operations, creation and detail/project views.
- Existing integrations: city capabilities/roles, audit event registry, navigation, project workspace, purchasing list/grid and purchase edit/delete guards, financial/legal autofill, and count-cache invalidation.
- Arabic/English labels and the standard list components, filters, columns, pagination, sorting and export are reused. Natural-language Ask is deferred for this dataset; ordinary search and filters work.

## Checks completed locally

- Build passed; 188 JavaScript tests and the general PHP Unit suite (468 tests, 26,812 assertions) passed earlier in this session.
- Restored scenario/import/schema + purchasing/list baselines: 45 tests passed, 743 assertions.
- After live UI review and the cache-counter regression fix: restored scenarios + financial papers + finance + legal papers + count cache: 46 tests passed, 581 assertions. This includes actual XLSX stream/ZIP validation and the all-tab counter changing after a new recovery.
- Workbook review tests: 2 passed, 12 assertions. Original Excel was read only. Private report accounts for 993 candidate source rows in 556 identity-occurrence groups, not a confirmed distinct-material count; all raw values/source references and conflicts remain available for review.
- Fresh SQLite migration, populated recovery → handover → re-recovery chain, rollback and re-up smoke passed. The original purchase survived rollback.
- PHP lint, targeted Pint and diff checks passed; Blade compilation passed.
- Browser on an isolated synthetic SQLite preview: Arabic list/detail/create, actual missing-purchase recovery save, actual cross-city free handover and zero remaining balance, valuation save, English phone detail (390 px), English phone/tablet list (390/820 px), financial/logistics access and guest 403 checked. A browser download-event wait timed out; XLSX content is verified by the automated export scenario instead.
- Browser review caught and fixed stale cached all-tab counts. Valuation fields now show an explicit currency choice for unknown historical currency; form labels are associated with their inputs. Unavailable purchase options cannot be selected.
- Additional English phone creation check (390 px) covered project lookup, unavailable purchase choices and blank-name rejection. The error summary now deduplicates identical messages; its browser recheck passed, and the fresh list showed four rows with an all-tab count of four.

## Deployment and historical import

Status: implementation pushed and deployed through `a2e4924`; online database/HTTP checks passed. Signed-in online acceptance remains open: browser access became unavailable in this chat after reconnect. Local browser evidence does not substitute for that acceptance.

Before deployment, a private database backup was made and `gzip -t` passed: `~/private/mp-before-x14-20261215-143029-33980d.sql.gz`, SHA-256 `a75d475c91e185b57eb196e28856ac7b2d28bbc13802a25b27288e6a43068e15`. Financial-table counts/hashes were captured privately for comparison after migration.

A fresh pre-activation backup also passed `gzip -t`: `~/private/mp-before-x14-20261215-153656-8e2884.sql.gz`, SHA-256 `7f690aec39524f39bff78f2741783acee275265da611f9af44a760ba0ddd3bfa`. The approved migration ran in batch 8 on MySQL; both new tables and `purchases.is_historical` were verified. Role synchronization added 218 grants, removed none, and a repeated dry-run proposed zero changes. Restored tables remain empty: no historical or synthetic business rows were added online. Loans (3,129), installments (53,863) and disbursement requests (0) retain their exact pre-activation hashes. Config/routes/views were cached. AR/EN login pages return 200 and both protected restored routes return 302 to their language's login page. The current daily server log contained zero ERROR entries when checked after activation. Existing compiled assets were newer than the feature templates.

Historical import is the final separate phase. `restored:review <xlsx>` writes a private candidate report only. `restored:import <reviewed-manifest.json> --account=<id>` is read-only by default; writing requires `--write --approval-sha=<exact approved file hash>`. It validates registered projects, quantities, currencies, chain references and stable provenance, and refuses duplicate/tampered identities. An import manifest must be reviewed; the raw candidate report is deliberately not an import manifest.

No real historical rows have been imported. Quantity units, currency/price basis and conflicting source values are not invented. The deferred financial-integration reminder is separate from implementation and waits for online completion.

Read-only production project matching found 536 candidate groups with an existing project in the stated city. The remaining 20 initial groups (21 source rows) contain only a city cell and are classified privately as non-material rows; none is an unregistered material project. This is number/city matching, not identity acceptance: 121 beneficiary-name comparisons and 337 groups with differing source values still require review. Currency cell formats are generic; three explicit dollar mentions do not establish a default for other rows. The private classification and matching reports retain the source references; they are excluded from Git.

Further private semantic review proves 337 numeric Excel date values equivalent to paired ISO dates in the same field/material, retaining both references. After this comparison, 237 groups still have at least one semantic difference, including 47 date-field conflicts and 204 state conflicts. Of 59 receiving-project references, 44 have consistent suggestions and 15 remain partial/unresolved; suggestions still need acceptance. Quantity review found 65 explicit numeric suggestions, three ambiguous composite units and 468 groups without explicit quantities. No default quantity, currency, price basis or status priority has been applied.

Owner follow-up, 15 December: use explicit description quantities and otherwise 1, keeping composite units for review. Currency and price basis vary by row and require a review list. Do not select the city-sheet state automatically: present every conflicting state for review. Private review files are being updated to these decisions; no production import is authorized by these rules alone.

Private review lists now contain all 204 state conflicts, 396 groups with price/amount values, 140 groups without values under financial headers, and 536 quantity proposals (468 default-one, 65 explicit, three ambiguous). The original workbook remains unchanged. The isolated full-suite environment initially omitted the Arabic default from `.env.example`; `phpunit.xml` now declares Arabic explicitly. Three previously failing parser/export checks passed with the correct locale (118 assertions); remaining failed cases are being rechecked separately, without repeating the full suite.

Final verification follow-up: the original full-suite process was interrupted after 1,044 captured progress results. With Arabic explicitly set, 31 of 37 selected failures passed (497 assertions across that run); the five BackButtonScenarioTest failures were reproduced in the pre-X14 `b5247db` snapshot. An identity-engine case subsequently passed in the serial remainder run. The remainder executed 235 tests / 5,325 assertions, with one X14 failure: four missing audit-event labels. That was fixed in `42a5ca9`; the focused translation test passes in both languages (one test / two assertions), and the labels were verified through the live application after deployment `02b242f`. The forty data-provider cases excluded by the exact-name filter then passed (40 tests / 80 assertions). The remaining-case run and failed-case rechecks are complete; the five reproduced pre-X14 back-button failures remain open. A clean full-suite pass is not claimed.

The requested owner-review workbook is available privately at `storage/app/private/restored-items-review/restored-items-owner-review.xlsx`: Arabic guide, six review sheets, source references, filters/frozen headings and yellow blank decision fields. Artifact-tool validation confirms sheet counts 204 / 396 / 536 / 15 / 47 / 121 and all owner decision fields blank. No review data is in Git or a connected cloud canvas.
