# 171 patient_credit_notes | Step 1 inspection | 30 December 2026

Sheet: R2.5, S09 Patient billing, receipts & refunds, size L (4 days, working days 310-313). Needs: clinic_branches, clinics, currencies, invoices, patients, users. Used later by no other table. Lifecycle **PROTECTED**. Next table: 172 patient_refunds.

Status: **Step 1 done. Nothing is built. Waiting for the owner's written approval.**

## Findings

### Does the table already exist?

No. There is no `patient_credit_notes` table, migration, model, service, route, page or test, no uncommitted file for it, and no table in the development database. No commit adds it. No listed session is building it (by titles and states).

These parts already exist and will be **reused**:

- numbering: `DocumentType::CreditNote`, the numbering policies and `DocumentNumberAllocator`;
- the invoice state `credited`: in `InvoiceStatus`, the database move rules and `invoice_events`, with no code that sets it yet (table 083 left it to this table);
- the document template type `credit_note` (no print is proposed here).

### Legacy app (`D:\dental\dentalMIS`)

No credit note table, model, route, page or permission code was found, and neither legacy SQLite file (`database.sqlite`, `p03_dev.sqlite`) has a credit, refund, invoice or payment table. **There are no legacy fields to list or carry over.**

### Dependencies

Development database opened read-only; its SHA-256 was the same before and after.

| Needed | In the database | Written sign-off |
|---|---|---|
| `clinics` | yes (2 rows) | yes, SQLite (`P05-module-review.md`, 5 December) |
| `clinic_branches` | yes (2 rows) | yes, SQLite (Table 29 acceptance, cited in `Dental-MIS-v5.1-CRUD-inspection.md`) |
| `currencies` | yes (155 rows) | yes, SQLite (`currencies-locales-sqlite-acceptance-2026-12-07.md`) |
| `invoices` | yes (0 rows) | yes, table 083 closed 21 December; PostgreSQL case waived, not run |
| `patients` | yes (6 rows) | yes, SQLite (Table 49, same CRUD inspection file) |
| `users` | yes (11 rows) | yes (`user-management-acceptance.md`) |

None is missing. The parent unique keys `(clinic_id, id)` exist on `clinic_branches`, `patients` and `invoices`.

Also seen: the development database has **no numbering policy at all** and does not yet have the `discounts` table (table 170 is not migrated there). Neither blocks the build or the tests.

### How billing works today, and what a credit note touches

- An issued invoice never changes except its status (trigger `invoices_issued_frozen`). A credit note is therefore a separate record; the original invoice and its totals stay as they are.
- `credited` is final: a credited invoice never changes again.
- **Payments do not know about credits.** `PaymentAllocationService` and the allocation trigger allow collecting up to the invoice grand total, and mark the invoice `paid` only when allocations equal that total. Without a change, a credited amount could still be collected.
- `InvoiceService::void()` refuses an invoice with payments, but would not refuse one with a credit note.
- **There is no ledger posting for patient billing.** Invoices and patient payments write no journal entry and a credit note moves no money, so "ledger impact" here means the invoice balance only.
- Doctor commission is calculated from payment allocations. A credit note does not reverse commission already recorded.
- A procedure on a credited invoice still counts as billed (only `void` frees it), so it **cannot be billed again**.

## Proposed design

### Columns

| Column | Type | Rule | Source |
|---|---|---|---|
| `id` | integer autoincrement | primary key | sheet |
| `clinic_id` | integer | FK `clinics`, fixed | sheet |
| `branch_id` | integer | composite FK to `clinic_branches`, equals the invoice's branch, fixed | sheet |
| `patient_id` | integer | composite FK to `patients`, equals the invoice's patient, fixed | sheet |
| `invoice_id` | integer | composite FK `(clinic_id, invoice_id)` to `invoices`, fixed | sheet |
| `credit_note_no` | VARCHAR(40) | required, unique in the clinic, fixed | sheet |
| `amount` | NUMERIC(19,4) | above 0, no more decimals than the currency | sheet |
| `currency_code` | CHAR(3) | FK `currencies.code`, equals the invoice's, fixed | sheet |
| `reason` | TEXT | optional, sensitive, at most 500 characters | sheet |
| `status` | VARCHAR(40) | `draft`, `approved`, `posted`, `cancelled` | sheet |
| `approved_by` | integer | FK `users`, set on approval | sheet |
| `posted_at` | UTC text | set exactly when posted | sheet |
| `created_by` | integer | required FK `users`, fixed | **added** |
| `approved_at` | UTC text | set with `approved_by` | **added** |
| `posted_by` | integer | FK `users`, set with `posted_at` | **added** |
| `cancelled_by`, `cancelled_at` | integer, UTC text | set exactly when cancelled | **added** |
| `created_at`, `updated_at` | UTC text | required | **added** |

