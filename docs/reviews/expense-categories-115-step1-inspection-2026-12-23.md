# 115 expense_categories | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 115.

## Step 1 findings

- **New app:** nothing exists: no migration, model, service, route, page, permission or test.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Data dictionary** (row T07.02): the five columns below, all "Proposed".
- **Dependencies:** `clinics` is in use. Later users: `expense_category_translations`, `recurring_expenses`, `expenses`.
- **Other work:** tables 113 and 114 are being changed in this folder by someone else; no file for 115 exists there.

## Step 2 proposal

**Schema (one additive migration)**
1. The five columns: `id`, `clinic_id`, `code` VARCHAR(40), `name` VARCHAR(180), `is_active`.
2. Unique code within the clinic; uppercase letters, digits and underscore, 2 to 40 characters. Unique (`clinic_id`, `id`) so later finance tables can use composite clinic keys.
3. **No `deleted_at`:** deactivate and activate stand in for delete and restore. Triggers block delete and any change of clinic or code.

**Behavior and access**
4. **Clinic-scoped access**, like the other finance screens (financial accounts, salary structures): pages under `/clinic/{clinic}/expense-categories`, permissions `clinic.expense_categories.view` / `.create` / `.update`, for that clinic's administrator. Default deny; another clinic gets "access denied". This follows the sheet's "Tenant / Clinic Admin", unlike the recent platform-wide gates.
5. Create, rename, activate, deactivate. A closed or inactive clinic cannot be changed. Every change and refused duplicate is audited.

**Screen and data**
6. List with search by code or name, status filter, sorting, pagination and a form; sidebar link in the clinic portal; English, Dari and Pashto; right to left; loading, empty and access-denied states.
7. Model, factory and an idempotent seeder for the demo clinics (local and testing only): Rent, Utilities, Dental supplies, Laboratory fees, Equipment maintenance, Marketing, Office expenses, Other. Names in English; translations are table 117.
8. Tests, including the sheet's three cases. Exports: N/A.
9. The migration, seeder and permission sync are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**: all nine points approved (clinic-scoped access, no soft delete).

**Built:** migration `database/migrations/finance/2026_12_23_170000_create_expense_categories_table.php` (PostgreSQL branch written, never run); `ExpenseCategory` model, factory, `ExpenseCategorySeeder`; `ExpenseCategoryPolicy`, request, `ExpenseCategories` service, clinic controller, `routes/expense-categories.php`; permissions `clinic.expense_categories.view` / `.create` / `.update`; page `clinic/expense-categories`, sidebar link; Dari and Pashto strings (machine drafted). Shared files touched: `Permission.php`, `config/permissions.php`, `bootstrap/app.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, the two language files.

**Checks:** `ExpenseCategoryTest` 9 pass; page test 5 pass; Pint and PHPStan clean on the table's files; Vitest 532 of 533 (table 094's known case); build passes. Full PHP suite 1819 tests: 1723 passed, 87 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures. Two earlier runs failed broadly while other work on tables 112 and 116 was mid-edit in the shared permission files.

**Development database:** unchanged. On a copy, migration, seeder (16 rows in 2 clinics) and permission sync ran cleanly. The sync grants nothing: **no role has the new permissions**, so no clinic administrator can open the page until they are granted.

**Not done:** no browser check; native translation review.

Proposed for acceptance: 01–20, 22, 23. N/A: 21 (no export).


## Acceptance and development database migration | 23 December 2026

The owner replied **"Accept and migrate"**: checkpoints 01–20, 22 and 23 accepted on the evidence above (21 N/A), and the migration, seeder and permission sync approved for the real development database.

- Backup first: `database/backups/database-before-115-expense-categories-20261223-133708.sqlite` (integrity ok).
- Only the 115 migration and `ExpenseCategorySeeder` were run; 17 migrations remain pending, including those of other work in progress.
- `permissions:sync --apply`: permissions 349 to 358 (3 for this table and 6 for branch service prices and chart of accounts from other work, as told to the owner). Role grants (652) and user roles (5) unchanged.
- Checked: 16 categories in 2 clinics, 16 audit records, 2 triggers, integrity ok. Not opened in a browser.

24 (close) is left for the owner's word. No role holds the new permissions yet.

The owner replied **"Close 115"**: checkpoint 24 accepted. Table 115 `expense_categories` is closed.

Carried forward: no browser check; Dari and Pashto strings need native review; no role holds the new permissions, so no clinic administrator can open the page yet. Next table on the sheet: 116 `chart_of_accounts` (being built by other work).


## Role grant on the development database | 23 December 2026

The owner asked: **"grant the clinic administrator role the expense category permissions"**. Granted `clinic.expense_categories.view`, `.create` and `.update` to the system `clinic_admin` role (local SQLite only), with one `permission.granted` audit record each, the same way `ClinicAdminPatientAccessSeeder` does it. This bypassed the role change-request approval workflow. Backup first: `database/backups/database-before-expense-grants-20261223-133833.sqlite`. Role grants 652 to 655. One administrator in each of the two active clinics can now view the page. Not checked in a browser.
