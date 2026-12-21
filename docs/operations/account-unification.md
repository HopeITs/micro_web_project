# Account unification: one account per person, named as on the desktop

Owner decision, 3 December 2026.

## The rule

- A web account carries the desktop user name exactly as written there (capital and small letters kept, spaces at the ends removed), without the city prefix the transfer adds.
- A person who exists in several cities gets one account, linked to all their desktop users, with one password and the same roles in every city where they are in service.
- A matching name is never proof by itself. Only the rows the owner marks `yes` are merged.
- Each desktop user has its own salted hash, so the system cannot check that a person uses the same password in every city. Until the merged account has a web password, sign-in by user name accepts the desktop password of any of its linked, unrevoked, in-service desktop users. The first successful sign-in stores it as the web password, the same as before. Nothing else about sign-in changes.
- The user name is matched exactly as stored. People type their desktop name with its capital letters.

## Order at a cut-over

1. `unified:transfer` for each city, then the reconciliation, `report:oracle` and the numbered `tools/migration-check` scripts. These compare the per-city transfer, so they must run **before** the unification.
2. Write the review list into the private run folder:
   `php artisan accounts:unify-desktop-names --review="<private run folder>\account-merge-review.csv" [--decisions="<previous answered file>"]`
   When you pass the previous answered file, rows that still match keep their answers. Rows that are new since that file are marked `YES` with "new since the last review".
3. The owner fills the two decision columns.
4. Dry run, which changes nothing and prints counts only:
   `php artisan accounts:unify-desktop-names --decisions="<answered file>"`
5. Apply:
   `php artisan accounts:unify-desktop-names --decisions="<answered file>" --apply`
   A second `--apply` changes nothing and prints "Nothing to change".
6. Run `MIG_TARGET=<db> php tools/migration-check/unified-accounts.php` to check the unified state.
7. Enable the accounts of people in service. This is a separate step.

Users change between rehearsals, so the list must be written again and confirmed again by the owner at the final cut-over. Do not reuse an old answered file blindly. The command stops when the file and the database differ.

## The file

UTF-8 with BOM and comma separators, so Excel opens it. It has one row per desktop user whose name repeats, compared without letter case after trimming. The columns are, in this order:

`group`, `needs your answer`, `why`, `desktop name`, `city`, `in service`, `roles in this city`, `desktop e-mail`, `login name today`, `YOUR DECISION: same person? (yes / no)`, `YOUR DECISION: roles to use in all cities`

- `needs your answer` is `YES` when, among the in-service rows, the e-mails differ, an e-mail is missing or the roles differ. It is also `YES` when the name repeats inside one city or the spelling differs.
- Same person: `yes` merges the row with the group's other `yes` rows. `no` keeps the row as a separate account named `<CITY>.<desktop name>`.
- Roles column, per row:
  - Empty keeps the roles as they are.
  - A role name, or several joined by `+` (`administrator`, `data-entry`, `financial`, `legal`, `media`, `guest`, `monitoring`, `communication`), gives the person exactly those roles in every city where they are in service. The capabilities are derived as the transfer derives them.
  - `out of service` gives the person no role, capability or task in that row's city. The desktop facts in `legacy_staff_users` are not changed.
- When a merged person's roles differ between cities and the owner chose none, each city keeps its roles. The output lists the group under "roles left per city, owner did not choose".

The file holds names and e-mails. Keep it only in the private run folder, for example `MicroProjects-M5-Private\<run>\`. It must never go into git, chat or a report. The command prints counts and group numbers only.

## What the command does

- Names: each account gets the desktop spelling. If the rows of one person are spelled differently, the spelling most rows use wins; on a tie, the in-service row of the lowest city wins. If the bare name is taken by someone else (letter case ignored), the account keeps `<CITY>.<name>`. A desktop name the sign-in cannot use stays on its old login name and is counted. That is an empty name, a name over 200 characters, a name with an `@` (it would be read as an e-mail) or a name with control characters.
- Merging: the kept account is the one already used online (it has an e-mail or a web password). If none is used, it is the account of the in-service row of the lowest city. Every column that points at an absorbed account is pointed at the kept account, then the absorbed account is deleted. The columns come from the approved schema: links, roles, capabilities, tasks, notices, saved views, reports, audit, visits, projects, Kobo and attachments. A duplicate under a unique key is dropped. Grants are revoked, never deleted. The credential becomes one of the person's in-service desktop users.
- Enabled state: the account is enabled if the kept or an absorbed account was enabled and at least one row is still in service. A disable recorded by an administrator (`accounts.disabled`) is kept. A person with no row in service is disabled with no active grant.
- Audit: one `account.provisioned` event per changed account, with decision `owner/2026-12-03/one-account-per-person` and the changed fields before and after. Passwords are never recorded.
- The whole run is one transaction. `legacy_staff_users` (names, e-mails, password hashes) is never changed.

## Stop conditions

The command changes nothing and exits non-zero when:

- a row has no yes/no answer;
- a role answer is not understood;
- file rows do not match the database (desktop name, city, and the login name of today or the one the transfer gave);
- the database has repeated-name rows the file does not have;
- one person has two different role answers;
- two accounts would end up with the same login name.

These checks protect a cut-over in which users have changed.

The command does not stop the whole run for the following. It skips that person, counts it and prints the group number:

- a person with two or more accounts already used online, which are never merged automatically;
- an account that is also linked to another person's desktop user.

## Checks after unification

- `tools/migration-check/60_kobo_staff.php` expects one account per desktop user. After the unification it reports merged accounts, moved credentials and grants in several cities. That is expected, so use `unified-accounts.php` instead.
- The reconciliation's "out-of-service users hold no role or capability" check looks at the whole account. Run it before the unification.
- `90_cross` reports account audit events without a city as "ACCOUNT of another city", whether they come from this command or from enabling.

## Visitors matched to accounts (owner, 16 December 2026) — repeat after every fresh real-data transfer

The checklist visit/test choice lists the city's site accounts (those holding `visits.visitor`), shown by their Arabic name. The saved value stays a `checklist_members` id, so a fresh transfer (new ids, no `account_id`) loses the link until it is applied again:

1. Before the transfer, on the old database: `php artisan visitors:map --export=FILE` writes the stable file `city,legacy_id,username,name_ar` (desktop visitor id + user name; keep it in the private run folder, outside git).
2. After the transfer and the account unification: `php artisan visitors:map FILE` (dry run), then `--apply --decision=visitor-map:YYYYMMDD`. A row whose desktop name changed, or whose user name no longer exists, is skipped and reported.
3. Accounts with `visits.visitor` and no visitor entry are added to the list automatically when a checklist opens, and the page says so.