No `deleted_at`: rows are never deleted or archived. `UNIQUE (clinic_id, credit_note_no)`, `UNIQUE (clinic_id, id)`. Indexes: `(clinic_id, branch_id, status)`, `(clinic_id, patient_id)`, `(clinic_id, invoice_id)`, `currency_code`, and each user column.

New migration `database/migrations/finance/2026_12_31_120000_create_patient_credit_notes_table.php`, SQLite only like `invoices`. Database guards: CHECKs on status and values; a row starts as `draft`; branch, patient and currency match the invoice; identity fixed; content changes only in `draft`; allowed moves only; no delete; posted total never above the invoice grand total.

### States and allowed changes

| From | To | Button | Permission |
|---|---|---|---|
| (new) | draft | **Create** | create |
| draft | draft | **Edit** (amount, reason) | update |
| draft | approved | **Approve** | approve |
| draft | cancelled | **Cancel** | update |
| approved | posted | **Post** | approve |
| approved | cancelled | **Cancel** | approve |

`posted` and `cancelled` are final. Every other move is refused. An approved note cannot be edited: cancel it and create another.

### What posting does

In one transaction, with the invoice locked:

1. recheck that the invoice is `issued`, `partly_paid` or `paid`, and that posted credits plus this one do not exceed the grand total;
2. mark the note `posted`;
3. set the invoice status, with an `invoice_events` row when it changes: **`credited`** if posted credits equal the grand total; else **`paid`** if payments plus credits reach the grand total; else it stays `partly_paid` or `issued`;
4. write the signed audit record.

## Changes outside the new table

All additions; no existing migration is edited.

1. `PaymentAllocationService`: the amount still owed is grand total less posted credits (choices list, limit and `paid` status).
2. A new trigger on `payment_allocations`, created by the new migration: a new or increased allocation cannot exceed that amount. Reducing an allocation stays allowed.
3. `InvoiceService::void()` and a new trigger on `invoices`: no void while the invoice has a credit note that is not cancelled.
4. Shared files: `config/permissions.php`, `Permission.php`, `bootstrap/app.php`, routes, sidebar (`HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`), `lang/fa-AF.json`, `lang/ps-AF.json`, demo seeder list.

Most of the shared files hold other sessions' uncommitted work, so edits must be added to the current files, never restored from git.

## Decisions for the owner

1. **Columns.** The sheet's 12 plus `created_by`, `approved_at`, `posted_by`, `cancelled_by`, `cancelled_at`, `created_at`, `updated_at`; no `deleted_at`, no draft deletion. *Recommended: yes.*
2. **States** as in the table above. *Recommended: yes.*
3. **A wrong posted credit note.** With the four sheet states it **cannot be undone**: the amount stays credited, and the procedures on that invoice cannot be billed again. *Recommended: keep posted final, with Approve and Post as two separate steps as the safeguard.* Alternative: add a `reversed` state, which also has to reopen a `credited` invoice and so changes closed table 083's rules.
4. **How much can be credited.** Any number of notes per invoice; together (not counting cancelled ones) at most the grand total, **even if already paid**. A credit on paid money leaves an amount owed to the patient, which nothing pays out until table 172. *Recommended: yes.* Alternative: allow no more than the unpaid balance until 172 exists.
5. **Which invoices.** `issued`, `partly_paid`, `paid`. Draft, void and credited are refused. *Recommended: yes.*
6. **Tax.** The note is one amount with no tax split (the sheet has no tax column), so reports cannot tell how much tax was credited. *Recommended: accept for now; please confirm with your accountant.*
7. **Rounding.** An amount with more decimals than the currency allows is refused, not silently rounded. *Recommended: yes.*
8. **Number.** Taken from the branch's `credit_note` numbering policy when the draft is created, because the sheet makes it required; a cancelled note keeps its number. No policy means no note can be created. *Recommended: yes.* Alternative: assign at posting, like invoices, which makes the column optional until then.
9. **Permissions** (branch-scoped, default deny, granted to no role): `clinic.patient_credit_notes.view`, `.create`, `.update`, and **also `.approve`** for Approve, Post and cancelling an approved note. *Recommended: yes.*
10. **Self-approval.** The creator cannot approve their own note. A clinic with one authorised person could then not use credit notes. *Recommended: yes.*
11. **Reason and audit.** Reason optional, shown only to holders of `.view`, never logged, searched or listed. Audit `patient_credit_note.created|updated|approved|posted|cancelled` with ids, number and states, never reason or amounts. *Recommended: yes.* Say if you want the reason required.
12. **Screen.** A new **Credit notes** page: list with search (note, invoice or patient number), filters (status, currency, date), sorting and paging; create from an invoice number; one button per action; English, Dari, Pashto, right to left; validation, empty, loading and access-denied states. No export or print (tracker 19 and 21 N/A). The invoice page is not changed. *Recommended: yes.*
13. **Commission.** A credit note does not reverse doctor commission already recorded; that stays a manual reversal. *Recommended: yes.*
14. **Seed.** A local/testing demo seeder that adds one draft note where a demo issued invoice exists, otherwise nothing. *Recommended: yes.*
15. **PostgreSQL.** SQLite only; concurrent posting is not tested on PostgreSQL. *Recommended: yes.*

