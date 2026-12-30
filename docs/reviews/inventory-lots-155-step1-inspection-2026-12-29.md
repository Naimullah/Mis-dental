# Table 155 · inventory_lots

R2.4 · S08 Purchasing, goods receipt and stock operations · 29 December 2026

**Accepted and closed on 29 December 2026.** No persistent database or grant changes have been made for table 155.

## Inspection

The new app contains inventory infrastructure. A search of migrations, models, factories, seeders, application services, policies, form requests, controllers, route registrations, permissions, React pages and tests found no dedicated inventory lot implementation or equivalent batch workflow.

| Existing evidence | Reuse and gap |
| --- | --- |
| [Item schema](../../database/migrations/inventory/2026_12_24_100000_create_inventory_items_table.php) and [item service](../../app/Services/Inventory/InventoryItems.php) | Items already carry lot_tracking and expiry_tracking. Expiry tracking requires lot tracking. The existing unique key on (clinic_id, id) supports a composite FK. There is no per-lot expiry, receipt or manufacturer record. |
| [Stock locations](../../database/migrations/inventory/2026_12_24_110000_create_stock_locations_table.php) and [reorder policies](../../database/migrations/inventory/2026_12_24_130000_create_inventory_reorder_policies_table.php) | Locations are branch-specific. Reorder policies link items to locations for replenishment thresholds. They do not establish where a particular lot is held. |
| [Clinic inventory UI](../../resources/js/pages/clinic/inventory-items/index.tsx) and [branch access](../../app/Services/Access/BranchMembershipAccess.php) | Reuse the UI patterns and effective membership checks. Add dedicated permission checks, routes, screens and tests for lots. |

Read-only development SQLite inspection found 2 clinics, 12 items, 10 active unarchived items with both tracking flags, and zero stock locations. No inventory_lots table, applied migration or lot permissions exist. The five future consumers (goods_receipt_items, stock_transfer_items, treatment_material_usages, stock_transaction_lines and stock_balances) have no current implementation to call a usage guard.

The legacy source, migrations, SQL and documentation under `D:\dental\dentalMIS` and both SQLite files in its database folder were checked for lot, batch and stock equivalents. Neither database.sqlite (11 tables) nor p03_dev.sqlite (47 tables) contains a match. The job_batches table belongs to the queue. There are no legacy inventory lot fields to list.

### Dependency sign-off

