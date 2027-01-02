# 172 patient_refunds | Step 1 inspection | 30 December 2026

Sheet: R2.5, S09 Patient billing, receipts & refunds, size L (4 days, working days 314-317). Needs: clinics, currencies, financial_accounts, patient_payments, patients, users. Used later by no other table. Lifecycle **PROTECTED**. Next table: 173 patient_addresses.

Status: **Step 1 done. Nothing is built. Waiting for the owner's written approval.**

## Findings

### Does the table already exist?

No. There is no `patient_refunds` table, migration, model, service, route, page or test, and no table in the development database. The only mentions in the repository are in the table 171 note. No listed session is building it (by titles and states).

These parts already exist and will be **reused**:

- numbering: `DocumentType::Refund`, the numbering policies and `DocumentNumberAllocator`;
- money out of an account: `AccountBalanceService::adjust()`, which honours the account's "allow negative" flag;
- the unique keys `(clinic_id, id)` on `patients`, `patient_payments` and `financial_accounts`.

### Legacy app (`D:\dental\dentalMIS`)

No refund table, model, route or page was found. Neither legacy SQLite file (`database.sqlite` with 11 tables, `p03_dev.sqlite` with 47) has a refund, payment, invoice, credit or account table. **There are no legacy fields to list or carry over.** (The table 086 review found only the permission codes `finance.payments.receive` and `finance.payments.reverse` in its seeder.)

The source documents agree on the 12 column names. The older v5 catalog (`D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md`) differs from the v5.1 sheet: `reason` required, `refunded_at` optional, shorter number and status, `NUMERIC(18,4)`. The v5.1 sheet and data dictionary are followed here except where a decision below says otherwise.

### Dependencies

Development database opened read-only; its SHA-256 was the same before and after.

| Needed | In the database | Written sign-off |
|---|---|---|
| `clinics` | yes (2 rows) | yes, SQLite (`P05-module-review.md`, 5 December) |
| `currencies` | yes (155 rows) | yes, SQLite (`currencies-locales-sqlite-acceptance-2026-12-07.md`) |
| `financial_accounts` | yes (0 rows) | yes, table 081 closed 21 December; PostgreSQL waived |
| `patient_payments` | yes (0 rows) | yes, table 086 closed 22 December; SQLite only |
| `patients` | yes (6 rows) | yes, SQLite (Table 49, `Dental-MIS-v5.1-CRUD-inspection.md`) |
| `users` | yes (11 rows) | yes (`user-management-acceptance.md`) |

None is missing. The development database has no numbering policy, financial account or patient payment, so no refund could be made there yet.

### How money works today, and what a refund touches

- A patient payment is `pending`, `posted` or `reversed`. A posted payment adds to the account balance. A reversal is refused once the payment has allocations.
- An allocation links part of a payment to an invoice. It can be reduced but **not to zero and not removed**, and it cannot be changed at all on a `credited` invoice.
- A posted credit note on a paid invoice leaves money owed to the patient (table 171, decision 4). That money is inside an allocation, so **it is not "unallocated" and cannot be freed** when the invoice is fully credited. A refund limited to unallocated money could never pay it back.
- `AccountBalanceService::rebuild()` adds up every kind of payment. Without refunds in that sum it would report a mismatch after the first one.
- Patient billing writes no journal entry. A refund changes the account balance only, like the payment it returns.
- Payments are branch-scoped (`collected_at_branch_id`). The sheet gives refunds no branch column.

## Proposed design

### Columns

| Column | Type | Rule | Source |
|---|---|---|---|
| `id` | integer autoincrement | primary key | sheet |
| `clinic_id` | integer | FK `clinics`, fixed | sheet |
| `patient_id` | integer | composite FK to `patients`, equals the payment's patient, fixed | sheet |
| `payment_id` | integer | composite FK to `patient_payments`, a posted payment, fixed | sheet |
| `financial_account_id` | integer | composite FK to `financial_accounts`, the account the money leaves | sheet |
| `refund_no` | VARCHAR(40) | required, unique in the clinic, fixed | sheet |
| `amount` | NUMERIC(19,4) | above 0, no more decimals than the currency | sheet |
| `currency_code` | CHAR(3) | FK `currencies.code`, equals the payment's and the account's, fixed | sheet |
| `status` | VARCHAR(40) | `requested`, `approved`, `paid`, `rejected` | sheet |
| `reason` | TEXT | required (decision 4), sensitive, at most 500 characters | sheet, changed |
| `approved_by` | integer | FK `users`, set on approval | sheet |
| `refunded_at` | UTC text | set exactly when paid (decision 3) | sheet, changed |
| `idempotency_key` | VARCHAR(80) | required, unique in the clinic, fixed, never shown or logged | review addition |
| `invoice_id` | integer | optional composite FK to `invoices`, fixed (decision 2) | **added** |
| `requested_by` | integer | required FK `users`, fixed | **added** |
| `approved_at` | UTC text | set with `approved_by` | **added** |
| `paid_by` | integer | FK `users`, set with `refunded_at` | **added** |
| `rejected_by`, `rejected_at` | integer, UTC text | set exactly when rejected | **added** |
| `created_at`, `updated_at` | UTC text | required | **added** |

