# 122 measurement_units | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 122.

## Step 1 findings

- **What exists: nothing.** The sheet says "reported partly done", but there is no migration, model, route, service, page, permission or development-database table for measurement units (searched the app, the database and git history).
- **What is missing:** everything.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** none. Table 121 `inventory_categories` also does not exist yet; 122 does not need it.
- **Conflict between documents:** the v5 table catalog gives `code` VARCHAR(20), `name` VARCHAR(80), `dimension` VARCHAR(24); the sheet proposes 40, 180 and 40.
- **Scope:** the table has no `clinic_id`, so one unit list is shared by every clinic.

## Step 2 proposal

**Table**
1. `measurement_units` as the sheet: `code` VARCHAR(40) primary key, `name` VARCHAR(180), `dimension` VARCHAR(40), `precision` SMALLINT, all required. The sheet's lengths, not the catalog's (later tables that reference `code` use 40).
2. Add `deleted_at` (the sheet's lifecycle line).
3. Rules: code lowercase letters, digits and underscore, starting with a letter, and never changes; `dimension` one of `count`, `mass`, `volume`, `length`; `precision` 0 to 6 decimal places; name not blank; no hard delete.

**Who manages it**
4. **Platform-managed**, like the other shared catalogs, with `platform.measurement_units.view` / `.create` / `.update`, default deny. The sheet says Tenant / Clinic Admin, but one clinic's change would affect all clinics, so clinic administrators do not get to edit it. They will choose units in the later inventory screens.
5. Archive and restore with the update permission. Once inventory items exist, a unit they use cannot be archived.
6. Once a unit is in use, its dimension and precision should not change; that check arrives with table 123.

**Screen**
7. Platform master-data page: list, search (code, name), filters (dimension, status), sorting, pagination, create and edit form. English, Dari and Pashto labels; right to left; loading, empty and access-denied states. Audit each change.

**Other**
8. Model, factory, tests. Seeder with starter units: `pcs`, `box`, `pack`, `pair`, `set` (count, 0); `mg`, `g`, `kg` (mass, 3); `ml`, `l` (volume, 3); `mm`, `cm`, `m` (length, 2).
9. Unit names are one language here; `measurement_unit_translations` is a later table. N/A: exports.
10. The migration, permission sync, seeder and any role grant are not run on the real development database without your separate approval and a backup.

Waiting for your written approval before changing any file.


## Step 2 approval and build | 24 December 2026

The owner replied **"Approve as recommended"**.

**Built:** `database/migrations/inventory/2026_12_23_220000_create_measurement_units_table.php` (PostgreSQL branch written, never run), `MeasurementDimension`, model, factory, `MeasurementUnitSeeder` (13 units); policy, request, `MeasurementUnits` service, platform controller, `routes/measurement-units.php`; permissions `platform.measurement_units.view` / `.create` / `.update`; page and sidebar link; Dari and Pashto strings (machine drafted). Shared files: `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `bootstrap/app.php`, `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, the two language files.

**Checks:** `MeasurementUnitTest` 6 pass; page test 5 pass; Pint and PHPStan clean; `tsc` clean; build passes; Vitest 547 of 548 (table 094's known case). Full PHP suite 1853 tests: 1755 passed, 86 old-path errors, 5 known failures, and 3 `InventoryCategoryTest` failures from table 121 work by another session, not looked into.

**Development database:** unchanged. On a copy, the migration and seeder give 13 units, integrity and foreign keys ok. A permission sync would add this table's 3 permissions and also 6 from other work (`clinic.inventory_categories.*`, `clinic.accounting_periods.*`).

**Not done:** no browser check; native translation review.

Proposed for acceptance: 01-20, 22, 23 (19 is archive and restore). N/A: 21 (no export).

## Acceptance and development database | 24 December 2026

The owner replied **"Accept and apply"**: checkpoints 01-20, 22 and 23 accepted (21 N/A); migration, seeder and permission sync approved. Backup `database/backups/database-before-122-measurement-units-20261224-075146.sqlite` (integrity ok). Only the 122 migration and `MeasurementUnitSeeder` were run: 13 units, each audited. `permissions:sync --apply`: permissions 361 to 370 (3 for this table, plus `clinic.inventory_categories.*` and `clinic.accounting_periods.*` from other work, as disclosed); role grants unchanged at 658. Integrity and foreign keys ok; 19 other migrations remain pending. 24 (close) is left for the owner's word.

The owner replied **"Close 122"**: checkpoint 24 accepted. Table 122 `measurement_units` is closed.

Carried forward: no browser check; Dari and Pashto strings need native review; PostgreSQL migration never run; table 123 must refuse archiving a unit in use and changing its dimension or precision. Next table on the sheet: 123 `inventory_items` (needs table 121).
