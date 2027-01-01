# X17: every screen of the site, and when it changes

Rule: no screen is left in the old look. `node coverage.mjs` (in this folder) compares this file with the page addresses and the view files in the code and fails when one is missing here. Run it at the end of every stage, and add new screens to the table when they are created.

State: `[ ]` old look · `[~]` new look built, not accepted · `[x]` online and checked (roles, AR/EN, phone / tablet / desktop, light and dark).

"Drawn" = the mockup shows it. "Not drawn" = the content and the fields stay as they are and take the new frame, sizes and colours; a different layout is shown to the owner first.

## Stage 1: frame, sidebar, Today, project follow-up

Online since 29 December 2026 (`e9aa3f1`), checked there as manager. The rows stay `[~]` until accounts of other roles are checked online.

| State | Screen | Address (route) | View files | Drawn |
|---|---|---|---|---|
| [~] | Page frame: header, sidebar with six groups, phone bar, tabs, back button, colours, sizes, one row height | all pages | `components/layouts/hc`, `partials/nav-link`, `partials/section-tabs`, `components/hc/*`, `components/ui/*`, `partials/pwa-head` | yes |
| [~] | Today (replaces My desk; saved arrangements and pins stay in the database); with the changes of 29 December: late work on top, today's activities, chart of funded projects | `home` | `home`, `my-desk`, `desk/*`, `desk-pin`, `desk-view-pin` | yes |
| [~] | Project follow-up: my steps first, files per step; with the columns "waiting now" and "since" of 29 December | `follow.index`, `tasks.board` (redirect) | `follow-board`, `step-confirm`, `partials/proof-window`, `task-board` (unused) | yes |
| [~] | New (menu) and add on a project | `quick-add` | `quick-add`, `project-picker` | yes |

## Stage 2: the list and statistics screen, for projects and money

Requests with their data sources, statistics and the project file (stage 5): online since 29 December 2026 (`8447a10`), checked there as manager; `[~]` until other roles are checked online.

| State | Screen | Address (route) | View files | Drawn |
|---|---|---|---|---|
| [~] | All requests, and the data sources of its section | `explore.index`, `projects.index` (redirect) | `explore-page`, `explore/*`, `all-data`, `smart-search/*`, `components/list/*`, `components/hc/list-bar`, `components/hc/filter-bar`, `components/hc/col-filters`, `components/hc/column-picker`, `partials/filters-style` | yes |
| [~] | Loans and instalments | `finance.loans`, `finance.payments`, `finance.analysis` (redirect) | `loans-list`, `payment-schedule`, (old tabs file removed 30 December) | yes |
| [~] | Purchases | `finance.purchases` | `purchases-list` | yes |
| [~] | People and families, lists | `families.index`, `people.index` | `families-index`, `people-index`, `people/_tabs` | yes |
| [~] | Statistics and chart of a list | `analyze`, `reports.summary` and `statistics` (redirects) | `pivot-workbench`, `partials/pivot-*`, `partials/stat-table`, `report-summary` (unused) | yes |

## Stage 3: the other lists, and the one search box

| State | Screen | Address (route) | View files | Drawn |
|---|---|---|---|---|
| [~] | One search box (names, numbers, questions, screens) | header of all pages, `search` (redirect) | `command-palette`, `livewire/partials/palette-start`, `ask-box` | yes |
| [~] | Checklist list | `checklists.index` | `checklist-list` | yes |
| [~] | Project strength list | `strength.index` | `strength-list` | yes |
| [~] | Projects map | `map.index` | `map/index` | sketch |
| [~] | Attachments | `attachments.index` | `attachments-index` | yes |
| [~] | National number check | `people.national` | `national-check` | yes |
| [~] | Official papers, library | `papers.index` | `paper-library-list` | yes |
| [~] | Waivers | `waivers.index` | `waivers-page` | yes |
| [~] | Funding tranches | `funding.index` | `funding-page` | yes |
| [~] | Lawyer queue, logistics queue | `legal-queue.index`, `logistics-queue.index` | `queue-page` | yes |
| [~] | Executive files | `executive.index` | `executive-files-list` | yes |
| [~] | Restored items | `restored.index`, `restored.preview` | `restored-items-list`, `restored-items/preview` | yes |
| [~] | Visits: schedule, results, statistics | `visits.schedule`, `visits.results`, `visits.statistics` | `visit-schedule`, `visit-results`, `visitor-statistics`, `components/hc/visits-hub` | yes |
| [~] | Visit forms list | `kobo.index` | `kobo-index` | yes |
| [~] | Special cases | `special-cases.index` | `special-case-list` | yes |
| [~] | Profession meetings and their statistics | `meetings.index`, `meetings.report` | `profession-meeting-list`, `profession-meeting-report` | yes |
| [~] | Complaints | `complaints.index` | `complaints-page` | yes |
| [~] | Agenda | `agenda.index` | `agenda-page` | yes |
| [~] | Monthly plan and report | `plan.index` | `plan-page`, `agenda/calendar`, `agenda/rows` | yes |

## Stage 4: reports