No `deleted_at`: rows are never deleted or archived. `UNIQUE (clinic_id, refund_no)`, `UNIQUE (clinic_id, idempotency_key)`, `UNIQUE (clinic_id, id)`. Indexes: `(clinic_id, status)`, `patient_id`, `payment_id`, `financial_account_id`, `invoice_id` (each with `clinic_id`), `currency_code`, and each user column.

New migration `database/migrations/finance/2026_12_31_200000_create_patient_refunds_table.php`, SQLite only like `patient_payments`, runs on in-memory SQLite. PHP enum `PatientRefundStatus`. Database guards: CHECKs on status and values; a row starts as `requested`; patient and currency match a posted payment; identity fixed; content changes only while `requested`; allowed moves only; no delete; refunds never above the limits below.

### States and allowed changes

| From | To | Button | Permission |
|---|---|---|---|
| (new) | requested | **Request refund** | create |
| requested | requested | **Edit** (amount, account, reason) | update |
| requested | approved | **Approve** (not the requester) | approve |
| requested | rejected | **Reject** | approve, or update for one's own request |
| approved | rejected | **Reject** | approve |
| approved | paid | **Pay** | pay |

`paid` and `rejected` are final. Every other move is refused. An approved refund cannot be edited: reject it and request another.

### How much can be refunded

Every refund that is not rejected reserves its amount from the moment it is requested.

- **Without an invoice:** up to the payment amount, less its allocations, less its other live refunds without an invoice.
- **With an invoice (a credit):** up to the smaller of (a) what this payment has allocated to that invoice, less its live refunds for it, and (b) the invoice's excess, which is allocations plus posted credits less the grand total, less all live refunds for that invoice.

### What paying does

In one transaction, with the payment locked: recheck the limit; check that the account is active, in the same currency, of the same legal entity, and of the payment's branch or entity-wide; subtract the amount from the account balance (refused if too low and negative is not allowed); mark the refund `paid`; write the signed audit record. No journal entry. The invoice and its state are not changed.

## Changes outside the new table

All additions; no existing migration is edited. New guards on older tables are created by the new migration.

1. `PaymentAllocationService` and triggers: refunded money cannot be allocated again, and **no allocation on an invoice with a live refund can be reduced**.
2. `PatientPaymentService` and a trigger: a payment with a live refund cannot be reversed.
3. `AccountBalanceService::rebuild()`: subtract paid refunds.
4. `FinancialAccountService`: add `patient_refunds` to the tables that keep an account from being archived.
5. Shared files: `config/permissions.php`, `Permission.php`, `bootstrap/app.php`, routes, sidebar (`HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`), `lang/fa-AF.json`, `lang/ps-AF.json`, demo seeder list.

Most of these files hold other sessions' uncommitted work, so edits are added to the current files, never restored from git.

## Decisions for the owner

1. **Columns.** The sheet's 12 and `idempotency_key`, plus `requested_by`, `approved_at`, `paid_by`, `rejected_by`, `rejected_at`, `created_at`, `updated_at`; no `deleted_at`, no draft deletion. *Recommended: yes.*
2. **Money from a credit note.** Add the optional `invoice_id` and the two limits above. *Recommended: yes.* Alternative: keep the sheet's columns and refund only unallocated money; money paid on a credited invoice then stays with the clinic in the system and must be handled outside it.
3. **`refunded_at` optional.** The sheet says required, but a requested, approved or rejected refund has not been paid. *Recommended: optional, set when paid.*
4. **Reason required.** The sheet says optional. It is the only record of why money left. *Recommended: required.*
5. **States** as in the table above. *Recommended: yes.*
6. **A wrong paid refund** cannot be undone with the four sheet states. The money can be taken again as a new payment. *Recommended: keep `paid` final, with Approve and Pay as separate steps.*
7. **Paying account.** Any eligible account in the payment's currency, not only the one that received it; changeable only while `requested`. *Recommended: yes.*
8. **Branch.** No new column: a refund belongs to its payment's branch, which never changes. Payments of a closed branch cannot be refunded, because a closed branch gives no access. *Recommended: yes.*
9. **Permissions** (branch-scoped, default deny, granted to no role): `clinic.patient_refunds.view`, `.create`, `.update`, and **also `.approve` and `.pay`**. *Recommended: yes.*
10. **Self-approval.** The requester cannot approve their own refund. The approver may also pay it. A clinic with one authorised person could then not refund. *Recommended: yes.*
11. **Number.** From the branch's `refund` numbering policy when requested; a rejected refund keeps its number; no policy means no refund. *Recommended: yes.*
12. **Rounding and repeats.** More decimals than the currency allows are refused, not rounded. The same `idempotency_key` with the same data returns the first refund; with different data it is refused; a repeated Pay does nothing. *Recommended: yes.*
13. **Reason and audit.** Reason shown only to holders of `.view`, never logged, searched or listed in audit. Audit `patient_refund.requested|updated|approved|rejected|paid` with ids, number, account and states, never reason or amounts. *Recommended: yes.*
14. **Screen.** A new **Patient refunds** page: list with search (refund, receipt or patient number), filters (status, currency, date), sorting and paging; request from a receipt number, showing what can be refunded; one button per action; English, Dari, Pashto, right to left; validation, empty, loading and access-denied states. No export or print (tracker 19 and 21 N/A). *Recommended: yes.*
15. **Commission.** A refund does not reverse doctor commission already recorded; that stays a manual reversal. *Recommended: yes.*
16. **Seed, close.** A local/testing demo seeder that adds one requested refund where a demo payment has unallocated money, otherwise nothing. SQLite only, PostgreSQL waived. The development database is not migrated until you ask, after a backup. *Recommended: yes.*

