# 123 inventory_items | Step 1 inspection and Step 2 proposal | 24 December 2026

No file other than this note has been changed for table 123.

## Step 1 findings

- **What exists: nothing.** The sheet says "reported partly done", but there is no migration, model, route, service, page, permission or table for inventory items.
- **Legacy:** no matching table found in `D:\dental\dentalMIS`.
- **Dependencies:** `clinics` in use; `measurement_units` (122) closed, 13 units; `inventory_categories` (121) closed today by another session, its 7 tests pass, but its **migration has not been run on the development database**.
- **Conflicts between documents:** `sku` is VARCHAR(160) on the sheet, 64 in the v5 catalog; `name` 180 and 200; `base_unit_code` 20 on both, but `measurement_units.code` was built as 40. (The table 122 note said later tables use 40; that was wrong for this one.)

## Step 2 proposal

**Table**
1. `inventory_items` with the sheet's nine columns plus `deleted_at`. `sku` VARCHAR(160), `name` VARCHAR(180) (the sheet's); `base_unit_code` VARCHAR(40), to match the column it points to.
2. Composite key `clinic_id` + `category_id` to `inventory_categories`; `base_unit_code` to `measurement_units.code`; indexes on clinic, category and unit. No stock balance column.
3. `sku`: capital letters, digits, `-`, `_`, `.`, `/`; unique within the clinic, including archived items; never changes.
4. **Expiry tracking requires lot tracking**, because expiry dates belong to lots. Refused otherwise, in the form and the database.
5. No hard delete; an item keeps its clinic.

**Behaviour**
6. Create, edit, activate or deactivate, archive and restore. A new or changed item needs an active category of the same clinic and a unit that is not archived.
7. Close the gaps the earlier tables left: a unit used by any item cannot be archived, and its dimension and decimal places cannot change (table 122); a category with items that are not archived cannot be archived (table 121). These touch those two services.

**Access and screen**
8. Clinic portal `/clinic/{clinic}/inventory-items`; `clinic.inventory_items.view` / `.create` / `.update` (archive and restore use update), clinic administrator, default deny. No role grants.
9. List, search (SKU, name), filters (category, unit, lot tracking, status), sorting, pagination, form. English, Dari and Pashto; right to left; loading, empty and access-denied states. Item names are one language (translations are a later table).

**Other**
10. Model, factory, tests for the sheet's cases, and a demo seeder with a few items per clinic. N/A: exports.
11. Nothing is run on the development database without your separate approval and a backup. It will need the table 121 migration and category seeder first.

Waiting for your written approval before changing any file.

## Step 3 and 4: build and evidence (24 December 2026)

The owner approved the 11 points ("Approve as recommended") before the build.

**Where the code is.** The build is in commit `4dee850` ("test t", the owner's commit, 24 Dec 08:19). No commit was made by the assistant.

**Built:** migration `database/migrations/inventory/2026_12_24_100000_create_inventory_items_table.php`, model, factory, seeder, policy, request, service, controller, `routes/inventory-items.php`, three permissions, the clinic page, sidebar entry, Dari and Pashto strings, guards in the unit (122) and category (121) services, `tests/Feature/InventoryItemTest.php`, `tests/frontend/inventory-items.test.tsx`.

**Checks**
- Full PHP suite on an isolated copy of `4dee850` (other sessions could not change it): 1866 tests, 1769 passed, 4 skipped, 7 failures, 86 errors. No InventoryItem, InventoryCategory or MeasurementUnit test failed.
  - 86 errors: tests still pointing at old migration paths.
  - 7 failures: 4 `AdministratorBaselineTest` (43 rows where 42 expected), 1 `CurrencyHttpTest` (English strings added to `lang/en.json`), 1 `UserRoleTest` (intermittent), 1 `PatientBranchAccessServiceConcurrencyTest` (a byte-order mark in the output, see below). Reported, not fixed.
- Two earlier runs in the shared folder were discarded: other sessions edited files mid-run.
- Current working folder (includes other sessions' uncommitted work): InventoryItem, InventoryCategory and MeasurementUnit tests 21/21; inventory page tests 5/5.
- Pint and PHPStan passed on the table 123 files (commit `4dee850`).
- Earlier on 24 Dec: `tsc` clean, `npm run build` ok, Vitest 552/553 (known failure in `master-data-pages.test.tsx`).

**Rehearsal on a copy of the development database (repeated about 09:10):** migrations 121 and 123 and both seeders ran; 10 categories and 12 items for 2 clinics; integrity ok; 0 foreign key errors. The development database was read only.

**Not verified**
- Dari and Pashto text is machine-drafted and needs review by a native speaker.
- The PostgreSQL branches of the migration were never run.
- No browser check or screenshot of this screen is recorded.

**Things to know before applying to the development database**
- `permissions:sync --apply` cannot be limited to one table. Today it would add 12 permissions: 3 for table 123, and 3 each for `clinic.suppliers.*`, `clinic.stock_locations.*`, `clinic.inventory_reorder_policies.*` (other sessions' work). The list follows the folder's code at the time it runs.
- No role is granted the new permissions, so the screen shows access denied until a role is given them.
- Another session's uncommitted table 127 work edits `InventoryItems.php`: it queries `inventory_reorder_policies` when an item is archived or its base unit changes. That table is not in the development database, so those two actions would fail with an error there until table 127 is applied or that edit is removed.
- `bootstrap/app.php` in `4dee850` starts with a byte-order mark, which is sent ahead of output. It did not in the commit before. Not fixed here.

**Waiting for:** the owner's acceptance of the build, and separately permission to back up `database/database.sqlite` and apply.

## Step 5: acceptance

The owner accepted the build on 24 December 2026 ("Accept the build"). This does not cover any write to the development database.

## Step 6: backup and development database write (24 December 2026)

The owner approved it ("Back up and apply").

- Backup taken first: `database/backups/database-before-123-inventory-items-20261224-091020.sqlite`.
- Applied by path only: the table 121 migration and `InventoryCategorySeeder`, then the table 123 migration and `InventoryItemSeeder`.
- `permissions:sync --apply` added 12 permissions (370 to 382): 3 for inventory items, 9 for suppliers, stock locations and reorder policies. A second preview shows nothing left to add.
- After: 10 categories, 12 items, integrity ok, 0 foreign key errors, role grants unchanged (670).
- No role has the new item permissions.
- Still open: while table 127's uncommitted edit is in `InventoryItems.php` and its table is not applied, archiving an item or changing its base unit fails.

**Waiting for:** the owner to say close.

## Step 7: close

The owner closed table 123 `inventory_items` on 24 December 2026 ("Close table 123").

Carried forward: native review of the Dari and Pashto text; no browser check of the screen; PostgreSQL branches never run; role grants for the item permissions; the table 127 dependency and the byte-order mark in `bootstrap/app.php` noted above.

After the close: at the owner's request ("Remove it") the byte-order mark was removed from `bootstrap/app.php`; the rest of the file is unchanged, and the concurrency test that failed on it now passes.