| State | Screen | Address (route) | View files | Drawn |
|---|---|---|---|---|
| [~] | Reports: ready questions, start from scratch, saved reports | `reports.documents`, `ready-reports` | `reports-page`, `reports-page/*`, `reports/ready` | yes |
| [~] | My report (the basket), one document | `reports.basket` | `reports-page` (opened on the basket) | yes |
| [~] | Downloads page | `data.downloads` | `components/hc/data-hub` | no |

## Stage 5: record pages and entry forms

| State | Screen | Address (route) | View files | Drawn |
|---|---|---|---|---|
| [~] | Project file, with its follow-up path | `projects.show` | `projects/*`, `project-next-step`, `project-needs`, `project-follow-path`, `project-lifecycle`, `partials/lifecycle-history-item`, `website-story-panel`, `components/project/copy`, `components/project/step`, `project-elsewhere`, `attachments-panel`, `partials/attachment-drop-zone` | partly |
| [~] | Application, new and edit; annex | `applications.create`, `applications.edit`, `applications.annex` | `application-form`, `application-drafts`, `project-annex`, `applications/_grid`, `applications/_person-fields`, `components/form/*` (the shape of all these pages) | no |
| [~] | Person: file, new, edit, identity review, ID image | `people.show`, `people.create`, `people.edit`, `people.identity` | `person-form`, `person-details`, `identity-review`, `people/*` | no |
| [~] | Family file | `families.show` | `family-panel`, `people/family` | no |
| [~] | Checklist form | `checklists.show` | `checklist-form`, `checklists/_*` | no |
| [~] | Strength assessment | `strength.show`, `strength.appendix` | `strength-form`, `strength/appendix` | no |
| [~] | Project finance | `finance.show` | `project-finance`, `finance/_loan-form` | no |
| [~] | Project purchases | `purchasing.show` | `project-purchases` | no |
| [~] | Executive file | `executive.show` | `executive-file-editor` | no |
| [~] | Visits of a project; visit and M&E forms | `visits.hub`, `visits.show`, `visits.me.create`, `visits.me.show` | `project-visits`, `visit-form`, `me-visit-form`, `partials/visit-question`, `visits/_facts` | no |
| [~] | Kobo visit form | `kobo.visit.create`, `kobo.visit.show` | `kobo-visit-form`, `partials/kobo-field` | no |
| [~] | Special cases of a project | `special-cases.project` | `project-special-cases` | no |
| [~] | Restored items: add, record, several at once, of a project | `restored.create`, `restored.show`, `restored.batch`, `restored.project` | `restored-items-editor`, `project-restored-items`, `restored-items/*` | no |
| [~] | Profession meeting form | `meetings.create`, `meetings.show` | `profession-meeting-form`, `partials/meeting-*` | no |
| [~] | Data of the papers: contracts, sales, purchase, project | `applications.deeds`, `applications.sale-contracts`, `applications.purchase-data`, `applications.paper-data`, `papers.review` | `components/papers/entry`, `papers/deed`, `papers/data`, `papers/purchase-data`, `papers/review` | no |

## Stage 6: administration, account, offline, messages

| State | Screen | Address (route) | View files | Drawn |
|---|---|---|---|---|
| [~] | Accounts and permissions | `admin.accounts.index`, `admin.accounts.new`, `admin.accounts.show`, `admin.staff`, `admin.tasks` | `admin-accounts-list`, `admin/*` | list only |
| [~] | Audit log | `admin.audit`, `admin.audit.desktop` | `admin-audit-list`, `admin-audit-desktop-list` | yes |
| [~] | Lookups | `lookups.index`, `lookups.show` | `lookup-editor`, `lookups/index` | yes |
| [~] | Paper settings | `papers.settings` | `papers/settings` | no |
| [~] | Notices, and sending one | `notifications.index`, `notifications.create` | `notification-list`, `staff/*` | bell only |
| [~] | My account: password, e-mail | `account.password`, `account.email` | `account/*` | no |
| [~] | Sign in, forgot, reset | `auth.login`, `auth.forgot`, `auth.reset` | `auth/*`, `components/layouts/auth` | no |
| [~] | Visits filled offline | `offline.visits` | `offline/*`, `components/layouts/offline` | no |
| [~] | Error pages, component catalogue, e-mails | `design` | `errors/*`, `components/error-page`, `design`, `mail/*`, `components/mail-layout` | no |
| [x] | Staff guide (owner, 1 January 2027) | `guide` | `guide/*`, `components/guide/pic` | no |

## Stage 7: final sweep

Every row above is `[x]`; unused old views and styles are removed only after the owner's approval; the guide for staff is updated.

## Not changed

- **Printed papers and files.** Contracts, forms, receipts and exports keep their official form: `applications.print`, `applications.file`, `applications.paper`, `applications.finance-paper`, `applications.purchase-paper`, `applications.deeds.print`, `applications.sale-contracts.print`, `checklists.print`, `strength.print`, `kobo.visit.print`, `meetings.print`, `meetings.report.print`, `meetings.word`, `legal-queue.print`, `papers.download`, `papers.original`, `attachments.file`, `reports.document`, `reports.saved.document` and every `*.export`; views `papers/*`, `components/paper/*`, `applications/print`, `checklists/print`, `kobo/print`, `strength/print`. They are only checked: same output before and after.
- **Technical addresses:** `pwa.manifest`, `offline.forms`, `offline.pack`, `offline.session`, `data.all`, `data.list-export`, `meetings.report.interests`.
