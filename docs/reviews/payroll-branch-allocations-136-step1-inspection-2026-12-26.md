# Table 136 `payroll_branch_allocations` | Step 1 inspection and approval request | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size S (working day 227) | **Protected** | **CLOSED on 26 December.**

## Inspection

- **New app:** nothing is built for `payroll_branch_allocations`: no migration, model, seeder, policy, request, service, controller, route, page, permission or test.
- **Legacy (`D:\dental\dentalMIS`):** no payroll tables or models; only payroll or salary wording in the access seeder and labels. Nothing to list or map.
- **Documents:** the data dictionary (S10.06) lists the 5 columns, all Proposed: "cross-branch cost allocations must sum to approved total without double count". For `payroll_payments` (table 138) it says: "pay once, allocate branches via payroll_branch_allocations".
- **Development database (read-only):** no payroll periods, payrolls or lines; 2 clinics with one branch each, 4 employees with 4 branch assignments.

## Dependencies

| Table | Record found |
| --- | --- |
| `clinics` | Owner sign-off, 5 December |
| `clinic_branches` | SQLite acceptance, 7 December |
| `payrolls` | Closed 26 December, SQLite only |

Payroll, payroll line, branch and clinic schema tests matched by name: 42 passed on in-memory SQLite today.

## Proposed schema

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK to `clinics.id`; from the signed-in clinic |
| `payroll_id` | BIGINT | Yes | `(clinic_id, payroll_id)` to `payrolls` |
| `branch_id` | BIGINT | Yes | `(clinic_id, branch_id)` to `clinic_branches` |
| `share_percent` | NUMERIC(9,5) | Yes | Greater than 0, at most 100 |

Additive:

- One row per payroll and branch, so no branch is counted twice.
- Indexes as on the card; restrictive foreign keys.
- SQLite triggers: rows are added, changed or removed only while the payroll is a draft; a payroll with rows cannot be approved unless they total exactly 100. PostgreSQL gets constraints only.

## Proposed behaviour

- A payroll's split is saved as a whole and must total exactly 100.00000.
- Only percentages are stored. The page shows each branch's share of the gross (cost) and net (paid) amounts, rounded to the currency so the shares add up to the payroll's figure.
- **Draft:** the split can be replaced or cleared. Replacing deletes the old draft rows, with the old and new shares audited. The card allows this only with your approval.
- **Approved, paid or reversed:** frozen. To correct it, reverse the payroll and make a new one.
- A split is **optional**: a payroll without one can still be approved and stays unallocated. Approval does not create one.
- A branch qualifies if the employee has an assignment there during the period and it belongs to the period's legal entity.

## Proposed access

- Permissions `clinic.payroll_branch_allocations.view`, `.create`, `.update`, default deny, Critical sensitivity. No role is granted them.
- Clinic administrators only, who also need the payroll `view` and `view_sensitive` permissions.
- **Branch limit:** rows and amounts of a branch are shown only where the user's membership holds `view`. Saving or clearing a split needs `create` or `update` at every branch in the old and new split.

## Screen and tests

- One React page: list of payrolls with their split, search by employee name or number, filters for period, branch and state (allocated, unallocated), sorting and pagination, and a form for one payroll's split. English, Dari and Pashto, right-to-left, validation, loading, empty and access-denied states.
- Tests from the card: audited create and update, cross-clinic refusal, isolation, a user without the branch is denied; plus the 100 total, rounding of shares, the freeze after approval and database guards.
- Checkpoint 21 (Exports): N/A.

## For the owner to decide

1. **Columns:** confirm the 5 definitions and one row per payroll and branch.
2. **Draft editing:** may a draft's split be replaced or cleared, and frozen once approved?
3. **Optional:** may a payroll be approved without a split?
4. **Branches:** only branches where the employee is assigned during the period?
5. **Access:** clinic administrators only, limited to their permitted branches?

**Recommended:** yes to 1 to 5. This approval would not cover any development database write, role grant or commit.

## Checkpoints

01 Inspect: evidence above, awaiting acceptance. 02 Approve schema: awaiting written approval. 03–20 and 22–24: not started. 21: N/A proposed.

## Approval | 26 December 2026

The owner replied **"Approve as recommended"**: all five points approved.

## Implementation | 26 December 2026

- **Built:** migration `database/migrations/finance/2026_12_26_220000_create_payroll_branch_allocations_table.php`; `PayrollBranchAllocation` model, factory and seeder (opt-in demo, local/testing SQLite); `PayrollBranchAllocationPolicy`, request, `PayrollBranchAllocations` service, `PayrollShares` (rounding), controller, `routes/payroll-allocations.php`; permissions `clinic.payroll_branch_allocations.view` / `.create` / `.update`; page `clinic/payroll-allocations` and sidebar link; Dari and Pashto strings (machine drafted, need native review).
- **Shared files touched:** `bootstrap/app.php`, `Permission.php`, `config/permissions.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, the two language files.
- **Rounding:** each branch's amount is rounded down to the currency, then the units left over go to the branches that lost the most. The parts always add up to the payroll figure.
- **Consequence of the branch limit:** to split a payroll across two branches, the administrator needs a membership with the permission in both.
- Audit records use the entity `payroll` and hold percentages only.

## Checks

- Full PHP suite: 1973 tests, 1969 passed, 4 skipped, 0 failed (two PHPStan type fixes, in `PayrollShares` and the migration, were made during the run). `PayrollBranchAllocationTest` after those fixes: 10 passed. Frontend: `payroll-allocations.test.tsx` 5 passed; full suite 613 passed, 1 failed (the known identity document types "Translations" test).
- Pint and PHPStan passed on the new PHP files, `Permission.php` and `config/permissions.php`; `bootstrap/app.php` and `HandleInertiaRequests.php` not checked. `tsc` and `npm run build` passed.
- Browser, on a throwaway copy of the database with one demo payroll: list, save a 100% split in English, Dari right to left, no console errors. Change, clear, a two-branch split and the freeze were checked by tests only. The server and the copy were removed.
- PostgreSQL not run; it has constraints only.

## Development database

Written after acceptance; see below.

## Acceptance | 26 December 2026

The owner replied **"Accept build"**. Checkpoints 01–20, 22 and 23 accepted on the evidence above (21 N/A). 24 (close) is left for the owner's word.

## Development database write | 26 December 2026

The owner replied **"Back up and apply"**.

- Backup: `database/backups/database-before-136-payroll-allocations-20261226-145538.sqlite` (VACUUM INTO, integrity ok, 0 foreign key errors, 167 tables).
- Applied this migration only, then `permissions:sync --apply`.
- After: integrity ok, 0 foreign key errors, 168 tables, `payroll_branch_allocations` empty with its 6 triggers, migrations 173 to 174, permissions 410 to 413, audit_logs 1611 to 1614, audit_log_changes 1325 to 1334. No role grants; the demo seeder was not run.

## Closure | 26 December 2026

The owner replied **"Close table 136"**: checkpoint 24 accepted. SQLite only; PostgreSQL guards are not written or tested. No role was granted a payroll allocation permission. Next table: 137 `journal_entries`.
