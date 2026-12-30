# X17: one result, one screen (proposal, 23 December 2026)

Status: **approved by the owner on 28 December 2026; building starts with stage 1.** Every screen and its state: [screens.md](screens.md). The look before X17 is kept on the branch `design-before-x17`.

Requested by the owner on 23 December 2026: the team finds "My desk", the reports page, the search and filter pages and the sidebar complicated; the desktop program showed everything simply. Propose screens and a way of working that let each user reach all information and build reports and statistics without a programmer.

## Mockup

`mockup.html` with `mockup.css`, `data.js`, `follow.js`, `app.js`. All names and numbers are invented (fixed seed). `node build.mjs <output.html>` writes one self-contained file.

## What was found on the current site

Measured as administrator at 1440×900 on synthetic data: 32 sidebar items; "All requests" shows 77 controls and its first row starts at 556 px.

AI agents acting as staff tried 11 tasks (finance, data entry, manager, monitoring): 3 completed. They are not staff, so the numbers show direction only. Faults worth fixing whatever is decided:

- The global search listed another person's actions first, and Enter opened the wrong file.
- A question in plain words was silently answered with a different question.
- The report element "funding per year" gave wrong or empty output, and this was exported to Word.
- "Funded" gave 90 or 110 on the same data, depending on the screen.
- Going back after opening a number lost the report.

## The idea

