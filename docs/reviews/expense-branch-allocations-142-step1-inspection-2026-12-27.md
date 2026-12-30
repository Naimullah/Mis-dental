# Table 142 `expense_branch_allocations` | Closed 29 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size S · 1 day

**Approved for implementation on 27 December 2026.** The owner wrote "Approve as recommended". Development database, permission sync, commit and push are not covered.

## Inspection

- **New app:** no migration, model, route, service or page. Only `Expenses::checkDependencies` names the table: any row blocks archive and restore of the expense.
- **Legacy (`D:\dental\dentalMIS`):** no expense tables (table 139 search); nothing to map.
- **Dependencies:** `clinics`, `clinic_branches` and `expenses` exist in the development database; `expenses` is closed and has no rows.
- **Pattern to follow:** table 136 `payroll_branch_allocations`.

## Columns (data dictionary)

| Column | Type | Null | Constraint |
| --- | --- | --- | --- |
| id | BIGINT identity | No | PK |
| clinic_id | BIGINT | No | FK clinics |
| expense_id | BIGINT | No | `(clinic_id, expense_id)` to expenses |
| branch_id | BIGINT | No | `(clinic_id, branch_id)` to clinic_branches |
| share_percent | NUMERIC(9,5) | No | Above 0, at most 100 |

One row per expense and branch. Restrictive foreign keys and indexes. No timestamps or soft delete.

## Proposed rules

1. A split is saved or cleared as a whole and must total exactly 100.
2. **Only while the expense is `recorded`** and not archived. Approval, rejection and voiding freeze it. An already approved expense cannot be split.
3. A split is **optional**. An expense with one cannot be approved unless it still totals 100 and every branch is still eligible.
4. **Eligible branches:** active branches of the same legal entity as the expense's branch. The expense's own branch need not be among them. While a split exists, the expense cannot move to a branch of another legal entity.
5. Only percentages are stored. The page shows each branch's amount, rounded to the currency so the parts add up to the expense amount.
6. **A split no longer blocks archive or restore.** It is part of the expense; today's rule would leave a rejected expense with a split unarchivable for good.
7. Changes replace the rows while recorded; old and new percentages are audited.

## Proposed access

- `clinic.expense_branch_allocations.view`, `.create`, `.update`, default deny; no role is granted them. Also needs expense view.
- Branch scoped like the other expense tables: saving or clearing needs the permission at the expense's branch and at every branch in the old and new split. Rows of a branch are shown only with view there.

## Screen and tests

- One page: expenses with their split, search by number or title, filters for branch and state (split, not split), sorting, pagination, and a form for one expense. English, Dari, Pashto, right to left.
- Tests: audited create and update, cross-clinic refusal, isolation, user without the branch denied, the 100 total, rounding, the freeze after approval, database guards. Browser check on a copy.
- Not included: exports, journal entries (table 143 onwards), splitting payments by branch. PostgreSQL gets constraints only.

## For the owner to decide

Approve the five columns and rules 1 to 7. Rule 6 changes a table 139 behaviour. Approval does not cover a development database write, permission sync, commit or push.

## Committed | 27 December 2026

The owner replied **"commit tables 142 and 143"**. The building session left no implementation or browser-check record, and no acceptance or closure by the owner is recorded here.

Checked before committing (in-memory SQLite): expense, journal entry, chart of accounts and payroll payment server tests 92 passed; expense and journal screen tests 43 passed; Pint, PHPStan (table 142 files) and `tsc` passed. Not checked then: the screen in a browser. The migration is not applied to the development database and its permissions are not synced.

## Reinspection and build review | 29 December 2026

**Accepted and closed on 29 December 2026.** The 27 December written approval covers the five definitions and rules above. Commit `76d1d09` implemented them. The accepted changes below required no additional migration or new column.

### Inspection evidence

