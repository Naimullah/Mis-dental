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
