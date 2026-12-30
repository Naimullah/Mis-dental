# Table 158 · goods_receipts

R2.4 · S08 Purchasing, goods receipt and stock operations · 29 December 2026

**Accepted and closed on 29 December 2026.** The owner first wrote “Approve table 158 as recommended”, approving the inspection, nine definitions, protected lifecycle, draft workflow and isolated verification.

## Inspection before implementation

At inspection the app had no dedicated goods receipt migration, model, factory, seeder, enum, permissions, policy, form request, controller, routes, service, React page or tests. Patient payment receipts and expense document types serve other workflows.

- [PurchaseOrders](../../app/Services/Inventory/PurchaseOrders.php#L82) blocks cancellation, archive and restore if any receipt links to the order in the clinic. This includes drafts and reversed receipts. [Suppliers](../../app/Services/Inventory/Suppliers.php#L117) already checks goods_receipts by clinic and supplier.
- [PurchaseOrderTest](../../tests/Feature/PurchaseOrderTest.php#L206) creates a two-column substitute that will conflict with the migration. Replace it with a real receipt on an approved order, verify cancellation is blocked and verify a draft order cannot be linked. Update migration tests to roll back children first and reapply parents first.
- The [order workflow guard](../../database/migrations/inventory/2026_12_29_150000_create_purchase_order_items_table.php#L56) blocks changes to receiving states. Neither goods_receipt_items nor stock_transactions exists. A receipt header alone cannot establish physical quantities or create stock movements.
- Searches of source, migrations, SQL and documentation under `D:\dental\dentalMIS` and read-only inspection of database/database.sqlite (11 tables) and database/p03_dev.sqlite (47 tables) found no matching goods receipt table. There are no legacy fields to map.
- Development SQLite contains clinics, clinic_branches, suppliers and users. It lacks purchase_orders, purchase_order_items, goods_receipts, goods_receipt_items and stock_transactions. No purchase order or goods receipt permission codes were installed. A later deployment needs 156 and 157 before 158 for approved orders.

## Dependency acceptance

| Parent | Owner evidence |
| --- | --- |
| clinic_branches | [7 December 2026, SQLite](Dental-MIS-v5.1-CRUD-inspection.md#L1095) |
| clinics | [5 December 2026](../../P05-module-review.md#L345) |
| purchase_orders | [29 December 2026, including standalone correction](purchase-orders-156-step1-inspection-2026-12-29.md) |
| suppliers | [24 December 2026](suppliers-126-step1-inspection-2026-12-24.md#L36) |
| users | [5 December 2026, SQLite](../../P03-module-review.md#L1185) |

These sign-offs cover their recorded scopes. [Order lines](purchase-order-items-157-step1-inspection-2026-12-29.md) also closed on 29 December. PostgreSQL verification and deployment remain separate.

## Approved additive schema

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id from authenticated context |
| branch_id | BIGINT | Yes | Composite FK with clinic_id to clinic_branches |
| purchase_order_id | BIGINT | Yes | Composite FK with clinic_id to purchase_orders, enforce the same branch |
| supplier_id | BIGINT | No | Composite FK with clinic_id to suppliers, copy the order supplier including null |
| receipt_no | VARCHAR(40) | Yes | Trimmed, nonblank and unique within the clinic across every status |
| received_at | TIMESTAMPTZ | No | UTC posting time set by the server |
| status | VARCHAR(40) | Yes | Default draft, CHECK and PHP enum for draft, posted, reversed |
| received_by | BIGINT | No | FK users.id, set to the authorized actor at posting |

Use restrictive foreign keys, individual indexes on clinic_id, branch_id, purchase_order_id, supplier_id and received_by, and unique keys on (clinic_id, receipt_no) and (clinic_id, id). Enforce order branch and supplier agreement in the service and database. Add no deleted_at or automatic timestamp columns.

## Approved workflow

| Named action | Transition | Conditions |
| --- | --- | --- |
| Create draft | New → draft | Active permitted branch and unarchived approved or partly received order. Match the supplier and validate it when present. Leave received_at and received_by null. |
| Edit draft | draft → draft | Correct receipt_no only. Revalidate the order, access and uniqueness. Keep clinic, branch, order and supplier fixed. |
| Post | draft → posted | Unavailable at 158. Later lock the order and lines, validate positive quantities and remaining balances, and record the receiver and time. Commit status, signed audit, order progress and stock movements together with unique source keys to prevent duplicates. |
| Reverse | posted → reversed | Unavailable at 158. Later require separate authorization and an audited reason. Preserve the original receiver, time and movements. Write compensating movements once and recompute order progress. Reversed is terminal. |

Reject all other transitions and direct status or receiver changes. Preserve visible history. Block deletion, including draft deletion, and restore. With the existing dependency guard an abandoned draft will prevent order cancellation. The proposal keeps this restriction and provides no discard action.

At 158 show unavailable actions with an explanation and reject attempts in the service and database. No order progress, stock or payment changes until real receipt lines and stock posting are integrated. Do not enable posting based solely on table existence.

## Approved implementation and verification

Add a migration, model, factory, opt-in seeder, request, policy, controller, routes and transactional service with signed audit records. Require effective clinic and branch access and default-deny view, create, update, post and reverse permissions. Add a searchable, sortable, filterable, paginated React list and form with English, Dari and Pashto labels, RTL support, validation, loading, empty and denied states.

Test in-memory SQLite migration and rollback, valid audited writes, audit failure rollback, cross-clinic and branch isolation, supplier mismatch, duplicate numbers, protected history, unavailable actions, order dependency guards, React behavior and browser layout. Record results for owner acceptance. Actual posting, reversal and retry verification require the downstream workflow.

## Build evidence · 29 December 2026

The [migration](../../database/migrations/inventory/2026_12_29_170000_create_goods_receipts_table.php) creates the nine approved columns, clinic-scoped keys, five indexes, status and receiver checks, and guards against ineligible orders, mismatched suppliers or branches, identity changes, deletion and order cancellation. SQLite also blocks implicit replacement of an existing row. The [model](../../app/Models/Inventory/GoodsReceipt.php) uses the [status enum](../../app/Enums/GoodsReceiptStatus.php). The [factory](../../database/factories/Inventory/GoodsReceiptFactory.php) takes a real order. The [opt-in seeder](../../database/seeders/Inventory/GoodsReceiptSeeder.php) only adds a draft for an eligible, already approved demo order and skips repeats.

The [policy](../../app/Policies/GoodsReceiptPolicy.php), [request](../../app/Http/Requests/GoodsReceiptRequest.php), [routes](../../routes/goods-receipts.php) and [service](../../app/Services/Inventory/GoodsReceipts.php) require effective branch access, receipt view permission and a separate permission for each write. Changes use locks, transactions and signed audit records. The supplier comes from the order. The only editable field is the receipt number. Every linked receipt prevents order cancellation, even an abandoned draft. There is no delete or restore route.

The [controller](../../app/Http/Controllers/Clinic/Management/GoodsReceiptController.php) and [React page](../../resources/js/pages/clinic/goods-receipts/index.tsx) serve `/clinics/{clinic}/branches/{branch}/goods-receipts`. Navigation follows the existing clinic branch context. The screen supports search by receipt, order or supplier, status filters, sorting and pagination. Post and Reverse are disabled with an explanation. The named endpoints reject transitions, and direct database writes cannot post or reverse. No stock, order progress or payment changes occur at 158.

### Verification

- In-memory SQLite passed **57 tests and 1,299 assertions** across [GoodsReceiptTest](../../tests/Feature/GoodsReceiptTest.php), PurchaseOrderTest, PurchaseOrderItemTest, SupplierTest, PermissionCatalogTest and AdministratorBaselineTest. Coverage includes rollback and reapplication, repeat seeding, signed create and correction, audit failure rollback, cross-clinic and branch isolation, duplicate numbers, mismatched and ineligible orders, protected history, receipt permissions, disabled transitions and cancellation denial. The real receipt fixture replaces the two-column substitute in the earlier purchase order tests.
- Reviewed the scoped diff and new files. Pint, PHPStan, TypeScript without emit and scoped whitespace checks passed. The protected history test also passed separately after a formatting-only correction.
- [Frontend tests](../../tests/frontend/goods-receipts.test.tsx) and the related purchase order, order item and sidebar suites passed 52 tests. Both Dari and Pashto files contain all 43 checked translation keys.
- Headless Edge passed 30 combinations of English, Dari and Pashto, widths of 375 and 1280 pixels, and draft form, empty, posted, reversed and forbidden states. Checks included control bounds, direction, LTR receipt numbers, blocked actions, loading, duplicate validation and draft correction. The browser used the actual components and CSS with synthetic data and intercepted saves. Posted and reversed rows were display fixtures only.
- No development migration, permission synchronization, grants, commit or push. The existing clinic_admin role matrix wildcard would include the new permissions if synchronized. Deployment requires 156 and 157 before 158. PostgreSQL and a live authenticated browser session remain unverified. Stock posting, reversal and retry verification require receipt lines and stock transactions. Work stopped at 158 for owner review.

## Micro-checkpoints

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
- 19 Delete / restore is N/A because the approved protected lifecycle forbids both actions. Denial is tested under database integrity.
- [x] 20 Localization
- 21 Exports is N/A because the approved workflow excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Owner sign-off · 29 December 2026

The project owner wrote “Accept build and close table 158”. All 22 applicable checkpoints are accepted within the verified scope of the protected receipt header and draft workflow. Posting and reversal remain blocked until receipt items and stock transactions are integrated. PostgreSQL verification and deployment remain separate. Closure changed only this review. Work stopped at table 158.

## Commit and push · 30 December 2026

The owner answered “Yes, push 155–159”. Tables 155 to 159 were committed together with only their own lines in the shared files. No development database write was part of that approval.

## Development database · 30 December 2026

Owner, in chat: “Apply 155–159 to the development database”. Backup `database/backups/database-before-155-159-inventory-purchasing-20261230-031857.sqlite`, integrity ok. The five migrations of tables 155 to 159 were applied by path. After: integrity ok, no foreign key problems, migrations 193 to 198, all six tables present and empty. Permissions (466) and grants (803) unchanged, so nobody can open these pages until the permissions are synced and granted.

Owner, in chat: “Sync them”. Backup `database/backups/database-before-inventory-purchasing-permission-sync-20261230-031957.sqlite`, integrity ok. The 25 permissions of tables 155 to 159 were added through the app's catalog service, limited to these (ids 467 to 491; permissions 466 to 491). Grants unchanged at 803; no role holds them.

Owner, in chat: “Grant to clinic admin”. Backup `database/backups/database-before-inventory-purchasing-role-grant-20261230-032030.sqlite`, integrity ok. `clinic_admin` was granted the 25 permissions of tables 155 to 159 through the app's matrix service, limited to these (grants 803 to 828), no revocations.
