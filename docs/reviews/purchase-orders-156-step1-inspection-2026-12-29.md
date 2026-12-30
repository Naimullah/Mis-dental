# Table 156 · purchase_orders

R2.4 · S08 Purchasing, goods receipt and stock operations · 29 December 2026

**Accepted and closed on 29 December 2026.** The owner approved the inspection, ten definitions, archive field, keys and workflow with “Approve as recommended” and subsequently accepted the build.

## Inspection

The new app has a [supplier dependency check](../../app/Services/Inventory/Suppliers.php#L117) that looks for purchase orders by clinic and supplier when the table exists. Keep it, including its coverage of archived orders. [SupplierTest](../../tests/Feature/SupplierTest.php#L115) creates a two-column stand-in. Replace that fixture with a valid order tied to the supplier before deactivation when the real migration lands. Otherwise the test will try to create the same table twice.

Searches of migrations, models, factories, seeders, routes, controllers, requests, services, policies, permissions, React pages and tests found no dedicated purchase order implementation. Development SQLite has no purchase order table, migration record or permissions. Neither purchase_order_items nor goods_receipts is available. Reuse [branch membership checks](../../app/Services/Access/BranchMembershipAccess.php) and the existing inventory and audit infrastructure.

Legacy source, migrations, SQL and documentation under `D:\dental\dentalMIS` and the schemas of `database/database.sqlite` (11 tables) and `database/p03_dev.sqlite` (47 tables) yielded no purchase order or expense branch allocation table. There are no matching legacy fields to list. The legacy RBAC seeder includes general expense permissions.

### Dependency evidence

All six dependencies are present in development SQLite. Sign-offs apply within their recorded scopes. PostgreSQL verification remains separate.

| Parent | Acceptance record | Key used |
| --- | --- | --- |
| clinics | [5 December](../../P05-module-review.md#L345) | id |
| clinic_branches | [7 December, SQLite](Dental-MIS-v5.1-CRUD-inspection.md#L1097) | clinic_id, id |
| suppliers | [24 December](suppliers-126-step1-inspection-2026-12-24.md#L36) | clinic_id, id |
| currencies | [7 December, SQLite](currencies-locales-sqlite-acceptance-2026-12-07.md) | code |
| users | [5 December, SQLite](../../P03-module-review.md#L1185) | id, with clinic and branch access checked by the service |
| expenses (table 142 only) | [27 December](expenses-139-step1-inspection-2026-12-26.md) | clinic_id, id |

### Separate request for table 142

[Expense branch allocations](expense-branch-allocations-142-step1-inspection-2026-12-27.md) received written approval on 27 December and owner closure on 29 December. The review links the existing migration, model, factory, seeder, policy, request, controller, service, routes, page and tests. The route is registered in bootstrap/app.php. The service validates a complete split totaling exactly 100 and audits transactional changes. Its approved workflow limits replacement and clearing to unarchived recorded expenses, preserves frozen history and has no independent delete or restore.

Read-only SQLite inspection confirmed all five approved fields, required id (SQLite integer identity), clinic_id, expense_id and branch_id (BIGINT), and share_percent (NUMERIC(9,5)). The schema enforces same-clinic parent keys, a unique clinic/expense/branch combination and shares above 0 through 100. The migration is applied, with seven related triggers, zero rows and all three permissions granted to clinic_admin. No additional change proposed. The prior review records 24 backend and 13 frontend tests passed plus browser checks. These are historical results.

## Approved additive migration

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id, derived from authenticated context |
| branch_id | BIGINT | Yes | (clinic_id, branch_id) references clinic_branches(clinic_id, id) |
| supplier_id | BIGINT | No | (clinic_id, supplier_id) references suppliers(clinic_id, id) |
| po_no | VARCHAR(40) | Yes | Trimmed, nonblank, unique in the clinic |
| ordered_at | TIMESTAMPTZ | Yes | Order instant, stored in UTC |
| currency_code | CHAR(3) | Yes | FK currencies.code |
| status | VARCHAR(40) | Yes | CHECK and PHP enum with the five values below |
| approved_by | BIGINT | No | FK users.id, set only by the approval action |
| created_at | TIMESTAMPTZ | Yes | Server timestamp |

The approved lifecycle field is nullable `deleted_at TIMESTAMPTZ` for SoftDeletes. No updated_at. Use restrictive foreign keys, indexes on clinic_id, branch_id, supplier_id, currency_code and approved_by, and UNIQUE (clinic_id, id) for future children. Reserve each order number across archived rows with UNIQUE (clinic_id, po_no). Keep the clinic, branch and number fixed after creation.

## Approved named actions

| Action | From | To | Preconditions |
| --- | --- | --- | --- |
| Create | New | draft | Active permitted branch, active currency and optional active unarchived same-clinic supplier. No approver. |
| Edit draft | draft | draft | Only supplier, order time and currency may change. Revalidate references. |
| Approve | draft | approved | At least one valid order line, all ordered quantities positive. Record the authenticated approver. |
| Cancel | draft or approved | cancelled | No receipts. Preserve any approver. |
| Apply partial receipt | approved | partly_received | Posted receipts cover some but not all ordered quantities. Additional partial receipts leave the state unchanged. |
| Complete receipt | approved or partly_received | received | Posted receipts exactly cover every line. Reject over-receipt per line. |

Reject all other transitions. Received and cancelled are terminal. Reject direct status and approver input. Approval stays disabled until table 157 supplies verifiable quantities. Only the future goods receipt workflow may apply receipt actions, with no manual receipt buttons on an order. No PO action moves stock or creates a payment. Stop at 156.

Allow archive only on drafts after checking dependencies, retention holds and protected numbers. Require separate restore authorization, repeat those checks and validate branch access, references and number conflicts before restoring a draft. Block hard deletion.

## Approved implementation and verification

- Add the migration, model, factory and opt-in seeder. Use a form request, policy, transaction with locked state checks, and audit records for each change. Scope reads and writes to the authenticated clinic and allowed branches.
- Default deny for Staff and Clinical. Require clinic.purchase_orders.view plus the relevant create, update, approve, cancel, archive or restore permission for actions. No automatic grants.
- Add a React list with search, sorting, filters, pagination and one named button per available action. Explain unavailable approval. Cover validation, empty, loading and forbidden states in English, Dari and Pashto with RTL checks.
- Test the migration on in-memory SQLite, audit and rollback, duplicates, invalid transitions, quantity prerequisites, cross-clinic links and access, missing branch rights, archive and restore, and supplier regression. Review the diff and record actual results before owner acceptance. The approved scope excludes exports.

## Build evidence · 29 December 2026

The [migration](../../database/migrations/inventory/2026_12_29_140000_create_purchase_orders_table.php) creates the ten approved columns and deleted_at. It guards draft creation, identity, archival, transitions and hard deletion. The [model](../../app/Models/Inventory/PurchaseOrder.php) scopes saves by clinic and branch. A [factory](../../database/factories/Inventory/PurchaseOrderFactory.php) and [opt-in seeder](../../database/seeders/Inventory/PurchaseOrderSeeder.php) support test and demo drafts. The supplier test now uses the real order table.

The [policy](../../app/Policies/PurchaseOrderPolicy.php), [request](../../app/Http/Requests/PurchaseOrderRequest.php), [service](../../app/Services/Inventory/PurchaseOrders.php) and [routes](../../routes/purchase-orders.php) enforce effective branch access, view and action permissions, locked writes and signed audit records. The [controller](../../app/Http/Controllers/Clinic/Management/PurchaseOrderController.php) serves the [workflow page](../../resources/js/pages/clinic/purchase-orders/index.tsx) at `/clinics/{clinic}/branches/{branch}/purchase-orders`. Users enter and view order times in UTC. The sidebar uses the existing clinic navigation branch. No permissions were synchronized or granted. The existing clinic_admin wildcard would include these codes during a future role matrix sync.

**Available now in the build** — create, edit, cancel, archive and restore drafts. The page explains why approval is disabled. The API and database reject approval and receipt changes while quantities cannot be verified. Enabling approval requires a subsequent migration to revise the workflow guard and service integration with table 157. Only posted goods receipts may drive receipt states later. Neither downstream table was built.

### Results

- In-memory SQLite passed 41 tests and 841 assertions across [PurchaseOrderTest](../../tests/Feature/PurchaseOrderTest.php), SupplierTest, StockLocationTest, PermissionCatalogTest and ExpenseBranchAllocationTest. Coverage includes rollback and reapplication of the migration, FK integrity, same-clinic duplicates across branches, number reuse by a different clinic, invalid state and direct writes, membership and role denial, signed changes, rollback on audit failure, seed replay, list controls, dependencies and restore conflicts.
- [Purchase order React tests](../../tests/frontend/purchase-orders.test.tsx) and app-sidebar tests passed 33 tests. These cover request payloads, action confirmation, loading, errors, empty results, restricted controls and RTL.
- Headless Edge checked English, Dari and Pashto at 375 and 1280 pixels with the application CSS. All 18 combinations of language, width and screen state passed for the list with draft form, empty results and access denied. Checks included document width, direction, LTR time input and validation after an intercepted save. Browser data was synthetic. Laravel HTTP tests covered real writes on in-memory SQLite.
- Reviewed the scoped diff. Pint passed for the order PHP files and SupplierTest. PHPStan passed for the new production PHP files. TypeScript and scoped whitespace checks passed.
- No PostgreSQL test, persistent migration, permission synchronization, role grants, commit or push. Table 142 remains closed. Work stopped at table 156 for owner review.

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
- 21 Exports is N/A because the approved workflow excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Owner sign-off · 29 December 2026

The project owner wrote “Accept build and close table 156”. Table 156 is closed within the verified in-memory SQLite, React and browser scope. Purchase order approval still depends on table 157, and receiving depends on the goods receipt workflow.

PostgreSQL verification and deployment remain separate. Closure changed only this review. No database changes, permission synchronization, grants, commit or push were performed. Work stopped at table 156.

## Standalone draft correction · 29 December 2026

The owner approved implementation and verification with “Approve the table 156 corrective changes”. The original sign-off and checkpoints above describe the earlier build.

After order line integration, a draft currency or date change queried `purchase_order_items` before its migration was installed. The new [HTTP regression test](../../tests/Feature/PurchaseOrderTest.php#L212) reproduced HTTP 500 on the update before the fix. Listing orders with line permissions also depended on that table.

- The [line policy](../../app/Policies/PurchaseOrderItemPolicy.php) now requires the table for line access. When it is absent, the order list skips the line query and hides Order items and Approve. Direct requests to list items or approve a draft return HTTP 403.
- [Header validation](../../app/Services/Inventory/PurchaseOrderItems.php) skips line checks when the table is absent. Existing reference checks and signed audit records remain in effect. Once installed, the usual currency, delivery date and positive quantity checks apply. No schema or workflow changes were needed.
- The [React regression test](../../tests/frontend/purchase-orders.test.tsx#L105) confirms draft editing remains available while item and approval controls are hidden.

### Verification of the correction

- In-memory SQLite passed 33 tests and 789 assertions across PurchaseOrderTest, PurchaseOrderItemTest and SupplierTest. The new test removes and reinstalls the line migration, verifies the saved currency and UTC order date, checks the signed update and denied actions, and confirms an empty order still fails approval after reinstallation.
- Vitest passed 43 tests across purchase orders, order items and the sidebar, including Dari and Pashto RTL component checks.
- Reviewed the scoped changes. Pint passed for the changed PHP files, PHPStan passed for the changed policy and service, and TypeScript passed with no emit.
- Browser acceptance and PostgreSQL were not rerun. No persistent migration, permission sync, role grants, commit or push. Table 157 build acceptance remains separate.

### Owner acceptance of the correction · 29 December 2026

The project owner wrote “Accept corrective changes and close table 156”. **Table 156 is closed**, including the standalone draft correction verified above. All 23 applicable checkpoints remain accepted. Checkpoint 21 remains N/A because exports are outside the approved scope.

## Commit and push · 30 December 2026

The owner answered “Yes, push 155–159”. Tables 155 to 159 were committed together with only their own lines in the shared files. No development database write was part of that approval.

## Development database · 30 December 2026

Owner, in chat: “Apply 155–159 to the development database”. Backup `database/backups/database-before-155-159-inventory-purchasing-20261230-031857.sqlite`, integrity ok. The five migrations of tables 155 to 159 were applied by path. After: integrity ok, no foreign key problems, migrations 193 to 198, all six tables present and empty. Permissions (466) and grants (803) unchanged, so nobody can open these pages until the permissions are synced and granted.

Owner, in chat: “Sync them”. Backup `database/backups/database-before-inventory-purchasing-permission-sync-20261230-031957.sqlite`, integrity ok. The 25 permissions of tables 155 to 159 were added through the app's catalog service, limited to these (ids 467 to 491; permissions 466 to 491). Grants unchanged at 803; no role holds them.

Owner, in chat: “Grant to clinic admin”. Backup `database/backups/database-before-inventory-purchasing-role-grant-20261230-032030.sqlite`, integrity ok. `clinic_admin` was granted the 25 permissions of tables 155 to 159 through the app's matrix service, limited to these (grants 803 to 828), no revocations.
