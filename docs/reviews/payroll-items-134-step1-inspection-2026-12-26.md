# Table 134 `payroll_items` | Step 1 inspection and approval request | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size M (working days 223–224) | **Protected** | **CLOSED (SQLite): approved, built and applied to the development database.** Sections up to "Checkpoints" are the request as it was approved.

## Inspection

- **New app:** nothing is built for `payroll_items`: no migration, model, factory, seeder, policy, request, service, controller, route, page, permission or test.
- **Legacy (`D:\dental\dentalMIS`):** no payroll or commission table, model or page was found, so there is nothing to list or map.
- **Documents:** the data dictionary (S10.04) lists the 7 columns, all Proposed: "keep child rows linked to authorized parent, validate quantities/amounts and prohibit orphan or duplicate records". The HR proposal asks that a deduction keep its type, amount, reason and approving user. The sample entries show Overtime, Bonus, Deduction and Allowance lines.
- **Development database (read-only):** no `payroll_items` table; 0 payrolls, 0 payroll periods, 0 salary structures, 0 commission entries, 4 employees, 2 dentists.

## Dependencies

| Table | Record found |
| --- | --- |
| `clinics` | Owner sign-off, 5 December |
| `doctor_commission_entries` | Closed 26 December, SQLite |
| `payrolls` | Closed 26 December, SQLite |

`PayrollTest` and `DoctorCommissionEntryTest`: 17 passed on in-memory SQLite today.

## Proposed schema

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK to `clinics.id`; from the signed-in clinic |
| `payroll_id` | BIGINT | Yes | `(clinic_id, payroll_id)` to `payrolls` |
| `item_type` | VARCHAR(40) | Yes | `allowance`, `overtime`, `bonus`, `commission`, `deduction`; CHECK and PHP enum |
| `description` | TEXT | No | Up to 500 characters; required for a `deduction` (its reason) |
| `amount` | NUMERIC(19,4) | Yes | Greater than zero; the type decides whether it adds or subtracts |
| `commission_entry_id` | BIGINT | No | `(clinic_id, commission_entry_id)` to `doctor_commission_entries`; required for `commission`, empty otherwise |

No extra column. `UNIQUE (clinic_id, id)`, the card's indexes, restrictive foreign keys, no `deleted_at`. SQLite triggers: lines change only while the payroll is a draft, fixed identity, one commission entry on only one payroll that is not reversed, and a commission line must match its entry. PostgreSQL guards are not written.

## Proposed amounts (changes closed table 133)

- The salary is not copied into lines. `gross` = salary (base + fixed allowance) + all earning lines. `deduction` = sum of deduction lines. `net` = gross − deduction, never below zero.
- **The typed deduction on the payroll form is removed.** Every deduction becomes a line with a reason. No existing data is affected (0 payrolls).
- Each line change recalculates the draft, makes the actor its preparer (so someone else approves where possible) and is audited without amounts.
- Amounts round half-up to the currency's decimal places.
- A dentist paid only by commission needs a salary structure of 0.

## Proposed changes and removal

- Lines are added, edited and **removed only while the payroll is a draft**. Removal is a real delete, audited. The card allows draft deletion only with explicit approval.
- After approval the lines are frozen. To correct them, reverse the payroll and create a new one.

## Proposed commission rules (changes closed table 131)

- A commission line takes an **approved** commission entry of the same employee (through the dentist record), same currency, same legal entity, accrued on or before the period end. Its amount is the earned amount; it is not typed.
- While the entry is on a draft or approved payroll, the commission screen cannot pay or reverse it.
- Marking the payroll paid also marks its commission entries paid, with the same reference, in one transaction. This keeps table 131's rule that an accounting period must be open; otherwise the payroll is not marked paid.
- Reversing a paid payroll **leaves those entries paid**. To pay one again, reverse it on the commission screen and accrue a new one. Table 131's states do not change.
- Entries already paid on the commission screen cannot be added.

## Access, screen and tests

- Permissions `clinic.payroll_items.view`, `.create`, `.update` (update includes removal), default deny, Critical. Every action also needs `clinic.payrolls.view_sensitive`, because a line is an amount. Active clinic administrators only. No role is granted.
- A React lines page for one payroll: list, form, search by description, type filter, pagination, English, Dari and Pashto, right-to-left, validation, loading, empty and access-denied states.
- Tests from the card: audited create and update, cross-clinic refusal, currency rounding; plus draft-only changes, recalculation, no double payment of commission and database guards.
- Checkpoint 19: draft removal only; restore N/A. 21 (Exports): N/A.

