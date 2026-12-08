# X11 — "My desk" the account arranges (8 December 2026)

Follows F4 of `../ux-borrowed-features-2026-11.md`, after a review of HopeHR's dashboard (code and live site).

## First phase
Show or hide cards, order them (drag, or up/down buttons), a ready arrangement per role, reset, "Add to my desk" on saved views, reports and one project. No resizing.

## Table (schema addendum v1.11, approved 8 December 2026)
`desk_layouts`: one row per account.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint unsigned, primary | |
| `account_id` | bigint unsigned, unique, FK `web_accounts.id`, delete restricted like every key of the schema | same type as the referenced key |
| `layout` | JSON | ordered list of `{key, hidden}`; keys name card kinds, saved view ids or project ids — no personal data |
| `created_at`, `updated_at` | timestamp | |

The stored list is checked against the account's permissions and cities every time it is read, so it never grants anything.
One row per account (not per role): a web account has per-city roles and one home page.

## Speed work done with it
Measured 8 December 2026. Online, signed in as one account, server time per page: home 2.4–2.9 s, projects 3.8 s, families 3.8 s, people 2.5 s.
On the local copy of the data one page asked up to 1134 queries, mostly the same permission questions.
Open after this change: the household queries of the families page, the counts of the people list, the open-task count of the desk.
