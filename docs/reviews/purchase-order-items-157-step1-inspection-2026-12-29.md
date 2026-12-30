# Table 157 · purchase_order_items

R2.4 · S08 Purchasing, goods receipt and stock operations · 29 December 2026

**Accepted and closed on 29 December 2026.** The owner first wrote “Approve table 157 as recommended”, confirming the seven definitions, existing workflow, verification and necessary corrections.

## Initial inspection before implementation

| Area | Finding |
| --- | --- |
| New app | No dedicated migration, model, factory, seeder, route, controller, request, policy, permission, service, React page or test for order lines. No goods_receipt_items implementation. |
| Existing order service | [PurchaseOrders](../../app/Services/Inventory/PurchaseOrders.php#L56) rejects approval and already checks purchase_order_items by clinic_id and purchase_order_id before order archive or restore. The check includes archived lines. |
| Existing workflow | The [order migration](../../database/migrations/inventory/2026_12_29_140000_create_purchase_orders_table.php#L65) prevents approval and approver changes. The [React page](../../resources/js/pages/clinic/purchase-orders/index.tsx#L188) disables Approve. Reuse the [route](../../routes/purchase-orders.php), [policy](../../app/Policies/PurchaseOrderPolicy.php) and existing approval permission. |
| Existing inventory | [InventoryItems](../../app/Services/Inventory/InventoryItems.php#L76) protects base units for reorder policies and item units. It has no purchase line guard. The order and item schemas both supply UNIQUE (clinic_id, id). |
| Legacy | Searches of source, migrations, SQL and documentation in `D:\dental\dentalMIS` found only general procurement localization references. Read-only inspection of database/database.sqlite (11 tables) and database/p03_dev.sqlite (47 tables) found no matching order line table or equivalent fields. There are no legacy fields to map. |
| Development SQLite | Both clinics and inventory_items exist. All 12 inventory items were active and unarchived. Neither purchase_orders nor purchase_order_items was present. No purchase order migrations or permission codes were installed. Apply 156 before 157 in any later deployment. |

### Dependency sign-off

- [clinics](../../P05-module-review.md#L345) received owner sign-off on 5 December 2026.
- [inventory_items](inventory-items-123-step1-inspection-2026-12-24.md#L86) closed on 24 December 2026.
- [purchase_orders](purchase-orders-156-step1-inspection-2026-12-29.md#L118) closed on 29 December 2026 within the verified SQLite, React and browser scope. The parent migration is present in the workspace. Its deployment and PostgreSQL verification remain separate.

## Approved additive schema

All seven requested columns are required.

| Column | Type | Rule |
| --- | --- | --- |
| id | BIGINT identity | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | FK to clinics.id from the authorized order context |
| purchase_order_id | BIGINT | (clinic_id, purchase_order_id) references purchase_orders(clinic_id, id) |
| item_id | BIGINT | (clinic_id, item_id) references inventory_items(clinic_id, id) |
| quantity | NUMERIC(18,4) | Positive quantity in the base unit, capped at the smaller of four decimals and the unit precision |
| unit_cost_snapshot | NUMERIC(19,4) | Nonnegative cost per base unit in the order currency, up to four decimals |
| expected_on | DATE | Valid delivery date on or after the order date in the branch time zone |

Add nullable `deleted_at TIMESTAMPTZ` for SoftDeletes. Use restrictive foreign keys, indexes on clinic_id, purchase_order_id and item_id, and UNIQUE (clinic_id, id) for future receipt references. Keep the parent and item fixed on each line. Allow the same item on multiple lines for separate deliveries or costs. Use the line ID to distinguish them.

## Approved decisions

1. **Draft lines.** Create, edit, archive and restore only on an unarchived draft in an authorized branch. Require an active unarchived same-clinic item for create, edit, restore and approval. Allow archiving a stale draft line. Protect against hard deletion. Check receipt dependencies, retention holds and protected order numbers on archive and restore. Revalidate the parent, item, date and quantities on restore. Keep the existing order archive guard, including archived lines.
2. **Preserve units and costs.** Once any line exists, keep the order currency and referenced item's base unit fixed, including for archived lines. Prevent an order date change that would put a live delivery date before the order date. Recheck archived dates on restore. Show the unit and currency on the form.
3. **Rounding.** Preserve four-place unit cost precision. Reject excess input precision. Follow the [invoice calculation](../../app/Services/Finance/InvoiceCalculator.php#L21) using decimal multiplication, rounding each line half up to the order currency's minor units, then summing rounded active lines. For a two-decimal currency, 3 × 1.2350 gives 3.71. No stored total, payment or stock movement.
4. **Enable approval in table 156.** Use a new reversible migration to revise the existing workflow guard. Reuse the named Approve action and require the existing approval permission plus order and line visibility. Lock the order and current lines, require at least one active line, revalidate every active line and order reference, and record the authenticated approver and signed audit event. Freeze lines after approval or cancellation. Keep receipt transitions blocked. Rollback must reinstate the original guard.
5. **Access and interface.** Add default-deny clinic.purchase_order_items permissions for view, create, update, archive and restore. Require parent order view and effective branch access. Scope all reads and writes through the clinic and parent branch. Add a line list and form from each order, SKU and name search, sorting, filters, pagination, English, Dari and Pashto, RTL, validation, loading, empty and access-denied states. No automatic grants. Exports are outside the proposed scope.
6. **Verification.** Add a factory, opt-in seeder, policy, form request and transactional service with audited changes. Test in-memory SQLite migration and rollback in dependency order, repeat seeding, cross-clinic and branch denial, decimal accuracy, currency rounding, lifecycle and restore conflicts, approval and freeze rules, audit rollback, and React and browser behavior. Update the [parent tests](../../tests/Feature/PurchaseOrderTest.php) to preserve empty-order rejection and cover valid approval.

Approval covers the build and isolated verification. No development migration, permission sync, role grants, commit or push are proposed. Stop at 157 for owner sign-off. Table 158 remains separate.

## Implementation review · 29 December 2026

The current working tree contains the implementation. The review retained it and the approved schema. The three parent sign-offs above were checked again, including [acceptance of the standalone table 156 correction](purchase-orders-156-step1-inspection-2026-12-29.md). The legacy source and both SQLite schemas still have no matching table or fields.

- The [migration](../../database/migrations/inventory/2026_12_29_150000_create_purchase_order_items_table.php) supplies the seven required columns, nullable deleted_at, both tenant foreign keys, three indexes and reversible approval guards. The [model](../../app/Models/Inventory/PurchaseOrderItem.php) uses SoftDeletes and rounds each line to the order currency. The [factory](../../database/factories/Inventory/PurchaseOrderItemFactory.php) and [opt-in seeder](../../database/seeders/Inventory/PurchaseOrderItemSeeder.php) support test and demo lines.
- The [routes](../../routes/purchase-order-items.php), [policy](../../app/Policies/PurchaseOrderItemPolicy.php), [request](../../app/Http/Requests/PurchaseOrderItemRequest.php) and [service](../../app/Services/Inventory/PurchaseOrderItems.php) enforce branch and clinic access, action permissions, draft-only edits, archive and restore protections, locked transactions and audit records. Approval requires valid active lines. Receipt transitions remain unavailable.
- The [controller](../../app/Http/Controllers/Clinic/Management/PurchaseOrderItemController.php) and [React page](../../resources/js/pages/clinic/purchase-order-items/index.tsx) provide entry from the parent order, list and form, SKU and name search, sorting, active and archived filters, pagination and totals. Reviewed the related changes to permissions, route registration, parent order approval and inventory base-unit protection.

### Corrections

The [new regression test](../../tests/Feature/PurchaseOrderItemTest.php#L149) reproduced a database constraint error before the service could validate the stored quantity. SQLite rounds 99999999999999.9999 to 100000000000000 and 999999999999999.9999 to 1000000000000000. These exceed the respective quantity and unit cost limits. The service now checks SQLite numeric conversion for long inputs before saving and keeps the existing post-save comparison. Both create and update return a field error without changing lines or audit history. Large whole amounts that retain their precision still save. Added the missing Dari and Pashto accuracy message.

### Verification

- In-memory SQLite passed **56 tests and 1,243 assertions** across [PurchaseOrderItemTest](../../tests/Feature/PurchaseOrderItemTest.php), PurchaseOrderTest, InventoryItemTest, SupplierTest and PermissionCatalogTest. Coverage includes migration rollback and reapplication, seed replay, signed changes and rollback, cross-clinic and branch denial, decimal precision, rounding at zero, two and three currency decimal places, approval and freeze rules, and archive and restore conflicts.
- Vitest passed **43 tests** across [order items](../../tests/frontend/purchase-order-items.test.tsx), orders and the sidebar. Both translation files contained all 47 distinct keys checked across the line page, forbidden page, request and service.
- Headless Edge passed **30 combinations** of English, Dari and Pashto, widths of 375 and 1280 pixels, and five states covering draft forms, empty results, approved orders, archived lines and access denial. Checks included control bounds, document width, RTL direction, LTR numbers and dates, loading, validation and editing. The browser used the real React components and application CSS with synthetic data and intercepted submissions. The Laravel tests covered database writes.
- Scoped Pint and PHPStan checks, TypeScript without emit and whitespace checks passed.

Development SQLite has neither purchase table nor its permissions installed. A later deployment must apply 156 before 157. PostgreSQL and a live authenticated browser session were outside this verification. No persistent migration, permission synchronization, grants, commit or push were performed. Work stopped at 157 for owner review.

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

The project owner wrote “Accept build and close table 157”. Table 157 is closed within the verified in-memory SQLite, React and browser scope described above. PostgreSQL verification and deployment remain separate. Closure changed only this review. Work stopped at table 157.

## Commit and push · 30 December 2026

The owner answered “Yes, push 155–159”. Tables 155 to 159 were committed together with only their own lines in the shared files. No development database write was part of that approval.

## Development database · 30 December 2026

Owner, in chat: “Apply 155–159 to the development database”. Backup `database/backups/database-before-155-159-inventory-purchasing-20261230-031857.sqlite`, integrity ok. The five migrations of tables 155 to 159 were applied by path. After: integrity ok, no foreign key problems, migrations 193 to 198, all six tables present and empty. Permissions (466) and grants (803) unchanged, so nobody can open these pages until the permissions are synced and granted.

Owner, in chat: “Sync them”. Backup `database/backups/database-before-inventory-purchasing-permission-sync-20261230-031957.sqlite`, integrity ok. The 25 permissions of tables 155 to 159 were added through the app's catalog service, limited to these (ids 467 to 491; permissions 466 to 491). Grants unchanged at 803; no role holds them.

Owner, in chat: “Grant to clinic admin”. Backup `database/backups/database-before-inventory-purchasing-role-grant-20261230-032030.sqlite`, integrity ok. `clinic_admin` was granted the 25 permissions of tables 155 to 159 through the app's matrix service, limited to these (grants 803 to 828), no revocations.
