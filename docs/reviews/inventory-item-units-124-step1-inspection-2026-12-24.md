# Table 124 `inventory_item_units`: Step 1 inspection and Step 2 proposal (24 Dec 2026)

Status: **approved by the owner on 24 Dec 2026** ("Approve as recommended", all 13 points). Table 123 was closed on 24 Dec, so point 13 was met. Built on 24 Dec (see Step 3 and 4 below); accepted by the owner on 24 Dec; applied to the dev database and **closed** by the owner on 24 Dec.

## What exists
- New app: no migration, model, route, service, page or permission for `inventory_item_units`. Nothing to keep or rebuild.
- Legacy `D:\dental\dentalMIS`: no matching table. Its migrations, app code and two local SQLite files have no inventory, stock or item-unit table, so there are no fields to carry over.
- Dependencies: `clinics` is signed off. `measurement_units` (122) is closed. `inventory_items` (123) is **built but not yet accepted, applied to the dev database or closed** (handled in a separate session). It already has `UNIQUE (clinic_id, id)`, which the composite foreign key needs.

## Proposal

1. **Columns:** the sheet's six (`id`, `clinic_id`, `item_id`, `unit_code`, `units_per_base`, `barcode`) plus `deleted_at`. `unit_code` is VARCHAR(40), not 20, to match `measurement_units.code`.
2. **Meaning of the quantity:** store **how many base units are in one of this unit** (base "piece", unit "box" holding 100 → 100), and rename the column to `base_units_per_unit`. The sheet's name `units_per_base` reads as the opposite (0.01), and a reversed reading in later purchase or stock tables would corrupt quantities. It also avoids values such as 1/3 that four decimals cannot hold exactly.
3. **Quantity limits:** greater than 0, at most 4 decimal places, at most 9,999,999,999.9999 (stays exact on SQLite).
4. **Keys:** composite `(clinic_id, item_id)` foreign key to the item; foreign key to the unit; indexes on clinic, item and unit.
5. **Several rows per item:** one row per unit without a barcode. The same unit may repeat only with different barcodes and the same quantity. A row for the item's own base unit is allowed, with quantity 1, so the base unit can have barcodes.
6. **Barcodes:** optional text up to 160 characters, no spaces, leading zeros kept; unique within the clinic, including archived rows, so a scan finds one row. (Not on the sheet.)
7. **Editing:** the item and unit of a row never change; quantity and barcode can. Later posting tables must copy the quantity onto each movement so an edit does not rewrite history.
8. **Lifecycle:** create, edit, archive and restore; no hard delete. A new or changed row needs an unarchived item of the same clinic and an unarchived unit. The sheet has no `is_active`, so none is added.
9. **Gaps on earlier tables:** once an item has unit rows, its base unit cannot change (changes table 123's service and database guards); a unit used by any row cannot be archived (changes table 122's service).
10. **Access:** clinic portal `/clinic/{clinic}/inventory-item-units`; permissions `clinic.inventory_item_units.view/.create/.update` (archive and restore use update); clinic administrator; default deny; no role grants.
11. **Screen:** list, search (item SKU, item name, barcode), filters (item, unit, archived), sorting, pagination and form; a "Units" link from each item. English, Dari and Pashto, right to left, with loading, empty, validation and access-denied states.
12. **Also:** model, factory, demo seeder, tests for the sheet's cases. Exports: N/A (not on the sheet).
13. **Order:** build after table 123 is accepted, so two sessions do not edit the same files. Nothing runs on the dev database without a separate approval and a backup.

## Step 3 and 4: build and evidence (24 December 2026)

**Built (not committed).**
- New: migration `database/migrations/inventory/2026_12_24_140000_create_inventory_item_units_table.php`, model, policy, request, service, controller, factory, demo seeder, `routes/inventory-item-units.php`, page `resources/js/pages/clinic/inventory-item-units/index.tsx`, `tests/Feature/InventoryItemUnitTest.php`, `tests/frontend/inventory-item-units.test.tsx`.
- Changed: `InventoryItems` service (base unit kept), `MeasurementUnits` service (unit in use cannot be archived), `InventoryItemController` and items page ("Units" link), `Permission`, `config/permissions.php`, `bootstrap/app.php`, `HandleInertiaRequests`, `global.d.ts`, sidebar ("Item units"), `lang/fa-AF.json` and `lang/ps-AF.json` (24 keys each, appended), `tests/frontend/inventory-items.test.tsx`.

