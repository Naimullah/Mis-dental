# 129 measurement_unit_translations | Step 1 inspection and Step 2 proposal | 24 December 2026

R2.2 | T08 Inventory masters, suppliers and reorder rules | Size S | Mutable lifecycle. No file other than this note had been changed when the proposal was made.

## Step 1 findings

- **New app:** nothing exists for this table (no migration, model, route, service or page).
- **Legacy (`D:\dental\dentalMIS`):** no matching table found in its `database`, `app` and `docs` folders or its SQLite files.
- **Dependencies:**
  - `locales`: owner SQLite acceptance, [7 December 2026](currencies-locales-sqlite-acceptance-2026-12-07.md). Active: `en`, `fa-AF`, `ps-AF`.
  - `measurement_units`: table 122, [closed](measurement-units-122-step1-inspection-2026-12-23.md). 13 units on the development database. It is **shared by all clinics** (no `clinic_id`) and managed on a platform page with `platform.measurement_units.view` / `.create` / `.update`. No role holds these, so only the platform owner can use the page.
- **Where unit names are shown:** the platform units page, the inventory items screen (list, filter, form, sort) and the item units screen (list and choices). Reorder policies show the unit code, not the name.
- **Difference from the sheet:** `measurement_units.code` is `VARCHAR(40)`; this sheet gives `unit_code` `VARCHAR(20)`.

## Step 2 proposal

**Table**
1. New `measurement_unit_translations`: `unit_code` (FK `measurement_units.code`), `locale_code` (FK `locales.code`), `display_name` VARCHAR(120), `short_label` VARCHAR(30), plus `deleted_at`. Primary key `unit_code` + `locale_code`; index on language. Database rules: name and short label not blank and within length; a row cannot move to another unit or language; no hard delete.
2. `unit_code` is **VARCHAR(40)**, matching the parent, not the sheet's 20.

**Behaviour**
3. **Fallback:** the name in the reader's language, else the unit's own `name` (English). The short label falls back to the unit code. The clinic's default language is not used, because units are shared by all clinics and an English reader would otherwise see Dari in a Dari-default clinic.
4. Any active language can be written, English included. A language needs both name and short label; clearing both removes that translation (kept, hidden), and typing them again restores it.
5. **Permissions: reuse table 122's**, so translations are managed by the platform, not by clinic administrators. This departs from the sheet's "Tenant / Clinic Admin": one clinic's change would rename the unit for every clinic. No new permissions or grants.
6. Audit each add, change and removal with the language and the old and new values, in the same transaction as the unit.

**Screen**
7. Name and short label fields for each active language inside the existing unit form on the platform page. Dari and Pashto right to left. The list shows the translated name; search also matches translations; sorting by name uses the displayed name.
8. The inventory **items** and **item units** screens (tables 123 and 124) show the translated unit name, so Dari and Pashto readers see one name everywhere.
9. The short label is stored and edited now; no screen displays it yet. Reorder policies keep showing the unit code.
10. Labels in English, Dari and Pashto.

**Other**
11. Model, factory and tests. The seeder adds Dari and Pashto names and short labels for the 13 units (machine drafted). No English rows: the unit's own name and code already serve. N/A: exports, and a separate list, pagination or filters for translations.
12. The migration and seeder are not run on the development database without separate approval and a backup.

Waiting for the owner's written approval before changing any other file.

## Step 2 approval and build | 24 December 2026

The owner replied **"Approve as recommended"**.

**Built:** `database/migrations/inventory/2026_12_24_160000_create_measurement_unit_translations_table.php` (PostgreSQL branch written, never run), model, factory; translation writes inside `MeasurementUnits` (same transaction, audited per language); request, platform controller and unit form; translated unit names on the inventory items and item units screens; Dari and Pashto sample names in `MeasurementUnitSeeder` (machine drafted); 3 new language keys per language (machine drafted). No new permissions or grants.

**Checks**
- PHP filter `Inventory|MeasurementUnit|StockLocation`: 58 passed. Includes 5 new translation tests and 2 new screen tests.
- Vitest inventory and measurement unit pages: 27 passed. `tsc` clean, Pint clean, PHPStan 0 errors on the changed app and database files, `npm run build` passes.
- On a copy of the development database: migrate, rollback, migrate, then the seeder twice. 26 translations (13 units, two languages), units unchanged, integrity ok, no foreign key errors.
- Browser, on that copy: Dari unit page shows translated names, search box and fields for each language; a name without a short label is refused; a changed name saved. The items screen showed translated unit names in Dari and Pashto and the item units choices in Dari; no console errors. The item units list was empty there, so its rows are covered by tests only. [Unit form in Dari](measurement-unit-translations-129-form-fa-AF.jpg).

**Behaviour to know:** once a unit has a name in the reader's language, changing its main **Name** does not change what that reader sees. No screen displays the short label yet.

**Not done:** PostgreSQL not run; native review of the Dari and Pashto wording; the development database is unchanged.

Proposed for acceptance: 01-10, 16-18, 19 (clearing both removes, typing restores), 20, 22, 23. N/A: 11-15 (fields inside the unit form; its list is table 122's), 21 (no export). 24 (close) is left for the owner's word.

## Full suite | 26 December 2026

Run on a frozen copy of the last commit plus only the table 129 changes: 1908 tests, 1812 passed, 4 skipped, 86 old-migration-path errors and 6 failures (4 `AdministratorBaselineTest`, 1 `CurrencyHttpTest`, 1 `UserRoleTest`), all known before this table.

## Acceptance and development database | 26 December 2026

Asked whether to accept the build, apply it, add the sample names, close and commit, the owner replied **"yes, do all four"**. Checkpoints 01-10, 16-20, 22 and 23 accepted; N/A 11-15 and 21 as above.

- Backup: `database/database.sqlite.before-unit-translations-129-20261226_033903`, SHA-256 `8294cefb893bc8a7ba1619c0f93031660f42559925f3b0b495838fc11a6f834a`.
- Applied only the 129 migration (batch 34) and ran `MeasurementUnitSeeder`: 26 translations (13 units, Dari and Pashto), 26 audit records, units unchanged, integrity ok, no foreign key errors.
- No permission or role changes. The screens were not opened against this database.

## Close | 26 December 2026

Under the same instruction, checkpoint 24 is accepted. **Table 129 `measurement_unit_translations` is closed.**

Carried forward: Dari and Pashto wording and sample names need native review; PostgreSQL migration never run.
