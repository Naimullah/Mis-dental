# 130 inventory_item_translations

R2.2 | T08 Inventory masters, suppliers and reorder rules | 24–26 December 2026

## Inspection and approval

The new app had the item editor and the item, item unit and reorder policy lists. There was no inventory item translation table, migration, model, route, service or page. The search in D:\dental\dentalMIS covered source, migrations, docs and the six SQLite files under database. No matching table or fields were found.

The SQLite prerequisites are [clinics, signed off 5 December](../../P05-module-review.md#L345), [inventory_items, closed 24 December](inventory-items-123-step1-inspection-2026-12-24.md#L86) and [locales, accepted 7 December](currencies-locales-sqlite-acceptance-2026-12-07.md). The parent has a unique key on clinic_id and id, a name and no description.

The owner replied **“Approve as recommended”** to the inspection and proposed additive changes on 24 December. Approval covered implementation and isolated testing.

## Implementation and review

- The [migration](../../database/migrations/inventory/2026_12_24_170000_create_inventory_item_translations_table.php) adds the five requested columns and deleted_at. Item and locale form the primary key. Foreign keys include clinic and item together. Constraints and triggers protect ownership, identity and retention. The model uses HidesRemoved and scopes model writes by clinic, item and locale.
- The item form posts through the existing item routes. InventoryItemRequest rejects duplicate locales, foreign identifiers and descriptions without names. InventoryItems saves the item, its translations and audit entries in one transaction. Clearing both fields archives the row. Re-entering a name restores the same row after checking its state, ownership, permissions and enabled language. Omitted languages stay unchanged.
- The clinic administrator needs the parent action plus clinic.inventory_item_translations.view and the applicable .create or .update permission. Update covers archive and restore. No role grants were added. Users without translation view see base item names, and translation search and editor data are unavailable to them.
- Names on items, item units and reorder policies use the reader's language, then the clinic default, then the base name. Descriptions fall back independently to the clinic default, then remain empty. Editing the base name leaves translations intact. The clinic supplies the tenant context. The item form owns these fields.
- The demo seeder adds Dari and Pashto names only for matching sample SKUs and base names, skipping existing rows including archived ones. The initial build used isolated databases. The approved development database work is recorded below.
- Diff reviewed with the existing uncommitted table 129 changes preserved. No changes to table 131.

## Verification on 26 December

- A fresh isolated SQLite database passed migrate, rollback of table 130 and migrate again. Running the seeder twice left 12 rows for six items. Integrity was OK and the foreign key check returned no errors.
- Running the six inventory, measurement unit and stock location feature test files directly on in-memory SQLite passed all 67 tests with 1,348 assertions and exit code 0.
- The broad PHP filter reported 67 passing tests with 1,348 assertions. It returned exit code 1 because discovery also loaded [UserListingTest](../../tests/Feature/UserListingTest.php#L42), where three methods accept fewer arguments than their data provider supplies. That file was left unchanged.
- The PHP tests exercise creation, updates, signed audit events and changes, rollback on audit failure, duplicate locales, permission denial, cross-clinic isolation, database constraints, fallback, sorting, search, archive and restore, and sample data. The restore test uses a disabled non-default language because the clinic default is protected by a foreign key.
- Vitest passed 20 tests across the three inventory pages. TypeScript, the production build, Pint, PHPStan and git diff --check passed.
- Chrome on a disposable clinic verified translated rows and form directions in [Dari](inventory-item-translations-130-form-fa-AF.jpg) and [Pashto](inventory-item-translations-130-form-ps-AF.jpg). The Pashto form rejected an English description without a name. After entering the name, the save succeeded and the database contained the row and its audit event.
- PostgreSQL was not run. The Dari and Pashto wording is machine drafted and awaits native review.

## Owner checkpoints

- [x] 01 Inspect | [x] 02 Approve schema
- [x] 03 Migration | [x] 04 Model | [x] 05 DB integrity | [x] 06 Validation
- [x] 07 Service | [x] 08 Authorization | [x] 09 Audit | [x] 10 HTTP
- N/A 11 Separate listing, 14 filtering and 15 pagination. Translations are fields on the parent item. The parent retains its existing filters and pagination.
- [x] 12 Search | [x] 13 Sorting | [x] 16 React UI | [x] 17 Create | [x] 18 Update
- [x] 19 Archive and restore | [x] 20 Localization
- N/A 21 Exports. The approved scope has no translation export.
- [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

## Build acceptance on 26 December 2026

The owner wrote **'Accept the build'** and accepted the implementation and recorded SQLite and browser checks. PostgreSQL verification and native language review remain outstanding.

The development database and role grants were unchanged at build acceptance.

## Development database application on 26 December 2026

The owner authorized backup and application of table 130. The local SQLite backup was created before any writes and checked for integrity, foreign keys and matching source counts. The backup is local and excluded from Git.

- Backup file `database/backups/database-before-130-inventory-item-translations-20261226-032325.sqlite` (4,288,512 bytes).
- SHA-256 `ba563d0cdf4ede6b41c421d79ab581af1a07871c7cea471e30283f97b86f6eb4`, rechecked after application.
- Applied only the table 130 migration, InventoryItemTranslationSeeder and the three approved permission definitions in a single transaction. The committed migration count increased from 163 to 164.
- Verified 24 translations for 12 unchanged items. Each of the two clinics has six Dari and six Pashto names. All 24 signed creation events and their signed display-name changes matched the stored rows.
- Permission definitions increased from 385 to 388. The preview showed no further additions or updates. All 718 role grants stayed unchanged. No role has the three new permissions.
- A separate check after commit returned SQLite integrity OK and zero foreign key violations.
- Table 129, measurement_unit_translations, was absent and outside this approval. Existing item and item-unit screens query that table, so those screens can fail on this database until it is applied.

## Final owner sign-off on 26 December 2026

The owner wrote **"Close table 130"**. Table 130, inventory_item_translations, is closed. The owner accepted all 20 applicable checkpoints. Checkpoints 11, 14, 15 and 21 are N/A for the reasons recorded above.

PostgreSQL verification and native language review remain outstanding. At application, table 129 was absent and no roles held the new permissions. Table 131 was not started.