## For the owner to decide

1. **Columns:** confirm the 7 definitions and the five item types.
2. **Amounts:** salary stays outside the lines, and deduction lines replace the typed deduction on table 133?
3. **Removal:** allow deleting a line while the payroll is a draft?
4. **Commission:** approve the rules above, including that a reversed paid payroll leaves the entry paid?
5. **Access:** the three permissions plus the payroll amount permission, clinic administrator only?

**Recommended:** yes to 1 to 5. This approval would not cover any development database write, role grant or commit.

## Checkpoints

01 Inspect: evidence above, awaiting acceptance. 02 Approve schema: awaiting written approval. 03–20 and 22–24: not started. 21: N/A proposed.

## Approval

26 December 2026, owner: "Approve as recommended" (decisions 1 to 5). It does not cover a development database write, role grant or commit.

## Implementation

- Migration `database/migrations/finance/2026_12_26_180000_create_payroll_items_table.php`: the 7 columns, constraints and SQLite triggers, including one that holds a commission entry while its payroll is a draft or approved.
- `PayrollItemType`, `PayrollItem`, factory, opt-in demo seeder, `PayrollItems`, `PayrollCommissions`, `PayrollItemPolicy`, request, controller, `routes/payroll-items.php`, three permissions.
- Table 133 changes: totals come from the salary and lines; the typed deduction and draft Edit are gone, and drafts have Recalculate and Lines buttons.
- Table 131 changes: the commission screen refuses to move an entry on an unfinished payroll; marking a payroll paid marks its entries paid and audits each.
- React lines page, Dari and Pashto text (machine drafted, need native review).

Limits:

- PostgreSQL has the constraints only; no guards.
- The lines page offers at most the 100 oldest eligible commissions.
- Apply the 133 and 134 migrations before using this code on a database: payroll pages read `payroll_items`.

## Browser check

Throwaway copy of the development database, Dari: added an overtime and a deduction line, removed the overtime line, and saw the totals follow on the lines page and the payroll list. No console errors. The copy was deleted. The commission flow was checked by tests only, not in the browser.

## Checks

- `PayrollItemTest` 8 and `PayrollTest` 12 passed; `DoctorCommissionEntryTest` 7 passed, including the two new commission cases.
- Full PHP suite: 1,954 tests, 1,950 passed, 4 skipped, 0 failed. It ran on the working tree, which includes another task's uncommitted changes. One return-type edit in `PayrollCommissions` was made during the run.
- Full frontend suite: 603 passed, 1 failed (`master-data-pages`, identity document types "Translations" button; the same failure as before).
- PHPStan and Pint passed on the changed PHP files (`bootstrap/app.php` and `HandleInertiaRequests.php` were not rechecked). `tsc` and the production build passed.
- Not run: PostgreSQL.

26 December 2026, owner: "Accept build". This does not cover a development database write, role grant or commit. Step 7 (Close) remains.

## Development database write

26 December 2026, owner: "Back up and apply".

- Backup `database/backups/database-before-134-payroll-items-20261226-141114.sqlite` (SQLite snapshot, SHA-256 `29edec0cdc35c968cc9feaa6c5bbd07c6e8f709ed5777a4a24e65fd8773099b3`): integrity ok, no foreign key errors, 165 tables. The app was in use at the time.
- Ran only the table 134 migration, then `permissions:sync --apply`.
- After: integrity ok, no foreign key errors, 166 tables, `payroll_items` empty with its 9 triggers. Row changes: `migrations` +1, `permissions` +3, `audit_logs` +3, `audit_log_changes` +9. No role was granted a payroll line permission.
- SHA-256 after: `84ad7c3959bbb9270dd0ebb48ea655868448d2c70a053070142d068edb31dd1e`.

## Closed

26 December 2026, owner: "Close table 134". SQLite only; PostgreSQL guards are not written or tested. No role was granted a payroll line permission. Dari and Pashto text needs native review. Next table: 135 `recurring_expenses`.
