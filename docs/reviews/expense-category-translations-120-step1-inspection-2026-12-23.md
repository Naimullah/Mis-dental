# 120 expense_category_translations | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 120.

## Step 1 findings

- **New app:** nothing exists for this table (no migration, model, route, service or page).
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** `clinics` and `locales` in use; `expense_categories` is table 115, closed today (16 rows on the development database; clinic portal page, permissions `clinic.expense_categories.view` / `.create` / `.update`; its `name` column is a single-language name).
- **Languages:** both clinics have en, fa-AF and ps-AF enabled; defaults are en (clinic 1) and fa-AF (clinic 2).

## Step 2 proposal

**Table**
1. New `expense_category_translations`: `clinic_id`, `category_id`, `locale_code` (FK `locales.code`), `display_name` VARCHAR(160), plus `deleted_at` (the sheet's lifecycle line). Primary key `category_id` + `locale_code`; composite foreign key `clinic_id` + `category_id` to `expense_categories`; indexes on clinic and language. Database rules: name not blank and at most 160; a row cannot move to another category, clinic or language; no hard delete.

**Behaviour**
2. **Fallback:** the name in the reader's language, else in the clinic's default language, else the category's own `name`.
3. Only languages enabled for the clinic can be written.
4. Clearing a name **removes** that translation (kept, hidden); typing it again restores it. No separate delete button.
5. **Permissions: reuse table 115's.** View to read; create or update to write (a translation typed while adding a category needs create; later changes need update). No new permissions and no new grants. Say if you want separate translation permissions.
6. Audit each add, change and removal with the language and the old and new name; same transaction as the category.

**Screen**
7. One name field per enabled language inside the existing category form (not the clinic form); Dari and Pashto fields right to left. The list shows the name by the fallback rule and search also matches translations. Sorting by name uses the displayed name.
8. Labels in English, Dari and Pashto.

**Other**
9. Model, factory, tests for the sheet's cases. The demo seeder gets sample Dari and Pashto names (machine drafted). N/A: exports, separate list, pagination and filters (fields inside the parent form).
10. The migration and seeder are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 23 December 2026

The owner replied **"Approve as recommended"**.

**Built:** `database/migrations/finance/2026_12_23_210000_create_expense_category_translations_table.php` (PostgreSQL branch written, never run), model, factory; translation writes inside `ExpenseCategories` (same transaction and permissions as the category, audited per language); request, controller (displayed name with fallback, search and sort on it), seeder sample names (machine drafted), form fields on the category page, Dari and Pashto labels (machine drafted).

**Checks:** `ExpenseCategoryTest` 14 pass (5 new); page test 6 pass; Pint clean, PHPStan clean on the table's files; `tsc` clean; build passes; Vitest 540 of 541 (table 094's known case). Full PHP suite 1841 tests: 1746 passed, 86 old-path errors, 4 `AdministratorBaselineTest` and 1 `UserRoleTest` known failures.

**Development database:** unchanged. On a copy, the migration applies and the seeder adds 8 names per language for each clinic (32 rows), categories unchanged, integrity and foreign keys ok.

**Not done:** no browser check; native translation review.

Proposed for acceptance: 01-10, 16-18, 19 (clearing removes, typing restores), 20, 22, 23. N/A: 11-15 (fields inside the category form; its list is table 115's), 21 (no export).

## Acceptance and development database | 23 December 2026

The owner replied **"Accept, migrate, seed"**: checkpoints 01-10, 16-20, 22 and 23 accepted; N/A 11-15 and 21 as above. Backup `database/backups/database-before-120-category-translations-20261223-151146.sqlite` (integrity ok), then only the 120 migration and `ExpenseCategorySeeder`: 32 translations (8 per language per clinic), each audited; 16 categories unchanged; integrity and foreign keys ok; 18 other migrations remain pending. 24 (close) is left for the owner's word.

The owner replied **"Close 120"**: checkpoint 24 accepted. Table 120 `expense_category_translations` is closed.

Carried forward: no browser check; Dari and Pashto strings and sample names need native review; PostgreSQL migration never run. Next table on the sheet: 121 `inventory_categories`.