**Choices made while building that the 13 points did not spell out. Please accept or change them.**
1. All rows of one item and unit must hold the same quantity (point 5), so changing the quantity on one row changes it on all of them, archived rows included. Each row gets its own audit record. The database does the same on a direct update.
2. A unit of an item may have one row without a barcode and further rows with barcodes. An archived row without a barcode still counts: restore it instead of adding a new one.
3. A sidebar entry "Item units" was added next to the "Units" link on each item.
4. The quantity may use 4 decimal places even when the base unit allows none (point 3 says 4). So "1 box = 2.5 pieces" is accepted. Table 127 limits its quantities to the base unit's places; the same limit can be added here if wanted.

**Checks.**

| Check | Result |
| --- | --- |
| `InventoryItemUnitTest` | 10 passed, 244 assertions |
| PHP tests matching inventory item, unit, category, reorder policy, stock location, supplier | 54 passed |
| Vitest, inventory pages | 20 passed |
| PHPStan and Pint on the files touched in PHP | passed |
| `tsc` | no error in inventory files, sidebar or `global.d.ts` |
| `npm run build` | ran |
| ESLint | not run: the project has no `eslint.config` file |
| Full PHP suite, on a frozen copy of the folder (includes the other sessions' uncommitted work) | 1895 tests: 1798 passed, 7 failed, 86 errors, 4 skipped. None in inventory. The 86 errors are the known old migration paths; 4 `AdministratorBaselineTest`, 1 `CurrencyHttpTest` and 1 `UserRoleTest` are known. 1 `TreatmentPlanItemDemoSeederTest` failure was not on the known list; its file passed twice when run alone |
| PostgreSQL | not run |
| Rehearsal on a copy of the dev database | migrate, rollback, migrate, permission sync, seeder; foreign key and integrity checks clean |
| Browser, against that copy, local server | list, add, refusal of a different quantity, save of a barcode with leading zeros, "Units" link; English, Dari and Pashto right to left; no console errors |

The browser check did not cover edit, archive, restore or the access-denied screen; the automated tests do. The refusal message was afterwards changed to show "50" instead of "50.0000".

Screenshots: [English](inventory-item-units-124-en.jpg), [Dari](inventory-item-units-124-fa-AF.jpg), [Pashto](inventory-item-units-124-ps-AF.jpg). Unit and item names are stored data and are not translated.

**Before applying to the dev database (needs a separate approval and a backup).**
- Apply only `--path=database/migrations/inventory/2026_12_24_140000_create_inventory_item_units_table.php`.
- The permission preview on the copy added only the three `clinic.inventory_item_units` permissions. No role grants: until the clinic administrator role is given them, the screen is denied.
- **Dependency on table 127:** the shared `InventoryItems` service has uncommitted table 127 guards that read `inventory_reorder_policies`, which the dev database does not have. Until table 127 is applied there, archiving an item or changing its base unit fails with a server error. This is so with or without table 124.
- The dev database file changed during this work because the app was in use (web actions by users 3 and 4). Nothing from this build was written to it.

## Step 5: owner acceptance (24 December 2026)

The owner accepted the build ("Accept the build"), including the four choices listed under Step 3 and 4. This does not cover any write to the development database.

## Step 6: applied to the dev database (24 December 2026)

The owner approved it ("Back up and apply").

- Backup: `database/database.sqlite.before-item-units-20261224_051012` (time in UTC), SHA-256 `be3ab3694c9b004c6bf3255653db59c20d0dcd5e0eb2a4d8e060d945666462d1`; integrity ok, no foreign key errors.
- Applied only `2026_12_24_140000_create_inventory_item_units_table` (batch 29). Tables 125, 126 and 127 stay pending.
- `permissions:sync --apply` added the three `clinic.inventory_item_units` permissions; no updates. No role grants and no sample rows.
- After: integrity ok, no foreign key errors, the table and its 7 triggers are present. Row counts changed only in `migrations` (+1), `permissions` (+3), `audit_logs` (+3) and `audit_log_changes` (+9); the new table is empty.

## Step 7: closed (24 December 2026)

The owner said "Close table 124". Open at closing, outside this table: no role has been granted the item-unit permissions; table 127 is not yet applied to the dev database; the build was not yet committed.

## Role grant (24 December 2026)

The owner asked: "grant the item unit permissions to clinic admin". This changes the earlier "no role grants" state.

- Granted `clinic.inventory_item_units.view`, `.create` and `.update` to the system role `clinic_admin` in the dev database. No other role and no other permission.
- Done with the local grant service (`RolePermissionMatrixSync`), limited to these three. It does not go through the owner-approval screen; the audit records show source `console`.
- Backup: `database/database.sqlite.before-item-units-grant-20261224_052719` (time in UTC), SHA-256 `412b7167d947013a32c52d2d3e6d9e047d3f6be15fbeef93ea3b5539ef7cbcd3`.
