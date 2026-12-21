# X15 — Dynamic instalments and collective waivers (proposal, 17 December 2026)

Status: **waiting for the owner's approval of the physical schema below** (AGENTS.md: any schema change needs a new approval). Nothing here is built yet. The finance page itself (one save, donor group with the loan, responsive loan card) is already done and needs no schema.

## Owner decisions (17 December 2026)

1. A compensating instalment goes at the **end of the schedule**.
2. Postponing one instalment **asks** whether to shift the later ones by the same period (default: shift).
3. The collective waiver and the single waivers are available to **the general manager, the city (governorate) manager and the financial role**.
4. The affected beneficiaries are **exported** (Excel for IT) and the system **also sends** the messages.
5. A waived instalment is **not late**, is not counted in the overdue lists or totals, and a compensating instalment keeps the number and the sum of instalments the beneficiary must pay.

## Scenarios and how each is solved (actions on an instalment row, not separate forms)

| Scenario | Result |
|---|---|
| Postpone one instalment | New due date; the original date is kept; ask "shift the following ones too?" |
| Waive one instalment | Row marked waived (not late); compensating row added at the end |
| Cancel one instalment | Row marked canceled (kept in history, greyed); optional compensating row at the end |
| Partial payment | The paid part becomes a paid row, the rest a new due row with the same date |
| Advance payment | Several rows marked paid from one amount |
| Reschedule | Only unpaid rows are rebuilt from the remaining amount (count or instalment, start date); paid rows untouched; preview before saving |
| Change instalment for the future | Unpaid rows get the new amount, the count is recomputed, last row takes the remainder |
| Add a group of instalments | Generator with preview; never touches paid rows |
| Collective waiver (holiday) | One waiver per city: period, scope (all funded loans of the city, one donor group, or one project), reason and message text; preview (projects, instalments, amount) before applying; undo while none of the affected instalments is paid |
| Single beneficiary / project | The same waiver with the scope "one project", reached from the instalment row |

Invariant checked on every write: the sum of the instalments that are neither waived nor canceled equals the returned amount, and the count stays what the beneficiary must pay.

## Physical schema proposed (addendum v1.18, to be approved)

**`loan_installments` — four nullable columns**

| Column | Type | Meaning |
|---|---|---|
| `adjustment` | VARCHAR(10) NULL | `waived` or `canceled`; NULL = a normal instalment (paid or due as today by `is_paid`) |
| `kind` | VARCHAR(10) NOT NULL DEFAULT `regular` | `regular`, `makeup` (compensating) or `split` (the rest of a partial payment) |
| `origin_id` | BIGINT UNSIGNED NULL, FK `loan_installments` | the instalment this row replaces |
| `original_due_on` | DATE NULL | the date before a postponement |
| `waiver_id` | BIGINT UNSIGNED NULL, FK `installment_waivers` | the waiver that excused or created this row |

**New table `installment_waivers`** (city): `id`, `city_id`, `scope` (`city`/`group`/`project`), `donor_group_id` NULL, `project_id` NULL, `period_from` DATE, `period_to` DATE, `reason` VARCHAR(255), `message_text` TEXT, `created_by_account_id`, `applied_at`, `reverted_at` NULL, `reverted_by_account_id` NULL, timestamps, `deleted_at`.

**New table `installment_waiver_messages`** (city, the outbox): `id`, `city_id`, `waiver_id`, `project_id`, `loan_id`, `channel` (`email`/`sms`), `recipient` VARCHAR(255), `body` TEXT, `status` (`pending`/`sent`/`failed`/`skipped`), `sent_at` NULL, `error` VARCHAR(255) NULL, timestamps. The mobile number of a beneficiary is read at send time and is **not copied** into the outbox except as the recipient of that message.

No other table changes. Audit uses `account_audit_events` as today. Capability: a new `finance.waive` granted to the administrator, the city manager and the financial role (code only, in the role table).

## Open question before sending real messages

The only channel the system has today is e-mail (the institution's SMTP). Beneficiaries are normally reached by mobile. Sending needs a provider the owner chooses (an SMS gateway or WhatsApp Business). Until then the outbox is built, e-mail works where a beneficiary has one, and mobile messages stay `pending` and are exported. **No message is sent in tests or from a preview.**

## Build order after approval

1. Schema addendum, migration (tested on MySQL, with rollback), model regeneration.
2. `InstallmentActions` service (postpone, waive, cancel, split, reschedule, add) with the invariant, audit and tests.
3. Overdue, totals and the payment schedule exclude waived and canceled rows.
4. Instalment grid: status badges and the row action menu with previews.
5. Waiver screen: preview, apply, undo, Excel export of affected beneficiaries.
6. Outbox and sending.
