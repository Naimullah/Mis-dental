# Table 133 `payrolls` | Step 1 inspection and approval request | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size L (working days 219–222) | **Protected** | **CLOSED (SQLite): approved, built and applied to the development database.** Sections up to "Checkpoints" are the request as it was approved.

## Inspection

- **New app:** nothing is built for `payrolls`: no migration, model, factory, seeder, policy, request, service, controller, route, page, permission or test. The sheet says "reported partly done"; the only related code is table 132, the `payroll_officer` role and a `payroll_payments` check in `FinancialAccountService`. There is nothing to reuse or rebuild.
- **Legacy (`D:\dental\dentalMIS`):** no payroll table, model, page or fields were found, so there is nothing to list or map. `RbacSeeder.php` defines `payroll.view`, `create`, `approve`, `pay` and `reverse` with no table behind them.
- **Documents:** the data dictionary (S10.03) lists 11 columns, all Proposed, with the rule "Period-close idempotency and approval workflow, no uncontrolled edits after paid". Its status "[~] monthly payroll summary visible" has no matching code in either app. The blueprint adds "approver differs from preparer where staff allows".
- **Development database (read-only, hash unchanged):** no `payrolls` table; 4 employees, 4 branch assignments, **0 salary structures and 0 payroll periods**.

## Dependencies

| Table | Record found |
| --- | --- |
| `clinics`, `users` | Owner sign-off, 5 December |
| `currencies` | SQLite acceptance, 7 December |
| `employees` | SQLite acceptance, 7 December (table 38) |
| `payroll_periods` | Closed 26 December, SQLite only |
| `employee_salary_structures` (needed for amounts, not on the card) | Closed 23 December |
| `employee_branch_assignments` (links an employee to a legal entity) | Closed 23 December |

The `Employee*` tests and `PayrollPeriodTest` passed on in-memory SQLite today: 35 passed, 1 skipped.

## Proposed schema

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK to `clinics.id`; from the signed-in clinic |
| `period_id` | BIGINT | Yes | `(clinic_id, period_id)` to `payroll_periods` |
| `employee_id` | BIGINT | Yes | `(clinic_id, employee_id)` to `employees` |
| `currency_code` | CHAR(3) | Yes | FK to `currencies.code` |
| `status` | VARCHAR(40) | Yes | `draft`, `approved`, `paid`, `reversed`; CHECK and PHP enum |
| `gross_snapshot` | NUMERIC(19,4) | Yes | Not negative |
| `deduction_snapshot` | NUMERIC(19,4) | Yes | From 0 to gross |
| `net_snapshot` | NUMERIC(19,4) | Yes | Gross minus deduction |
| `approved_by` | BIGINT | No | FK to `users.id` |
| `approved_at` | TIMESTAMPTZ | No | Set together with `approved_by`, at approval |

Additive:

- **`prepared_by`** BIGINT, required, FK to `users.id`: the last person who created or edited the draft. Without it the "approver differs from preparer" rule cannot be enforced.
- `UNIQUE (clinic_id, id)` for tables 134, 136 and 138. One payroll that is not reversed per clinic, period and employee.
- Indexes as on the card. Restrictive foreign keys. No `deleted_at` (protected table).
- SQLite triggers: no delete, fixed identity, allowed moves only, amounts frozen after `draft`. PostgreSQL guards are not written.

## Proposed amounts

- `gross` = `base_salary` + `fixed_allowance` from the **approved** salary structure that covers the **whole** period. The currency comes from it. Gross is never typed.
- **No proration.** An employee who joins, leaves or changes salary inside a period has no single covering structure and is refused, with the reason shown.
- `deduction` is typed by the preparer (default 0) until table 134 `payroll_items` calculates it. `net` = gross minus deduction.
- Values round half-up to the currency's decimal places.
- Approval is refused if the salary structure no longer matches the draft; saving the draft again refreshes it.
- **Doctor commissions are not included.** Table 131 already has its own "mark paid", so tables 134 and 138 must prevent paying one twice.

## Proposed states and allowed changes

| From | Named action | To |
| --- | --- | --- |
| (new) | Create | `draft` |
| `draft` | Edit | `draft` |
| `draft` | Approve | `approved` |
| `draft` | Void, with reason | `reversed` |
| `approved` | Mark paid, with a typed payment reference | `paid` |
| `approved` | Reverse, with reason | `reversed` |
| `paid` | Reverse, with reason and reference | `reversed` |
| `reversed` | none | final |

- Drafts are never deleted; a wrong one is voided. There is no return from `approved` to `draft`: reverse it and create a new one.
- Reasons and references are kept in the signed audit log. Refused moves are audited.
- **Mark paid moves no money** and creates no payment record. Table 138 `payroll_payments` takes it over.
- The approver must differ from the preparer when the clinic has another active administrator.
- An employee needs a branch assignment in the period's legal entity that overlaps the period, and must be `active` or `on_leave`.

Effect on payroll periods (additive change to table 132):

- Payrolls are created and edited only while the period is `processing`.
- A period with any payroll can no longer return to open.
- A period cannot close while a payroll is `draft` or `approved`.
- A payroll may still be reversed after its period has closed, but no replacement can be created in that period.

