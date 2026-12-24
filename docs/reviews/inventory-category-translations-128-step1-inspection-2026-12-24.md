# 128 inventory_category_translations | Step 1 inspection and Step 2 proposal | 24 December 2026

R2.2 | T08 Inventory masters, suppliers and reorder rules | Size S | Mutable lifecycle. No file other than this note had been changed when the proposal was made.

## Step 1 findings

- **New app:** nothing exists for this table (no migration, model, route, service or page).
- **Legacy (`D:\dental\dentalMIS`):** no matching table or field found in its `database`, `app` and `docs` folders or its SQLite files.
- **Dependencies:**
  - `clinics`: owner SQLite sign-off, [P05-module-review.md](../../P05-module-review.md#L345).
  - `locales`: owner SQLite acceptance, [7 December 2026](currencies-locales-sqlite-acceptance-2026-12-07.md). Codes: `en`, `fa-AF`, `ps-AF`.
  - `inventory_categories`: table 121, [closed](inventory-categories-121-step1-inspection-2026-12-24.md). It already has `UNIQUE (clinic_id, id)` for the tenant key and a single-language `name` of up to 180 characters. Development database: 10 rows.
- **Languages:** both clinics have all three enabled. Default is `en` for clinic 1 and `fa-AF` for clinic 2.
- **Closest pattern:** table 120 [expense_category_translations](expense-category-translations-120-step1-inspection-2026-12-23.md), approved and closed.

## Step 2 proposal

**Table**
1. New `inventory_category_translations`: `clinic_id`, `category_id`, `locale_code` (FK `locales.code`), `display_name` VARCHAR(160) as on the sheet, plus `deleted_at` (the sheet's lifecycle line). Primary key `category_id` + `locale_code`; composite foreign key `clinic_id` + `category_id` to `inventory_categories`; indexes on clinic and language. Database rules: name not blank and at most 160; a row cannot move to another category, clinic or language; no hard delete. It sits beside table 121 (`database/migrations/finance`, `Models/Finance`).

**Behaviour**
2. **Fallback:** the name in the reader's language, else in the clinic's default language, else the category's own `name`.
3. Only languages enabled for the clinic can be written.
4. Clearing a name removes that translation (kept, hidden); typing it again restores it. No separate delete button.
5. **Permissions: reuse table 121's.** View to read; create for a translation typed while adding a category; update for later changes. No new permissions or grants. This departs from the sheet's wording ("permissions ... on inventory_category_translations"), as table 120 did.
6. Audit each add, change and removal with the language and the old and new name, in the same transaction as the category.

**Screen**
7. One name field per enabled language inside the existing category form only (the clinic form gets nothing). Dari and Pashto fields right to left. The category list shows the name by the fallback rule; search also matches translations; sorting by name uses the displayed name.
8. The **inventory items** screen (table 123) shows the same translated category name in its list, filter, form choice and sort by category, so Dari and Pashto readers do not see two different names.
9. Labels in English, Dari and Pashto.

**Other**
10. Model, factory and tests for the sheet's cases. The demo seeder adds names for the five categories in all three languages (Dari and Pashto machine drafted). N/A: exports, and a separate list, pagination or filters for translations.
11. The migration and seeder are not run on the development database without separate approval and a backup.

Waiting for the owner's written approval before changing any other file.

## Step 2 approval and build | 24 December 2026

The owner replied **"Approve as recommended"**.

**Built:** `database/migrations/finance/2026_12_24_150000_create_inventory_category_translations_table.php` (PostgreSQL branch written, never run), model, factory; translation writes inside `InventoryCategories` (same transaction and permissions as the category, audited per language); request, controller and service listing (displayed name with fallback, search and sort on it); name fields on the category form; translated category name in the inventory items list, filter, form choice and category sort; seeder names in en, fa-AF and ps-AF (Dari and Pashto machine drafted). No new permissions, grants or language keys.

**Checks**
- PHP filter `Inventory|ExpenseCategory`: 55 passed. Includes 5 new translation tests and 1 new items test.
- Vitest inventory pages: 21 passed. `tsc` clean, Pint clean, PHPStan 0 errors on the changed app and database files, `npm run build` passes.
- Full PHP suite: 1901 tests, 1805 passed, 4 skipped, 86 old-migration-path errors, 6 failures (4 `AdministratorBaselineTest`, 1 `CurrencyHttpTest`, 1 `UserRoleTest`), all known before this table.
- On a copy of the development database: migrate, rollback, migrate, then the seeder twice. 30 translations (5 per language per clinic), 10 categories unchanged, integrity ok, no foreign key errors.
- Browser, on that copy: the Edit form shows the three name fields; a changed Dari name saved and appeared in the category list and items screen; Dari and Pashto lists right to left; no console errors. [Items screen in Dari](inventory-category-translations-128-items-fa-AF.jpg).

**Behaviour to know:** once a category has a name in the reader's language, changing its main **Name** does not change what that reader sees; the translated field has to be changed too.

**Not done:** PostgreSQL not run; native review of the Dari and Pashto names; the development database is unchanged.

Proposed for acceptance: 01-10, 16-18, 19 (clearing removes, typing restores), 20, 22, 23. N/A: 11-15 (fields inside the category form; its list is table 121's), 21 (no export). 24 (close) is left for the owner's word.

## Acceptance | 24 December 2026

The owner replied **"Accept the build"**: checkpoints 01-10, 16-20, 22 and 23 accepted; N/A 11-15 and 21 as above. 24 (close) is left for the owner's word. The development database is unchanged.

## Development database apply | 24 December 2026

The owner replied **"Back up and apply"**. Only `2026_12_24_150000_create_inventory_category_translations_table` was applied (batch 32).

- Backup: `database/database.sqlite.before-category-translations-128-20261224_080136`, SHA-256 `6ccd3e938a03815f8e9c8a5748a5a164b858b8f68350c6f5f3b80b4750d745f8`.
- After apply: integrity ok, no foreign key errors, the new table empty, no other row counts changed except `migrations`. 18 other migrations remain pending.
- The sample names were not seeded. No permission or role changes. The screens were not opened against this database.

### Sample names | 24 December 2026

The owner then replied **"Add the names"**; only `InventoryCategorySeeder` was run.

- Backup: `database/database.sqlite.before-category-names-128-20261224_080211`, SHA-256 `f2f79800f72fd078c8bc6edc8c154a162587fb2c9caec6d437ecf7047679f98c`.
- After: 30 translations (5 per language per clinic), 30 audit records, 10 categories unchanged, integrity ok, no foreign key errors.
- Dari and Pashto names are machine drafted and await native review.

## Close | 24 December 2026

The owner replied **"Close table 128"**: checkpoint 24 accepted. **Table 128 `inventory_category_translations` is closed.**

Carried forward: Dari and Pashto strings and sample names need native review; PostgreSQL migration never run; the screens have not been opened against the development database. Next table on the sheet: 129 `measurement_unit_translations`.
