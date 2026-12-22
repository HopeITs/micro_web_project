# X9: project strength score (merge of the Strength tool)

Approved by the owner on 4 December 2026.

## Source

`git@gitlab.com:hope-center-group/Micro-Project-Strength.git`, branch `main` (read at `f73c917`, 4 Dec 2026). A separate React 19 / TanStack Start / Node tool with its own MariaDB database (`users`, `sessions`, `beneficiaries`, `beneficiary_audit_log`). Staff enter a project's figures in six steps; the tool computes a strength score out of 100 on 13 axes, a status (excellent, good, fair, weak, risk), risk reasons, recommendations, an A4 report and an appendix that explains the formulas. The report also shows how many funded projects share the trade and the neighbourhood, from a static Excel file of 636 Aleppo projects.

The tool is rebuilt inside this site with Laravel, Livewire and Blade. No React code is moved; the rules, the wording and the shape of the report are.

## Owner decisions (4 December 2026)

1. The manual project analysis (10 marks) is removed and not wanted; it is not brought back. The automatic analysis of the checklist stays. The strength score is an addition.
2. An assessment belongs to a project registered in this site, one per project, edited in place; every change goes to the audit trail.
3. It works in all five cities.
4. Entering and editing: accounts that enter application forms, checklists or visits in the city (`applications.manage`, `assessments.manage` or `visits.manage`). No new capability. Viewing and printing: whoever may see the project.
5. Owner name, trade, project number, neighbourhood and new/existing are read from the project file and not stored again.
6. Place status and debts are offered from the project file and edited inside the assessment only; the project file does not change.
7. The currency is chosen on entry, as on the loan form.
8. The Strength database holds real assessments, all of Aleppo; they are moved. The owner hands over the database on Monday 7 December 2026. **Superseded on 22 December 2026:** the owner was told it is test data; nothing is moved and X9.6 is closed.
9. The scoring rules still change until Monday 7 December 2026; the owner will say when they are final. Weights and limits live in one config file, and the engine is compared with the source repository again after that.

## What is read from this site

| Strength field | Here |
|---|---|
| owner name | `people` through `project_applicants` |
| project name (trade) | `projects.career_id` → `careers` |
| project number | `projects.project_number` |
| neighbourhood | `projects.street_id` → `streets`, with `city_id` |
| new / existing | `projects.project_subtype_id` → `project_subtypes` (shown as it is; the rules do not use it) |
| place status | suggestion from `projects.place_type_id` → `asset_types` |
| debts | suggestion from `project_applicants.has_debts`, `debts_amount` |
| funded projects of the same trade and neighbourhood | counted live from `projects` and `project_state_history` (funded states of `FinanceService::FUNDED`) |
| accounts, sessions | this site's accounts; not moved |
| audit log | `account_audit_events` |

## Tasks

| Task | What |
|---|---|
| X9.1 | Schema addendum v1.10: one table `project_strength_assessments` |
| X9.2 | Scoring engine `app/Services/Strength/StrengthScoring.php`, rules in `config/strength.php`, parity test against the source engine |
| X9.3 | Assessment form on the project page (`app/Livewire/StrengthForm.php`, `app/Services/Strength/StrengthService.php`) |
| X9.4 | A4 report and the appendix page, Arabic and English |
| X9.5 | List on the list standard, Excel export, a source of the data page |
| X9.6 | Move of the Strength assessments: match by project number in Aleppo, check by name and trade, private review list for the rest |
| X9.7 | Tests, push, deployment, check online |
| X9.8 | The old Strength site is stopped after the owner accepts the merged version |

Amounts: the food-basket axis compares the monthly net profit with limits in US dollars; with another currency the profit is converted with the entered exchange rate first. The other axes are ratios.