- The [migration](../../database/migrations/finance/2026_12_27_070000_create_expense_branch_allocations_table.php) defines the five required columns above. SQLite uses its 64-bit integer primary key with autoincrement. The unique index on `(clinic_id, expense_id, branch_id)` prevents a second share for the same branch. Both parent references include the clinic. Another index covers `(clinic_id, branch_id)`.
- [Model](../../app/Models/Finance/ExpenseBranchAllocation.php), [factory](../../database/factories/Finance/ExpenseBranchAllocationFactory.php), [opt-in seeder](../../database/seeders/Finance/ExpenseBranchAllocationSeeder.php), [routes](../../routes/expense-allocations.php), [controller](../../app/Http/Controllers/Clinic/Finance/ExpenseBranchAllocationController.php), [request](../../app/Http/Requests/ExpenseBranchAllocationRequest.php), [policy](../../app/Policies/ExpensePolicy.php), [service](../../app/Services/Finance/ExpenseBranchAllocations.php) and [React page](../../resources/js/pages/clinic/expense-allocations/index.tsx) are present.
- Legacy search in `D:\dental\dentalMIS` found only generic expense permissions in the RBAC seeder. Read-only schema checks of `database/database.sqlite` and `database/p03_dev.sqlite` found no matching expense or allocation table. There are no legacy fields to list.
- [Clinics](../../P05-module-review.md#L345) received owner sign-off on 5 December. [Clinic branches](Dental-MIS-v5.1-CRUD-inspection.md#L1097) received SQLite-only acceptance on 7 December. [Expenses](expenses-139-step1-inspection-2026-12-26.md) closed on 27 December within the tested scope. All three are present in development SQLite. Table 142 is absent there.

### Accepted changes

- Require allocation view with create or update. Check permissions under the clinic lock for the expense branch and every previous and proposed branch. A suspended branch now prevents replacement or clearing until authorized access returns. The former test allowed removing such a branch without permission.
- Show archived expenses with existing splits as read-only history. Clearing remains limited to an unarchived recorded expense under rules 1, 2 and 7. The audit preserves previous percentages. There is no separate allocation soft delete or restore.
- Show validation feedback for invalid shares and totals. Keep the form and branch choices unavailable when any existing share is hidden.

### Verification

- [Backend](../../tests/Feature/ExpenseBranchAllocationTest.php) with `ExpenseTest` on in-memory SQLite passed 24 tests with 499 assertions. Coverage includes migration and database guards, repeated seeding, audited changes, exact totals and rounding, duplicate and excessive precision rejection, foreign clinic links and writes, restricted branches, rejection, void, approval, archive and restore, search, filters, sorting and page two.
- [Frontend](../../tests/frontend/expense-allocations.test.tsx) with `expenses.test.tsx` passed 13 tests, including loading, validation and translations.
- Headless Edge rendered the React components with application CSS, synthetic Inertia data and intercepted requests. English, Dari and Pashto passed form, empty and access-denied checks. At 375 and 1280 pixels the form had no document overflow, Dari and Pashto were RTL and percentage inputs stayed LTR. Save was disabled at 33.33333% and enabled after adding 66.66667%. HTTP writes were tested separately in Laravel.
- Reviewed the scoped diff. Pint and PHPStan passed for the changed PHP files. TypeScript and scoped `git diff --check` passed. No PostgreSQL run, persistent migration, permission sync, role grant or live browser write. PostgreSQL has constraints only under the approved scope.

### Micro-checkpoints

The owner accepted all 23 applicable checkpoints. Checkpoint 21 is outside the approved scope.

- [x] 01 Inspect
- [x] 02 Approve schema (owner, 27 December 2026)
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP
- [x] 11 Listing
- [x] 12 Search
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- [x] 19 Delete / restore (recorded split clearing and parent archive / restore only)
- [x] 20 Localization
- 21 Exports is N/A because the approved scope excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

### Owner sign-off | 29 December 2026

The project owner wrote **“Accept build and close table 142”**. This closes table 142 within the verified SQLite and browser scope above. PostgreSQL verification and deployment remain separate. No database changes, permission synchronization or role grants were made at closure. Work stopped at table 142.

## Development SQLite migration | 29 December 2026

The owner subsequently requested migration and commit of the table 142 changes. The original migration was already tracked in `76d1d09`.

- Created and verified `database/backups/database-before-142-expense-branch-allocations-20261229-112728.sqlite`. The backup passed the SQLite integrity check with zero foreign key violations.
- Rehearsed the migration and rollback on a temporary copy. Rollback restored the original 183 tables and 188 migration records.
- Applied only `2026_12_27_070000_create_expense_branch_allocations_table` to development SQLite. After reconnecting, verified 184 tables and 189 migration records, five allocation columns, three foreign keys, two indexes, seven triggers and zero allocation rows. Integrity passed with zero foreign key violations.
- Permission and role grant counts remained at 448 and 781. The three allocation permissions still need synchronization and grants before users can access the page.
- Reran the expense and allocation suites. In-memory SQLite passed 24 tests with 499 assertions. React passed 13 tests.

## Permission synchronization and role grants | 29 December 2026

The owner requested permission synchronization and role grants after migration. The local role matrix assigns clinic permissions to the shared `clinic_admin` role. That role already held `clinic.expenses.view`.

- Verified backup `database/backups/database-before-142-allocation-access-20261229-113132.sqlite` and rehearsed the change on a temporary copy.
- Used the application catalog and role matrix services to add only `clinic.expense_branch_allocations.view`, `.create` and `.update` and grant all three to `clinic_admin`. The catalog grew from 448 to 451 entries and grants from 781 to 784. All previous grants remained intact.
- After reconnecting, verified six signed audit records, SQLite integrity, zero foreign key violations and an empty repeat plan. Both eligible administrators passed all three allocation policy checks in their existing branches.
