# 170 discounts | Step 1 inspection | 30 December 2026

Sheet: R2.5, S09 Patient billing, receipts & refunds, size L (4 days). Needs: clinics, invoices, users. Used later by no other table. Lifecycle **MUTABLE**. Next table: 171 patient_credit_notes.

Status: **Step 1 done. Nothing is built. Waiting for the owner's written approval.**

## Findings

### Does the table already exist?

No. There is no `discounts` table, migration, model, service, route, page, permission or test, no commit that mentions it, no uncommitted file for it, and no table in the development database. No listed session is building it (by titles and states).

### Legacy app (`D:\dental\dentalMIS`)

No discount table, model, route or page, and neither legacy SQLite file has a discount table. The only trace is one permission code, `finance.discounts.approve` ("Approve discounts"), in `database/seeders/RbacSeeder.php`. **There are no legacy fields to list or carry over.**

### Dependencies

Development database read with a read-only connection.

| Needed | In the database | Written sign-off |
|---|---|---|
| `clinics` | yes (2 rows) | yes, SQLite, 5 December (`P05-module-review.md`, "P05.01 clinics owner sign-off") |
| `invoices` | yes (0 rows) | yes, table 083 closed 21 December; PostgreSQL concurrency test waived, not run |
| `users` | yes (11 rows) | recorded as accepted in later reviews (`appointments-065-...`, which cites the user management note) |

None is missing. `invoice_items` and `payment_allocations` also exist (0 rows). `payments` under that name and `patient_credit_notes` do not.

### How discounts work today

- `invoice_items.line_discount_snapshot` is the only discount input. Line total = quantity x price - line discount + tax. Tax is charged on the line after its discount.
- `invoices.discount_total_snapshot` is **the sum of the line discounts**. `InvoiceCalculator::totals()` computes all four invoice totals from the lines only. `InvoiceItemService` writes them after every line change, and `InvoiceService::issue()` refuses an invoice whose stored totals differ from the lines.
- The database already enforces `discount <= subtotal` and `grand = subtotal - discount + tax`, so an invoice-level discount fits the existing columns. **No change to the `invoices` schema is needed.**
- Totals freeze at issue (database trigger `invoices_issued_frozen`). **A discount can therefore only take effect while the invoice is a draft.** After issue, a reduction belongs to table 171 `patient_credit_notes`.
- Payment allocation and doctor commission read `grand_total_snapshot`, so they would see the discounted amount with no change. Commission on the `service_fee` basis is computed from the procedure fee divided by the invoice total, so a lower total does not lower that commission (line discounts behave the same way today).

## What building this would change outside the new table

An approved discount has no effect unless existing billing code reads it:

1. `InvoiceCalculator::totals()`: add the approved amount to `discount_total_snapshot` and take it off `grand_total_snapshot`.
2. `InvoiceItemService`: see decision 6.
3. `InvoiceService::issue()`: see decision 7.
4. Invoice page: show the discount section (decision 10).
5. Shared files: `config/permissions.php`, `Permission.php`, routes, the three language files.

Other sessions have uncommitted work in several shared files, so edits there must be additions to the current files, never a restore from git.

## Proposed design

### Columns

| Column | Type | Rule | Source |
|---|---|---|---|
| `id` | integer autoincrement | primary key | sheet |
| `clinic_id` | integer | FK `clinics`, fixed | sheet |
| `invoice_id` | integer | required, composite FK `(clinic_id, invoice_id)` to `invoices(clinic_id, id)`, fixed | sheet |
| `discount_type` | VARCHAR(40) | `percentage` or `fixed` | sheet (values proposed) |
| `discount_value` | NUMERIC(19,4) | above 0; percentage at most 100; fixed has no more decimals than the currency | sheet |
| `applied_amount_snapshot` | NUMERIC(19,4) | 0 or more, rounded half up to the currency's decimals, never more than the base | sheet |
| `reason` | TEXT | optional, sensitive, at most 500 characters | sheet |
| `status` | VARCHAR(40) | `requested`, `approved`, `rejected` | sheet |
| `approved_by` | integer | FK `users`, set only when approved | sheet |
| `approved_at` | UTC text | set only when approved | sheet |
| `requested_by` | integer | required FK `users`, fixed | **added** |
| `created_at`, `updated_at` | UTC text | required | **added** |
| `deleted_at` | UTC text | archive mark | sheet lifecycle |

Indexes: `(clinic_id, invoice_id)`, `approved_by`, `requested_by`, and a unique partial index on `invoice_id` for rows that are `requested` or `approved` and not archived. `UNIQUE (clinic_id, id)`.

Database guards: CHECK on type, status and value ranges; `approved_by` and `approved_at` present exactly when approved; a row starts as `requested`; insert and change only while the invoice is a draft; identity columns fixed; allowed moves only; no hard delete. SQLite only, like `invoices`. New migration under `database/migrations/finance/`.

`users` has no `clinic_id`, so the user columns are plain foreign keys, as elsewhere. The table has no `branch_id`: the branch comes from the invoice.

### Amount

Base = sum over the lines of (quantity x price - line discount), which excludes tax. Percentage: base x value / 100, rounded half up to the currency's decimals. Fixed: the value itself, refused if above the base. A discount that brings the total to 0 is allowed, but the existing rule then refuses to issue the invoice.

### States and allowed changes

All only while the invoice is a draft.

| From | To | Button | Permission |
|---|---|---|---|
| (new) | requested | **Request** | create |
| requested | requested | **Edit** (type, value, reason) | update |
| requested | approved | **Approve** | approve |
| requested | rejected | **Reject** | approve |
| approved | rejected | **Revoke** | approve |
| requested, rejected | archived | **Archive** | update |
| archived | same status as before | **Restore** (refused if another live discount exists) | update |