## Planned tests

Audited create and update; approve, post, cancel; another clinic's and branch's records rejected; another clinic cannot read or change rows; duplicate `credit_note_no`; every invalid move refused in the service and the database; self-approval refused; currencies with 0, 2 and 3 decimals; over-credit refused; invoice becomes `credited` or `paid` correctly; payment limit after a credit; void refused; reason absent from audit; rollback when audit storage fails. Page tests for states, buttons and right to left. In-memory SQLite only.

## Not done in this step

No code, migration, test or database write. No tests were run. Nothing committed.

## Reply

"Approve as recommended", or list changes by number. Nothing is built until you approve.

## Step 2 approval recorded on 30 December 2026

The owner replied **"Approve as recommended"**. All fifteen recommendations are approved as written. The development database stays unchanged until the owner asks, after a backup.

## Build and test evidence | 30 December 2026

**Built as approved**
- New: migration `database/migrations/finance/2026_12_31_120000_create_patient_credit_notes_table.php`, `PatientCreditNoteStatus`, `PatientCreditNote`, `PatientCreditNotePolicy`, `PatientCreditNoteService`, `PatientCreditNoteRequest`, `PatientCreditNoteController`, `routes/patient-credit-notes.php` (6 routes, no delete), factory, `DemoPatientCreditNoteSeeder`, page `resources/js/pages/clinic/patient-credit-notes/index.tsx`, `tests/Feature/PatientCreditNoteTest.php`, `tests/frontend/patient-credit-notes.test.tsx`.
- Additions to existing files: `PaymentAllocationService` (credits reduce the amount owed), `InvoiceService::void()`, `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, `DemoDataSeeder.php`, `lang/fa-AF.json`, `lang/ps-AF.json` (24 strings each).
- Four permissions, granted to no role.

**Results**
- `PatientCreditNoteTest`: 11 tests pass. Credit note page tests and sidebar tests pass.
- Full PHP suite: 2,300 tests, 2,294 passed, 6 skipped, 0 failed.
- Frontend suite: 813 tests, 812 passed, 1 failed: `master-data-pages.test.tsx` (identity document types translations), the same failure recorded for table 170; this work changes neither that test nor its page.
- `tsc --noEmit` clean; Pint passed on the new PHP files; PHPStan clean on the new classes. PHPStan on `PaymentAllocationService` reports type-annotation errors on lines this work did not add.
- Copy of the development database: this migration alone ran, foreign key check empty; copy deleted. `permissions:sync --apply` on a copy adds the four credit note permissions (and other tables' pending ones). The real database is unchanged (same hash before and after).

**Open**
1. The development database is not migrated and permissions are not synced; this needs a backup and the owner's word.
2. **A plain `php artisan migrate` on the development database fails** before reaching this table: `invoice_items` already exists but its migration is recorded as pending. This predates this work and was not changed.
3. No role holds `clinic.patient_credit_notes.*`, and the development database has no numbering policy, so no credit note can be created there yet.
4. Dari and Pashto strings are machine-drafted and need native review.
5. The screen and right-to-left layout are not checked in a real browser; assets were not rebuilt.
6. SQLite only; no PostgreSQL concurrency test.
7. Nothing is committed.

**Close:** waits for the owner's sign-off. Table 172 has not been started.

## Close recorded on 30 December 2026

The owner replied **"Sign off and close"** to the question "Do you sign off and close table 171?". **Table 171 `patient_credit_notes` is closed** on the evidence above. The items under "Open" remain open.