- [clinics](../../P05-module-review.md#L345) received owner sign-off on 5 December 2026.
- [inventory_items](inventory-items-123-step1-inspection-2026-12-24.md) was accepted and closed on 24 December 2026.
- [stock_locations](stock-locations-125-step1-inspection-2026-12-24.md) was signed off on 24 December 2026. A direct location link would add this dependency.

## Approved additive schema

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite integer autoincrement |
| clinic_id | BIGINT | Yes | FK to clinics.id from the authenticated clinic context |
| item_id | BIGINT | Yes | Composite FK (clinic_id, item_id) to inventory_items (clinic_id, id) |
| lot_code | VARCHAR(40) | Yes | Trimmed and nonblank |
| expiry_date | DATE | No | Required when the item tracks expiry |
| manufacturer | VARCHAR(160) | No | Trimmed, blank becomes null |
| received_on | DATE | No | Cannot follow expiry_date |
| deleted_at | Nullable timestamp | No | SoftDeletes for archive and restore |

Index (clinic_id, item_id). Add a unique key on (clinic_id, id) for tenant-safe references. Keep the entered code and enforce case-insensitive uniqueness within a clinic and item, including archived lots. Keep clinic, item and lot code fixed after creation. Block hard deletion.

### Location decision

The owner approved immediate location tracking. A lot may span several branches. The optional inventory_lot_locations link uses (clinic_id, lot_id, stock_location_id) as its primary key, with composite same-clinic foreign keys to lots and stock locations. Assignments are audited. Lots may be unassigned. Quantities will come from stock movements and balances.

### Approved application rules and tests

- Require an active clinic, effective membership and explicit clinic.inventory_lots view and action permissions. Use separate create, update, archive and restore permissions. Default deny. No role grants or persistent data changes during the build.
- Require an active, unarchived, lot-tracked item in the same clinic on creation and restore. Prevent parent changes that would invalidate live lots. Validate dates and block use after expiry according to the stock location branch's local date. Keep expired history visible. Test the usage guard directly until the consuming workflows exist.
- Check held IDs, protected codes and dependencies before archive. Require authorization and revalidate the parent, dates and conflicts before restore. Use transactions and audit the changes.
- Add a factory, opt-in demo seeder, form request, service, policy, HTTP endpoints and a clinic React page with search, sorting, filters, pagination, English, Dari and Pashto. Cover RTL, validation, empty, loading and forbidden states. Exercise migrations on in-memory SQLite, audited writes, cross-clinic isolation, expiry boundaries, location rules and lifecycle safeguards.

## Build evidence · 29 December 2026

The owner wrote “Approve as recommended” after receiving the inspection, schema, location and application proposals.

- The [migration](../../database/migrations/inventory/2026_12_29_120000_create_inventory_lots_table.php) creates the two tables and guards their identity, tenancy, parent eligibility and dates. Rollback removes the lot tables and guards, preserving the existing item and location tables. The [model](../../app/Models/Inventory/InventoryLot.php), [factory](../../database/factories/Inventory/InventoryLotFactory.php) and [opt-in seeder](../../database/seeders/Inventory/InventoryLotSeeder.php) support isolated tests and demo data. The local/testing seeder uses the demo glove item and skips existing lots.
- The [policy](../../app/Policies/InventoryLotPolicy.php) checks effective active branch memberships in the requested clinic. The catalog defines `clinic.inventory_lots.view`, `.create`, `.update`, `.archive` and `.restore`. Each action requires view in the same branch. The list is clinic-wide. Users see only authorized location details. Edits require access to every old and new location.
- The [request](../../app/Http/Requests/InventoryLotRequest.php) and [service](../../app/Services/Inventory/InventoryLots.php) validate item eligibility, dates and code conflicts, including archived codes. Writes and signed audit changes share a transaction. Archive rejects retention holds, protected codes and references including location assignments. [Hold lists](../../config/inventory_lots.php) are keyed by clinic and start empty. Restore rechecks the parent and data. A location must be unassigned before deactivation. Live lots prevent archiving or deactivating the parent item and incompatible tracking changes.
- The [routes](../../routes/inventory-lots.php) and [controller](../../app/Http/Controllers/Clinic/Management/InventoryLotController.php) serve `/clinic/{clinic}/inventory-lots`. The [React page](../../resources/js/pages/clinic/inventory-lots/index.tsx) covers search, sorting, location and archive filters, 25-row pagination, create, edit, assignment, confirmed archive and restore. Expiry is shown per visible location using the branch date.
- Future stock writers must call `InventoryLots::requireUsable` within the authorized posting transaction before consuming a lot. This requires the matching item, an active assigned location and effective branch access. It refuses use before receipt or after the expiry date. The guard was tested directly. The five downstream tables are outside this build.

### Verification

- The final combined SQLite run passed 58 tests with 1,173 assertions across lots, inventory items, stock locations, reorder policies, the permission catalog and administrator baseline. This includes the 10 lot tests below. The scoped diff was reviewed, all six modified shared PHP files passed syntax checks, and all 22 evidence links resolved.
- [Lot feature suite](../../tests/Feature/InventoryLotTest.php) passed 10 tests with 231 assertions on in-memory SQLite. Coverage includes migration rollback and reapplication, audit failure rollback, cross-clinic and unauthorized branch attempts, non-admin grants, expiry at Kabul midnight, assignment changes, archive dependencies, restore, seed idempotency and pagination.
- [React tests](../../tests/frontend/inventory-lots.test.tsx) and the existing item, location and sidebar suites passed 43 tests. TypeScript, Oxlint on the new TSX files, Pint and PHPStan on the new PHP files, and the scoped Git whitespace check passed.
- Headless Edge passed create, edit, empty and forbidden screens in English, Dari and Pashto with synthetic data and intercepted requests. At 375 and 1280 pixels, the forms fit the viewport, both RTL locales used right-to-left layout and dates stayed LTR. Both translation files contained all 46 checked labels and messages.
- This verification covers SQLite. PostgreSQL was not exercised. Development migration, permission synchronization, grants and seeding have not been performed.

## Micro-checkpoints

The owner accepted all 23 applicable checkpoints on 29 December 2026.

- [x] 01 Inspect
- [x] 02 Approve schema
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP
- [x] 11 Listing
- [x] 12 Search
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- [x] 19 Delete / restore
- [x] 20 Localization
- 21 Exports is N/A because the approved screen scope excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Owner sign-off · 29 December 2026

The owner wrote “Accept and close table 155, and approve table 162 as recommended”. Table 155 is closed within the verified SQLite, React and browser scope. Deployment and PostgreSQL verification remain separate.

## Commit and push · 30 December 2026

The owner answered “Yes, push 155–159”. Tables 155 to 159 were committed together with only their own lines in the shared files. No development database write was part of that approval.

## Development database · 30 December 2026

Owner, in chat: “Apply 155–159 to the development database”. Backup `database/backups/database-before-155-159-inventory-purchasing-20261230-031857.sqlite`, integrity ok. The five migrations of tables 155 to 159 were applied by path. After: integrity ok, no foreign key problems, migrations 193 to 198, all six tables present and empty. Permissions (466) and grants (803) unchanged, so nobody can open these pages until the permissions are synced and granted.

Owner, in chat: “Sync them”. Backup `database/backups/database-before-inventory-purchasing-permission-sync-20261230-031957.sqlite`, integrity ok. The 25 permissions of tables 155 to 159 were added through the app's catalog service, limited to these (ids 467 to 491; permissions 466 to 491). Grants unchanged at 803; no role holds them.

Owner, in chat: “Grant to clinic admin”. Backup `database/backups/database-before-inventory-purchasing-role-grant-20261230-032030.sqlite`, integrity ok. `clinic_admin` was granted the 25 permissions of tables 155 to 159 through the app's matrix service, limited to these (grants 803 to 828), no revocations.