## Planned tests

Audited create and update; approve, pay, reject; another clinic's and branch's payment, account and invoice rejected; another clinic cannot read or change rows; duplicate `refund_no` and repeated key; every invalid move refused in the service and the database; self-approval refused; currencies with 0, 2 and 3 decimals; over-refund refused for both limits; refunded money cannot be allocated or its payment reversed; account balance and rebuild correct; insufficient balance; reason absent from audit; rollback when audit storage fails. Page tests for states, buttons and right to left. In-memory SQLite only.

## Not done in this step

No code, migration, test or database write. No tests were run. Nothing committed.

## Reply

"Approve as recommended", or list changes by number. Nothing is built until you approve.

## Step 2 approval recorded on 30 December 2026

The owner replied **"Approve as recommended"**. All sixteen recommendations are approved as written. The development database stays unchanged until the owner asks, after a backup.

## Build and test evidence | 30-31 December 2026

**Built as approved**
- New: migration `database/migrations/finance/2026_12_31_200000_create_patient_refunds_table.php`, `PatientRefundStatus`, `PatientRefund`, `PatientRefundPolicy`, `PatientRefundService`, `PatientRefundRequest`, `PatientRefundController`, `routes/patient-refunds.php` (6 routes, no delete), factory, `DemoPatientRefundSeeder`, page `resources/js/pages/clinic/patient-refunds/index.tsx`, `tests/Feature/PatientRefundTest.php`, `tests/frontend/patient-refunds.test.tsx`.
- Additions to existing files: `PaymentAllocationService` (refunded money is not free; no reduction on an invoice with a refund), `PatientPaymentService` (no reversal with a refund), `AccountBalanceService::rebuild()`, `FinancialAccountService`, `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, `DemoDataSeeder.php`, `lang/fa-AF.json`, `lang/ps-AF.json` (29 strings each).
- Five permissions, granted to no role.
- The database guards the states, amounts, limits, decimals and the account's currency and branch. That the account is active and of the branch's legal entity is checked by the service only.

**Results**
- `PatientRefundTest`: 9 tests pass. Refund page tests (5) and sidebar tests pass.
- Full PHP suite: 2,316 tests, 2,310 passed, 6 skipped, 0 failed. An earlier run failed while table 177 was being edited in the same folder (its permission constants were not yet there).
- Frontend suite: 818 tests, 817 passed, 1 failed: `master-data-pages.test.tsx` (identity document types translations), the same failure recorded for tables 170 and 171.
- After other work changed shared files on 31 December: refund, credit note, allocation, payment and balance PHP tests (49) and refund and sidebar page tests pass again; this table's additions are still in place.
- `tsc --noEmit` clean; Pint passed on the new PHP files; PHPStan clean on the new classes. PHPStan on `PaymentAllocationService` reports type-annotation errors on lines this work did not add.
- Copy of the development database: this migration alone ran, integrity ok, foreign key check empty; copy deleted. The real database was not migrated or synced by this work.

**Open**
1. The development database is not migrated and permissions are not synced; this needs a backup and the owner's word.
2. No role holds `clinic.patient_refunds.*`, and the development database has no numbering policy, financial account or patient payment, so no refund can be created there yet.
3. Once an invoice has a refund that is not rejected, none of its allocations can be reduced. After a paid refund this is permanent.
4. Dari and Pashto strings are machine-drafted and need native review.
5. The screen and right-to-left layout are not checked in a real browser; assets were not rebuilt.
6. SQLite only; no concurrency run of two simultaneous requests or payments.
7. Nothing is committed.

**Close:** waits for the owner's sign-off. Table 173 has not been started.

## Close recorded on 31 December 2026

The owner replied **"Sign off and close"** to the question "Do you sign off and close table 172?". **Table 172 `patient_refunds` is closed** on the evidence above. The items under "Open" remain open.
