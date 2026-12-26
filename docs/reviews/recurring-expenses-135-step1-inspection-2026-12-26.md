# Table 135 `recurring_expenses` | Step 1 inspection and approval request | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size M (working days 225–226) | **Mutable** | **CLOSED on 26 December.**

## Inspection

- **New app:** nothing is built for `recurring_expenses`: no migration, model, factory, seeder, policy, request, service, controller, route, page, permission or test.
- **Legacy (`D:\dental\dentalMIS`):** no recurring expense table, model or page. `RbacSeeder.php` defines `expenses.view`, `create`, `approve` and `reverse` with no table behind them, so there is nothing to list or map.
- **Documents:** the data dictionary (S10.05) lists the 11 columns, all Proposed: "template/schedule only, not itself a paid expense". The HR proposal (32.1) says the same: a real expense must be created and approved each period. The sample entries show monthly and quarterly templates.
- **Development database (read-only):** no `recurring_expenses` or `expenses` table; 16 expense categories, 32 translations, 2 clinics with one branch each.

## Dependencies

| Table | Record found |
| --- | --- |
| `clinics` | Owner sign-off, 5 December |
| `clinic_branches` | SQLite acceptance, 7 December |
| `currencies` | SQLite acceptance, 7 December |
| `expense_categories` | Closed 23 December, SQLite |

Expense category, branch and schema tests matched by name: 46 passed on in-memory SQLite today.

## Proposed schema

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK to `clinics.id`; from the signed-in clinic |
| `branch_id` | BIGINT | No | `(clinic_id, branch_id)` to `clinic_branches`; empty means the whole clinic |
| `category_id` | BIGINT | Yes | `(clinic_id, category_id)` to `expense_categories`; must be active when chosen |
| `title` | VARCHAR(180) | Yes | Not blank |
| `expected_amount` | NUMERIC(19,4) | Yes | Greater than zero, rounded to the currency |
| `currency_code` | CHAR(3) | Yes | FK to `currencies.code`; must be active when chosen; the branch currency is preselected |
| `frequency` | VARCHAR(40) | Yes | `weekly`, `monthly`, `quarterly`, `yearly`; CHECK and PHP enum |
| `starts_on` | DATE | Yes | A real date |
| `next_due_on` | DATE | Yes | Not before `starts_on` |
| `is_active` | BOOLEAN | Yes | Default true; false means paused |

Additive:

- **`deleted_at`** (the card's proposed lifecycle), nullable, for archive and restore.
- `UNIQUE (clinic_id, id)`; one unarchived title per clinic and branch, ignoring case.
- Indexes as on the card; restrictive foreign keys. SQLite triggers: no hard delete, fixed `id` and `clinic_id`. PostgreSQL gets constraints only.

## Proposed behaviour

- A template only: it creates no expense, journal or payment, and nothing runs on a schedule.
- `next_due_on` is typed by the user and starts as `starts_on`. Table `expenses` can advance it later.
- Archive and restore use the update permission. Restore is refused if the branch or title now conflicts, or the category or currency is inactive.
- Every change and refusal is audited.

## Proposed access

- Permissions `clinic.recurring_expenses.view`, `.create`, `.update`, default deny, High sensitivity. No role is granted them.
- **Branch templates:** a user sees and changes only those of branches where their membership holds the permission.
- **Whole-clinic templates** (no branch): clinic administrators only.

## Screen and tests

- One React page: list, form, search by title; filters for branch, category, frequency, state (active, paused, archived); sorting by next due date and title; pagination. Category names in the user's language where a translation exists. English, Dari and Pashto, right-to-left, validation, loading, empty and access-denied states.
- Tests from the card: audited create and update, cross-clinic refusal, currency rounding, isolation, a user without the branch is denied; plus archive and restore and database guards.
- Checkpoint 21 (Exports): N/A.

## For the owner to decide

1. **Columns:** confirm the 11 definitions, `deleted_at` and the title uniqueness rule.
2. **Frequencies:** `weekly`, `monthly`, `quarterly`, `yearly`?
3. **Behaviour:** a template only, with the next due date typed by hand?
4. **Access:** branch templates by branch permission, whole-clinic templates for clinic administrators only?

**Recommended:** yes to 1 to 4. This approval would not cover any development database write, role grant or commit.

## Checkpoints

01 Inspect: evidence above, awaiting acceptance. 02 Approve schema: awaiting written approval. 03–20 and 22–24: not started. 21: N/A proposed.

## Approval | 26 December 2026

The owner replied **"Approve as recommended"**: all four points approved.

## Implementation | 26 December 2026

- **Built:** migration `database/migrations/finance/2026_12_26_200000_create_recurring_expenses_table.php`; `RecurringFrequency`, `RecurringExpense` model, factory and `RecurringExpenseSeeder` (opt-in demo row, local/testing SQLite); `RecurringExpensePolicy`, request, `RecurringExpenses` service, controller, `routes/recurring-expenses.php`; permissions `clinic.recurring_expenses.view` / `.create` / `.update`; page `clinic/recurring-expenses` and sidebar link; Dari and Pashto strings (machine drafted, need native review).
- **Shared files touched:** `bootstrap/app.php`, `Permission.php`, `config/permissions.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, the two language files. A broken "All branches" string (question marks, already committed) was repaired in both. Six other broken strings remain in those files.
- A route has no `clinic.permission` middleware, because it admits administrators only; the policy checks each branch.

## Checks

- Full PHP suite: 1963 tests, 1959 passed, 4 skipped, 0 failed (the policy's list return was retyped during the run). `RecurringExpenseTest` rerun afterwards: 9 passed. Frontend: `recurring-expenses.test.tsx` 5 passed; full suite 608 passed, 1 failed (the known identity document types "Translations" test).
- Pint and PHPStan passed on the new PHP files, `Permission.php` and `config/permissions.php`; `bootstrap/app.php` and `HandleInertiaRequests.php` not checked. `tsc` and `npm run build` passed.
- Browser, on a throwaway copy of the database: list, create in English, Dari right to left, no console errors. Edit, archive and restore checked by tests only. The server and the copy were removed.
- PostgreSQL not run; it has constraints only.

## Development database

Written after acceptance; see below.

## Acceptance | 26 December 2026

The owner replied **"Accept build"**. Checkpoints 01–20, 22 and 23 accepted on the evidence above (21 N/A). 24 (close) is left for the owner's word.

## Development database write | 26 December 2026

The owner replied **"Back up and apply"**.

- Backup: `database/backups/database-before-135-recurring-expenses-20261226-143144.sqlite` (VACUUM INTO, integrity ok, 0 foreign key errors, 166 tables).
- Applied this migration only, then `permissions:sync --apply`.
- After: integrity ok, 0 foreign key errors, 167 tables, `recurring_expenses` empty with its 3 triggers, migrations 172 to 173, permissions 407 to 410, audit_logs 1608 to 1611, audit_log_changes 1316 to 1325. No role grants; the demo seeder was not run.

## Closure | 26 December 2026

The owner replied **"Close table 135"**: checkpoint 24 accepted. SQLite only; PostgreSQL guards are not written or tested. No role was granted a recurring expense permission. Next table: 136 `payroll_branch_allocations`.
