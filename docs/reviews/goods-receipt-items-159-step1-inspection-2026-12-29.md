# Table 159 · goods_receipt_items

R2.4 · S08 Purchasing, goods receipt and stock operations · 29 December 2026

**Accepted and closed** on 30 December 2026. The owner wrote “Approve as recommended” to the inspection and proposal. The pasted sheet stopped at “Rounding follows” in step 6, so the usual tests and close step were assumed.

## Inspection

- The new app had no table, model, service or page. [PurchaseOrderItems](../../app/Services/Inventory/PurchaseOrderItems.php) already refused to archive a line used by a receipt line.
- No matching legacy table or fields in `D:\dental\dentalMIS`.
- clinics, goods_receipts, inventory_items, inventory_lots, purchase_order_items and stock_locations are closed.
- Development SQLite lacks the order, lot and receipt tables, so those migrations must be applied before this one.
- The sheet marks goods_receipt_id optional; the catalog marks it required. It was built required.

## Approved rules, as built

| Column | Rule |
| --- | --- |
| id, clinic_id | Primary key; clinic from the signed-in context |
| goods_receipt_id | Required, a draft receipt of the same clinic |
| purchase_order_item_id | Required, a current line of that receipt's order |
| item_id, unit_cost_snapshot NUMERIC(19,4) | Copied from the order line, never typed or changed |
| lot_id | Required for lot-tracked items and refused for others; same item; expired lots refused |
| stock_location_id | Active location in the receipt's branch |
| quantity_base NUMERIC(18,4) | Above zero, no finer than the unit; one receipt's lines cannot exceed the ordered quantity |

Lines on a draft receipt can be permanently removed with an audit record (owner approved). Posting stays off until the stock transaction tables exist. A location used by a draft receipt line cannot be deactivated. A lot used by any receipt line cannot be archived (existing reference check).

The order quantity limit counts lines of the same receipt only. A limit across posted receipts belongs to the posting step. A lot need not be assigned to the location yet; posting will do that. The expiry check uses the branch date and is in the service, not the database.

## Built

Migration `2026_12_29_230000_create_goods_receipt_items_table.php` with database guards, model, factory, opt-in seeder, policy, request, service, controller, `routes/goods-receipt-items.php` and the React page, opened by a new “Receipt items” button on a receipt. Permissions `clinic.goods_receipt_items.view`, `.create`, `.update` (update covers removal). The page also needs receipt view. English, Dari and Pashto.

Shared files edited: Permission.php, config/permissions.php, bootstrap/app.php, StockLocations.php, the table 158 controller and page, and both language files. The button sits inside table 158's uncommitted files, so 158 must be committed with or before 159.

## Checks

| Check | Result |
| --- | --- |
| Table 159 server tests | 6 passed |
| Related server tests (receipts, orders, locations, lots, transfers, permissions) | 78 passed |
| All screen tests | 776 of 777; the known identity document types test fails |
| Pint, PHPStan, TypeScript, build | Passed. Pint findings in bootstrap/app.php exist on HEAD too |
| Browser on a database copy | Add, over-quantity refusal, lot choice, remove, Dari RTL; no console errors |
| Full server suite | The run on a frozen copy hung and was stopped without a result. The suite was then run on the committed code; see the owner sign-off |

## Owner sign-off · 30 December 2026

Asked “Close 159 and commit and push tables 155–159 together?”, the owner answered “Yes, push 155–159”. Acceptance covers the documented build and its recorded limitations.

## Open for the owner

A development database write, permission sync and role grant each need their own word. PostgreSQL is unverified.

## Development database · 30 December 2026

Owner, in chat: “Apply 155–159 to the development database”. Backup `database/backups/database-before-155-159-inventory-purchasing-20261230-031857.sqlite`, integrity ok. The five migrations of tables 155 to 159 were applied by path. After: integrity ok, no foreign key problems, migrations 193 to 198, all six tables present and empty. Permissions (466) and grants (803) unchanged, so nobody can open these pages until the permissions are synced and granted.

Owner, in chat: “Sync them”. Backup `database/backups/database-before-inventory-purchasing-permission-sync-20261230-031957.sqlite`, integrity ok. The 25 permissions of tables 155 to 159 were added through the app's catalog service, limited to these (ids 467 to 491; permissions 466 to 491). Grants unchanged at 803; no role holds them.

Owner, in chat: “Grant to clinic admin”. Backup `database/backups/database-before-inventory-purchasing-role-grant-20261230-032030.sqlite`, integrity ok. `clinic_admin` was granted the 25 permissions of tables 155 to 159 through the app's matrix service, limited to these (grants 803 to 828), no revocations.