`rejected` is final apart from archive and restore. An approved row cannot be edited or archived: revoke it first. Revoke clears `approved_by` and `approved_at`; the audit keeps who had approved. Every other move is refused.

## Decisions for the owner

1. **Columns.** The sheet's columns plus `requested_by`, `created_at`, `updated_at` and `deleted_at`. *Recommended: yes.*
2. **Types.** `percentage` and `fixed`. *Recommended: yes.*
3. **Tax.** Line tax is computed before any invoice-level discount, so discounting a taxed invoice would leave tax on the undiscounted amount. *Recommended: refuse an invoice-level discount when any line has a tax code (use line discounts there).* Alternatives: (b) allow it and leave tax unchanged; (c) spread the discount over the lines and recalculate tax, which changes `invoice_items` and is a larger piece of work. Please confirm with your accountant if you want (b) or (c).
4. **How many per invoice.** At most one requested or approved at a time. *Recommended: yes.*
5. **States** as in the table, including **Revoke** (approved to rejected), which the sheet does not list but without which an approval cannot be undone on a draft. *Recommended: yes.*
6. **Line changes.** With a live discount the base can change under it. *Recommended: adding, editing and removing lines is refused while a discount is requested or approved; reject or revoke it first.* Alternative: recalculate automatically, which changes an approved amount without a new approval.
7. **Issue** is refused while a discount is still `requested`. *Recommended: yes.*
8. **Permissions** (branch-scoped, default deny, granted to no role): `clinic.discounts.view`, `.create`, `.update`, and **also `.approve`**. The sheet lists only the first three; with those alone, anyone who can edit a request could approve it. *Recommended: add `.approve`.*
9. **Self-approval.** *Recommended: the requester cannot approve their own request.* Note that a clinic with one authorised person could then not use discounts.
10. **Screen.** *Recommended: a Discount section on the invoice page, with one button per action,* because drafts have no invoice number and a separate list could only identify them by patient. Alternative: a separate Discounts page, closer to the sheet's "workflow page". English, Dari, Pashto, right to left; validation, empty, loading and access-denied states either way.
11. **Reason and audit.** The reason is shown only to users with `clinic.discounts.view`, and is never logged, searched or listed. Audit rows `discount.requested|updated|approved|rejected|revoked|archived|restored` carry ids, type and states, never the reason or amounts. *Recommended: yes.* Say if you want the reason required.
12. **Seed.** No demo discounts, since they would need a demo draft invoice with lines and the development database has none. *Recommended: no seed.*
13. **PostgreSQL.** SQLite only, as `invoices` is; the PostgreSQL concurrency case is not run. *Recommended: yes.*

## Planned tests

Audited create and update; approve, reject, revoke; another clinic's and another branch's record rejected; another clinic cannot read or change rows; every invalid move rejected in the service and the database; self-approval refused; percentage rounding with 0, 2 and 3 decimal currencies; totals after approve and revoke; line change and issue refused as decided; issued invoice refused; reason absent from audit. In-memory SQLite only.

## Not done in this step

No code, migration, test or database write. No tests were run.

## Reply

"Approve as recommended", or list changes by number. Nothing is built until you approve.

## Step 2 approval recorded on 30 December 2026

The owner replied **"Approve as recommended"**. All thirteen recommendations are approved as written. The development database stays unchanged until the owner asks, after a backup.

## Build and test evidence | 30 December 2026

**Built as approved**
- New: migration `database/migrations/finance/2026_12_31_100000_create_discounts_table.php`, `DiscountStatus`, `DiscountType`, `Discount`, `DiscountPolicy`, `DiscountService`, `DiscountRequest`, `DiscountController`, `routes/discounts.php` (8 routes), `resources/js/components/invoice-discounts.tsx`, `tests/Feature/DiscountTest.php`, `tests/frontend/invoice-discounts.test.tsx`.
- Additions to existing files: `InvoiceCalculator::totals()`, `InvoiceItemService` (line lock), `InvoiceService::issue()`, `InvoiceController`, the invoice page, `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `lang/fa-AF.json`, `lang/ps-AF.json`.
- Four permissions, granted to no role. No seed.

**Results**
- `DiscountTest`: 8 tests pass.
- Full PHP suite: 2,289 tests, 2,283 passed, 6 skipped, 0 failed.
- Frontend suite: 809 tests, 808 passed, 1 failed: `master-data-pages.test.tsx`, identity document types "offers translations only with the translation permission". Neither that test nor its page is changed in the working tree by this work.
- `tsc --noEmit` clean; PHPStan clean on the changed `app/` files; Pint applied to the new test.
- Copy of the development database: this migration and `permissions:sync --apply` ran, foreign key check empty, four discount permissions present; copy deleted. The real database is unchanged (same hash before and after).

**Open**
1. The development database is not migrated and permissions are not synced; this needs a backup and the owner's word. A sync there would also add other tables' pending permissions.
2. No role holds `clinic.discounts.*`.
3. Dari and Pashto strings are machine-drafted and need native review.
4. The screen and right-to-left layout are not checked in a real browser.
5. SQLite only; no PostgreSQL concurrency test.
6. Nothing is committed.

**Close:** waits for the owner's sign-off. Table 171 has not been started.

## Close recorded on 30 December 2026

The owner replied **"Sign off and close"** to the question "Do you sign off and close table 170?". **Table 170 `discounts` is closed** on the evidence above. The items under "Open" remain open.