## Access, screen and tests

- Permissions `clinic.payrolls.view`, `.view_sensitive`, `.create`, `.update`, `.approve`, `.pay`, `.reverse`, default deny, all Critical. Without `view_sensitive` a user sees employee, period and status but no amounts and cannot change anything. Same pattern as salary structures.
- Active clinic administrators only. No role is granted the permissions.
- React workflow page with one button per action; search by employee name or number, filters for period and status, pagination, English, Dari and Pashto, right-to-left, validation, loading, empty and access-denied states. Amounts are not searchable or sortable. One payroll is created at a time (no bulk run).
- Tests from the card: audited create and update, cross-clinic refusal, invalid moves, currency rounding, no double payment; plus period rules, amount redaction and database guards.
- Checkpoint 19 (Delete / restore) and 21 (Exports): N/A.

## For the owner to decide

1. **Columns:** confirm the 11 definitions, plus `prepared_by` and the uniqueness rules.
2. **Amounts:** gross from one approved salary structure covering the whole period, **no proration**, deduction typed by hand for now?
3. **States:** approve the moves above, including void from draft and reversal of a paid payroll?
4. **Mark paid:** add it now with a typed reference, as for doctor commissions? The alternative is no payment action until table 138.
5. **Period rules:** approve the three new limits on payroll periods, and reversal after closing?
6. **Access:** the seven permissions, clinic administrator only?

**Recommended:** yes to 1 to 6. This approval would not cover any development database write, role grant or commit.

Before anyone can use payroll in the development database, a role needs the salary structure and payroll period permissions; none has them.

## Checkpoints

01 Inspect: evidence above, awaiting acceptance. 02 Approve schema: awaiting written approval. 03–18, 20 and 22–24: not started. 19 and 21: N/A proposed.

## Approval

26 December 2026, owner: "Approve as recommended" (decisions 1 to 6). It does not cover a development database write, role grant or commit.

## Implementation

- Migration `database/migrations/finance/2026_12_26_150000_create_payrolls_table.php`: 12 columns (11 from the card plus `prepared_by`), constraints, one live payroll per period and employee, and SQLite triggers, including two rules on `payroll_periods` moves.
- `PayrollStatus`, `Payroll`, factory, opt-in demo seeder (local and test SQLite only).
- `PayrollAmounts` (eligibility and amounts), `Payrolls` (named moves, audited, no amounts in audit records), `PayrollPolicy`, `PayrollRequest`, `PayrollController`, `routes/payrolls.php`, seven permissions.
- `PayrollPeriods` service: a period with payrolls cannot return to open, and cannot close while one is a draft or approved.
- React page, sidebar link, Dari and Pashto text.

Limits:

- PostgreSQL has the constraints only; no guards.
- Payroll amounts are written through the model, so a database query listener would see them. Salary structures hide them from query events too. No such listener is part of this change.
- A role needs the salary structure, payroll period and payroll permissions before the page is usable.

## Browser check

Throwaway copy of the development database, Dari, right to left: created a draft (gross 26,500, deduction 500, net 26,000), approved, marked paid with a reference, reversed. No console errors. At a narrow window the table scrolls sideways; at 1440 pixels wide all columns and actions fit. The copy was deleted and the development database hash was unchanged.

## Checks

- `PayrollTest`: 12 passed (254 assertions). `payrolls.test.tsx`: 7 passed.
- Full PHP suite: 1,944 tests, 1,940 passed, 4 skipped, 0 failed. It ran on the working tree, which includes another task's uncommitted changes; type-only edits to the payroll files during the run were followed by a second `PayrollTest` pass.
- Full frontend suite: 597 passed, 1 failed (`master-data-pages`, identity document types "Translations" button; the same failure as before this table).
- PHPStan passed on the changed PHP files. `tsc` and the production build passed. Pint passed on the new files and finance migration; `DoctorCompensationContracts.php` (not changed here) fails it, and `bootstrap/app.php` and `HandleInertiaRequests.php` fail as their committed versions do.
- Not run: PostgreSQL.

26 December 2026, owner: "Accept build". This does not cover a development database write, role grant or commit. Step 7 (Close) remains.

## Development database write

26 December 2026, owner: "Back up and apply".

- Backup `database/backups/database-before-133-payrolls-20261226-134945.sqlite`: identical to the database before the write (SHA-256 `a2b80beab41b1d215424177c67a87c44f6ca654b79f0474af14cecad800025c6`), integrity ok, no foreign key errors, 164 tables.
- Ran only the table 133 migration, then `permissions:sync --apply`. Other pending migrations were left pending.
- After: integrity ok, no foreign key errors, 165 tables, `payrolls` empty with its 10 triggers. Row changes: `migrations` +1, `permissions` +7, `audit_logs` +7, `audit_log_changes` +21. No role was granted a payroll permission.
- SHA-256 after: `6cc56f4bcd20d5d565fe8a5fbcfc685faca3c84c8fa30e3eb4cd85b703055b43`.

## Closed

26 December 2026, owner: "Close table 133". SQLite only; PostgreSQL guards are not written or tested. No role was granted a payroll permission. Next table: 134 `payroll_items`.