1. One screen for all records: "I want to see" (the desktop's "Search By"), a few conditions, "+ another condition", ranges and "all except".
2. The title is a sentence made of the conditions; each part can be changed or removed there.
3. List and statistics are two looks at the same conditions. Every number and every bar opens its own list.
4. "Add to report" collects results in one document.
5. "Today" is a home page by role. The sidebar: see the second version below.
6. One search box shows what it understood, the number of results, and the words it did not understand.

## Second version (owner feedback, 23 December 2026)

The owner liked the shorter menu but found it cut too much: some things were hidden, permissions were mixed inside one door, and the ordered follow-up path (X13, from the Gabi project) was no longer visible. Changes:

- Sidebar: five daily items always visible (Today, Project follow-up, Agenda, Plan and monthly report, Reports), then six groups by kind of work: Requests and families, Finance, Legal, Logistics, Monitoring, Administration. 28 items for the administrator, against 32 today.
- Each item carries one permission, taken from `AccessRoles`, and shows only to its holders; "view only" is written beside items the role cannot change. The first version wrongly showed instalments to logistics, data entry and monitoring.
- Merged only: the two visits items, meetings with their statistics, "add on a project" inside "New", notices in the bell. The old task board has no item (owner, 23 December 2026: no longer wanted).
- Project follow-up is a full screen again: the 29 steps in their order and three phases, the role of each step, and the number of files standing at each step. A role ticks only its own steps. The same path is inside each project file.
- Suggestions drawn: files waiting for my step, where the files stand, pinned items. Not drawn: preview as another account, last opened files.
- In the mockup, quote and handover are given to logistics (plan of 14 December); the site leaves these two steps, and "told of the decision", without a role.

## Follow-up steps: done only with their record (owner, 23 December 2026)

The owner decided: the old task board goes; its done tasks are carried into the new follow-up path as done; a step may be marked done only when the thing it stands for is filled in (the first committee, for example, in the Checklist), and pressing a step opens that part.

State of the code on `rebuild` when this was decided (before the change deployed the same day, `de5c1cf`):

- The path already reads each step from its record (`FollowPath::proofs`), and the agenda already refuses "done" without the record and shows the small form (`ActivityProof`).
- The follow-up page does not: `FollowBoardPage::toggle` calls `FollowPath::set`, which writes a manual "done" with no check of the record and opens nothing. This is the gap to close, by using the agenda's window there.
- `follow:seed-from-old` carries the old ticks, but links only 9 steps. No run of it is recorded in the deploy log; in the local copy of the real data `project_follow_steps` is empty. Online state not checked.

Counts in the local copy (3 December 2026 data, read only), for the 15 steps that have an old task of the same meaning (the 9 linked, plus M1, M2, M3, MFinal, M5, "Story in English" and "Published on the website"): 22,210 done tasks on 3,256 projects. 13,274 already have their record; 8,936 do not, of which 2,912 are signed contracts, 3,015 English stories and 2,480 website publications. They would be carried as done with the source "old task board", so nobody is asked to fill them again.

Without a step in the new path: photographs and videos, purchases tasks, map location, French story, story checking, clearance. Their data stays in `project_tasks`.

Since then, on the site (reported by the session that did it; deploy log of 23 December 2026): "done" without a record is refused on the page and in `FollowPath::set()`, pressing a step opens its record window or its page, the English story and the publication are read from the hcsyria website, the old board is hidden, and its ticks are carried over (16,720 steps with the source "seeded"). Only the lawyer check has no record and is marked by hand.

### Two further rules (owner, 23 December 2026)

1. A step becomes done only when its record is really complete, not at the first partial entry.
2. When the record is complete, preferably ask whether to mark the step done.

In the mockup: a partial record is saved and the step stays open with "◐" and the list of what is missing; a complete record brings the question "mark it done?"; "not yet" keeps the record and leaves the step open with "؟". The responsible volunteer and the decision are not asked about: choosing them is the record. The two website steps cannot be marked by hand.

Decided by the owner (23 December 2026): when nobody answers the question, the step stays waiting for confirmation, as in the mockup. What completes each record was approved the same day (passed on by the session that builds it on the site; its words there: «فحص الخبرة اترك النتيجة اختيارية والباقي موافق نفذ»):

| Step | Complete when it has |
|---|---|
| Church opinion | the text |
| Key people | at least one person, with name and opinion |
| Shop visit, home visit | date and first visitor |
| Skills test | date, examiner, accompanying visitor; the result is optional |
| First and second committee | date |
| Told of the decision | date and who told them |
| Checklist print | printed from the system |
| Management course | date, trainer, place |
| Price quote | supplier, date, at least one item with its price |
| Contract | signing date |
| Disbursement order | request number and date |
| Legal papers scan | «سند أمانة» and «عقود وموافقات» |
| Financial papers scan | «فاتورة» |
| Handover protocol | receipt date and the «بروتوكول التسليم» attachment |
| Hold | the «حجز» attachment |
| Opening visit, M1, M2, M3, MFinal, M5 | the saved visit form |
| Arabic story | sent to the website |

Steps already done before this rule stay done, even when their old record is partial. The other session is building both rules on the current site.

## Follow-up screen made calmer, and reports from scratch (owner, 28 December 2026)

The owner found the follow-up screen crowded, asked that whoever is not the project manager sees first what waits for them, and found the role name under each step title hard to read. Before: ten buttons and tabs above the first file, four lines of similar weight in every column head, a ring around every step.

- "My steps" is the first view for every role except the manager: a list grouped by step, longest wait first, rejected files waiting to be told on top, one button per file. "All files" is one press away; the manager starts there.
- City and volunteer are inside one "Filter" button and show as removable chips. "Stuck" and "waiting to be told" are links in one sentence instead of tabs. Excel and the meaning of the signs moved below the table.
- The role is a band above the steps it carries out, once for neighbouring steps; the reader's own role is dark and its columns are tinted.
- The waiting step carries the number of days, red after 14; the "since" column is gone. (Changed by the owner on 29 December 2026: the columns "waiting now" and "since" stand beside the name, and all signs have one size.) Done steps are a plain tick. The old board's origin shows only inside the step's window.

Reports could only be started from a ready question, and "New report" opened an empty page. "Start from scratch" (about what, list or numbers, divided by what) is now in Reports and in the empty report; ready questions stay as the second choice.

The live site has neither change.

## Sixth version: every screen, and easier searching (28 December 2026)

The owner could not decide on the remaining screens because the mockup only named them. Every menu item now opens a working screen, with the fields, states and words read from the site (`lang/ar` and the Livewire lists); rows are invented (`more.js`, `screens.js`).

- Sixteen lists use the one list engine: agenda, Checklist, strength, attachments, executive files, lawyer queue, logistics queue, purchases, restored items, special cases, profession meetings, complaints, funding tranches, waivers, accounts, audit log. The next action is a button at the end of the row; roles that may only read have no buttons.
- Screens of their own: monthly plan and report, official papers (pick a project, see what its stage needs), map, national number check, lookups.

Ten suggestions for searching, **all ten approved by the owner on 28 December 2026** ("أعتمد العشرة كلها"): press a value in a cell to show only it or hide it; an empty result names the condition that emptied it; ready periods beside dates; last conditions offered on return; files opened lately; screens and new record types in the one search box; next and previous inside a file; one action on several rows with undo; a calendar with the same conditions; links from a project file to its rows in the other screens.

The approval covers the two that are wider than the site today: acting on several rows at once (the site has it only for restored items), and hiding a value from the cell. When built, an action on several rows must check the permission and the state of every row, apply the same record rules as a single action, and log each change. The approval is for these ten helpers; the decisions below are separate.

## Checked in the mockup

- Second tester: 10 of 11 tasks completed, one partial (bars of a compared chart opened a wider list). Fixed afterwards; the tester did not repeat the task.
- After the fix, 9,758 chart bars and table numbers were compared with the lists behind them: no difference.
- Second version: six roles at 1440 and 375 px, every menu item, phase and tab opened, no script errors, no instalment figures for roles without finance; 11,426 chart bars and table numbers equal their lists. The testers did not repeat their tasks on it.
- No sideways page scroll at 375, 768, 1024, 1280, 1366 and 1440 px, no script errors. The project table itself still scrolls about 80 px inside its frame at 1024 and 1280, and more at 768.

- Sixth version: six roles, every menu item, list and statistics, at 1440 and 375 px: no errors, no instalment figures without finance. 19,000 chart bars and table numbers equal their lists; "show only" plus "hide" equals the whole for 494 values; 18 calendar months, 219 plan and report numbers and 2,005 links from files equal their lists. Forms refuse missing data; undo restores the rows. A tick on a row also opened its file: found and fixed.

## Not checked

- Real staff have not tried it.
- Speed of live counts on the real data.
- Excel, Word, PowerPoint and PDF are only simulated; data entry screens are not redesigned; English is not in the mockup.
- The rest of the screens use invented rows; amounts, places and names there are examples. The map is a sketch, and printing, uploading and the national number check are simulated.

## Decisions of the owner

Answered on 28 December 2026:

1. **"Funded" (الممولة)** means every project that received money, whatever its state now: funded, finished, cancelled or closed (on the site these last three come only after funding), counted by funding year. The state "funded" alone is one press under the title, a choice in the state filter, or the words "حالة ممول فقط" in the search box. A short explanation shows under the title until the person dismisses it. Applies to search, reports and "Today".
2. The six groups of the sidebar and their names: approved.
3. Amounts: approved ("نعم مالية ومدير"). The loan amount for everyone who sees projects; paid, left and overdue only for finance and the manager.
4. The comfortable / compact rows button is removed. One row height (44 px, text at least 14.4 px, long text on two lines, the list never wider than 1,240 px).

5. Column filters open from the column name; the always visible row of boxes goes (replaces that part of the list standard of 4 December 2026).
6. Building on the site: approved ("نعم"), with the instructions: write the stages in the task board; keep the present look on a branch of its own; miss no screen; keep the data and the databases; check screen sizes and colours; start stage 1 in its own session.

Answered on 29 December 2026:

7. The next instalment column of the visit schedule stays hidden from monitoring.
8. The project finance page and the finance paper stay as they are: legal and the national viewer (`finance.view` only) still read paid, left and the instalments there. This is the exception to point 3.
9. The loan amount shows on the project file to everyone who sees the project, without `finance.view`; paid, left and late stay with finance and the manager.

Feedback after stage 6 on 30 December 2026, now rules for every list:

10. **State colours.** A state is a chip in the hue approved on 19-21 December, in light and dark, everywhere (`ProjectStatus::tone()`, `x-list.row-state`), never a grey icon alone.
11. **One place for the service buttons.** One row on every list, always in this order: search box with «اسأل», «+ شرط», then at the far end the view switch, the columns, and Excel last. Conditions are shown on a line of their own below, so no button moves.
12. **Tick boxes on every list** for who may export or act on rows. What the bar then offers works on the ticked rows only (`PicksRows`, `PicksForExcel`, `PickedRows`); a pick that cannot be read gives nothing, never the whole list.
13. **Smart search on every list**, over every field and value of its tables, except contact and sensitive fields (`AskSourceVocabulary`). While typing, the list says what it understood. A word that had a meaning keeps it.
14. Icons that explain themselves (the bell) carry no text.

Not a list of rows, so without tick boxes: the follow-up board (steps), the monthly plan, the lookup editor, the calendars.

## Rules for every stage

- **Data and database.** No migration and no data command belongs to X17. Saved rows, saved views, desk arrangements and pins stay. A stage that seems to need a schema change stops and asks the owner. Permissions, city scope, exports and calculations stay on the present engine. The two exceptions are decisions of the owner: the meaning of "funded", and paid / left / overdue only for finance and the manager (screens, statistics, reports and exports).
- **Going back.** `design-before-x17` is the code that was online before X17 (`89f0186`); nobody commits to it. Because the database does not change, the old look returns by code alone: revert the X17 merges on `rebuild` (this keeps later fixes), or build the site from that branch in an emergency. Any other work deployed after 28 December is not on that branch.
- **No screen forgotten.** `node coverage.mjs` must say "all covered", and the state in `screens.md` is updated with each deploy.
- **Old addresses keep working**, with their conditions (saved links, notices, bookmarks).
- **Sizes and colours.** Every screen at 375, 768, 1024, 1280, 1440 and 1920 px, Arabic and English, light and dark; no sideways page scroll; one row height of 44 px; text contrast at least 4.5:1; colours only from the tokens in `app.css`; touch targets of 44 px on phones.
- **Roles.** Each screen with a role that may change it, one that may only read, and one that may not open it.
- **Delivery.** Tests, push, deploy from `rebuild` with the deploy log lines, check online. The mockup is the reference; screens marked "Not drawn" keep their content, and a different layout is shown to the owner first.

## Stages

1. Page frame, sidebar, Today, project follow-up.
2. The list and statistics screen: requests, people, loans and instalments, purchases; meaning of "funded"; filters from the column name; who sees amounts.
3. The other lists, the one search box, and the ten helpers on all lists.
4. Reports: ready questions, from scratch, the report document.
5. Record pages and entry forms.
6. Administration, account, sign-in, offline visits, messages.
7. Final sweep; old views removed after the owner's approval.

The conditions of a list belong in the page address, so that a result can be shared and "back" works. The branch `claude/search-reports-improvement-8b86ec` (two commits, one condition builder, not merged) must be read before stage 2.
