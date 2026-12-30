# Table 164 · stock_transaction_lines

R2.4 · S08 Purchasing, goods receipt and stock operations · Working days 291–292 · 30 December 2026

**Accepted and closed on 30 December 2026.** All 22 applicable checkpoints are complete. Checkpoints 19 and 21 are N/A for the reasons recorded below.

**Approved for implementation on 30 December 2026.** The owner wrote “Approve table 164 as recommended” after the inspection and proposal. This covers the eight columns, linked posting and isolated PostgreSQL verification.

## Inspection before implementation

The app has no dedicated line migration, model, factory, seeder, route, request, controller, policy, permissions, service, React page or test suite. Searches included stock movement and balance equivalents and the field quantity_delta_base. No posted quantity ledger or balance table was found.

- The [table 163 migration](../../database/migrations/inventory/2026_12_29_220000_create_stock_transactions_table.php#L38) already has the transaction identity, branch, unique source and reversal keys, paired posting fields and draft guards. The [service](../../app/Services/Inventory/StockTransactions.php#L33) and [request](../../app/Http/Requests/StockTransactionRequest.php#L20) allow manual adjustment headers only. Reuse the header and its branch access, numbering, audit and navigation. The header request must continue to reject nested lines and user-supplied posting fields.
- The [lot schema](../../database/migrations/inventory/2026_12_29_120000_create_inventory_lots_table.php#L28) separates item ownership from location assignments. [InventoryLots::requireUsable](../../app/Services/Inventory/InventoryLots.php#L173) checks access, assignment, receipt and expiry in the branch time zone. Assignment alone establishes no quantity.
- [Receipt lines](goods-receipt-items-159-step1-inspection-2026-12-29.md) and [treatment usage](treatment-material-usages-162-step1-inspection-2026-12-29.md) exist as draft workflows. [Transfer headers](stock-transfers-160-step1-inspection-2026-12-29.md) exist. Transfer items (161) are missing. None of these workflows currently posts a movement.
- Legacy source, migration drafts, SQL, documentation and routes under `D:\dental\dentalMIS` yielded no matching line table. Read-only inspection of `database/database.sqlite` (11 tables) and `database/p03_dev.sqlite` (47 tables) found no candidate table or quantity, cost and location field matches. There are no matching legacy fields to list.
- Development SQLite contains clinics, inventory_items, inventory_lots, inventory_lot_locations, stock_locations, goods_receipts, goods_receipt_items and stock_transfers. It lacks treatment_material_usages, stock_transactions, stock_transaction_lines, stock_transfer_items and stock_balances. No line permissions are installed. A later deployment requires the missing parents in dependency order, including 162 before 163 before 164.

## Dependencies

| Parent | Owner evidence |
| --- | --- |
| clinics | [Signed off 5 December](../../P05-module-review.md#L345) |
| inventory_items | [Closed 24 December](inventory-items-123-step1-inspection-2026-12-24.md#L86) |
| inventory_lots | [Closed 29 December](inventory-lots-155-step1-inspection-2026-12-29.md#L100) |
| stock_locations | [Signed off 24 December](stock-locations-125-step1-inspection-2026-12-24.md#L29) |
| stock_transactions | [Accepted and closed 30 December](stock-transactions-163-step1-inspection-2026-12-29.md#micro-checkpoints) |

All five parents have final acceptance. The owner authorized work on table 164 while table 163 was open so the PostgreSQL concurrency test could use real stock lines.

## Eight approved columns

The v5.1 Micro Level Development Roadmap, Table Roadmap and Development Tracker identify this work as 164. The v5.1 data dictionary, S08.10, column rows 1276–1283, and System Documentation agree on the definitions below. The older v5 catalog at lines 2726–2738 specifies NUMERIC(18,6) quantity and nullable NUMERIC(18,4) cost. Recommend the v5.1 definitions to match receipt and clinical quantities and costs.

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id from authenticated context |
| transaction_id | BIGINT | Yes | Composite FK with clinic_id to stock_transactions |
| item_id | BIGINT | Yes | Composite FK with clinic_id to inventory_items |
| lot_id | BIGINT | No | Composite FK with clinic_id to inventory_lots, required exactly for lot-tracked items |
| stock_location_id | BIGINT | Yes | Composite FK with clinic_id to stock_locations in the header branch |
| quantity_delta_base | NUMERIC(18,4) | Yes | Nonzero signed base quantity, positive in and negative out |
| unit_cost_snapshot | NUMERIC(19,4) | Yes | Nonnegative cost per base unit, zero permitted |

All four composite parents already have unique (clinic_id, id) keys. Use restrictive foreign keys, individual indexes on all five foreign key columns and a lookup index on (clinic_id, stock_location_id, item_id, lot_id). Enforce lot and item agreement, branch membership of the location, precision and protected history in the service and database. Do not duplicate header status, branch or posting fields. No deleted_at, user deletion, restore or automatic timestamps.

## Approved additive build

1. **Draft lines.** Add a migration, model, factory and opt-in audited demo seeder. Open a line list from an authorized adjustment header. Allow create and correction only on unposted manual adjustments. Lock the parent on every write. Fix clinic and transaction identity. Validate the item, location, tracked lot, assignment and dates again at posting. Protect the referenced base unit and preserve historical visibility. Keep repeated lines visible and aggregate them before checking stock.
2. **Access and audit.** Require header view and the corresponding line permission for the active clinic and branch. Add default-deny clinic.stock_transaction_lines.view, .create and .update permissions. Check lot visibility and source-specific authorization, including clinical access. Require the existing header post or reverse permission and full line visibility for those actions. Scope every lookup, count, search, mutation and option list. Use form requests, transactions and signed audit events with field changes. No automatic grants.
3. **Costs.** Reject quantities finer than the base unit permits or beyond four decimals. Preserve decimal values exactly and reject SQLite inputs that cannot round-trip. Use branch currency for adjustments, purchase order currency for receipts and the verified original usage currency for treatment. Preserve the code, minor units and base unit as signed audit evidence. Multiply the signed delta by unit cost exactly, round each line half up to that currency's minor units, and never sum unlike currencies. Reversals retain the original cost and currency.
4. **Post.** Add a forward migration to replace the specific draft-only guards when the real posting path is ready. Keep the existing migrations intact. Lock the draft and lines. Reject empty, invalid or already finalized movements. Serialize writers by locking affected inventory item rows in a consistent clinic and item order, including items with no prior stock. After acquiring locks, read fresh committed totals for each clinic, location, item and optional lot. Combine all deltas per key, including untracked stock as one null-lot group. Reject the entire operation if any resulting total is negative. Do not offset a deficit against another location or lot. Commit posting time, actor, lines, source state and audit together. Enforce the same invariants against direct database writes. Treat a repeated submission as the same posting without adding movements.
5. **Reverse.** Require an authorized reason. Create one linked compensating header and exactly opposite lines, matching each original item, location, lot, magnitude and cost. Apply the same stock check, including when reversing an inbound movement. Preserve the posted original. Reject self-links, chains, repeat compensation and any change to finalized lines. Reconcile from all posted deltas, including reversals. The roadmap reserves the rebuildable balance table for 169.
6. **Sources.** Generate receipt and treatment lines through their own authorized posting actions. For receipts, lock the order and ordered quantities, check outstanding quantities across posted receipts, establish eligible lot assignments, and update order progress atomically. For treatment, deduct once from the original location and lot and preserve clinical visibility. Keep source reversal synchronized with its original workflow. Keep both transfer directions blocked until 161 provides real item quantities and matching shipment and receipt checks. Do not fabricate source rows or expose a general source selector.
7. **Screen.** Provide a React list, draft form, search, sorting, filters, pagination and named actions. Show English, Dari and Pashto labels, RTL layout, readable signed numeric values, validation, loading, empty and denied states, and read-only posted history.

## Acceptance evidence required

- In-memory SQLite migration, rollback and reapplication. Verify foreign keys, invalid links across clinics and branches, lot and item mismatch, unit precision, currency rounding, signed audits and rollback, unauthorized actions, repeat submissions, immutable history, exact compensation and reconciliation.
- React and browser tests in all three languages at mobile and desktop widths. Verify the form cannot mutate a posted line.
- **Mandatory PostgreSQL test for 163.** Use a fresh, owner-approved, password-protected disposable cluster bound to loopback with synthetic data. Use the actual 163 and 164 migrations, database guards and posting service. Document any synthetic upstream tables required by SQLite-only parents. Never use development or production data. Stop and remove the disposable cluster after verification.
- Post five units, then make two independent connections attempt to issue four units each against the same key with overlapping transactions. Prove one commits and the other rechecks availability and fails. Confirm one unit remains, no partial write or success audit survives the failure, and retrying the successful request cannot deduct again. Repeat with and without a lot. Test a zero opening balance, repeated lines, simultaneous edit and post, and reversal that would overdraw stock. A lock timeout alone does not count as a pass.
- Record the results and inspect the diff. Closure of 163 requires both a passing concurrent issue test and owner acceptance. Stop before 165.

## Build and verification · 30 December 2026

The owner approved the inspection and proposal on 30 December and accepted the verified build later that day.

- The [line migration](../../database/migrations/inventory/2026_12_30_080000_create_stock_transaction_lines_table.php) adds all eight columns, tenant keys, indexes and protection for recorded movements. The [workflow migration](../../database/migrations/inventory/2026_12_30_081000_integrate_stock_posting.php) extends receipt, purchase order and treatment transitions. The only changes to the three earlier migrations expose their guard builders for reuse. Their original migration behavior is unchanged.
- The [line service](../../app/Services/Inventory/StockTransactionLines.php) locks the parent and validates branch, item, lot, assignment, dates, precision and original currency. Draft changes use separate view, create and update permissions. The model, factory, opt-in demo seeder, policy, form request and controller are in place. Signed audit details retain the original currency and unit.
- [Posting](../../app/Services/Inventory/StockPosting.php) serializes inventory item locks in ID order and reconciles the signed deltas by clinic, location, item and lot. Only posted movements contribute. Each reversal is linked once and offsets the original quantities at their original costs. Order progress, receipt and clinical movements use their own authorized workflows. Transfer posting remains blocked until table 161 supplies transfer lines.
- The [React screen](../../resources/js/pages/clinic/stock-transaction-lines/index.tsx) supports draft entry and correction, search, filters, sorting, pagination, current balance and read-only history. The header links to adjustment and reversal lines. Source-specific access remains on the receipt and clinical pages.
- All 120 tests in 13 in-memory SQLite suites passed with 2,765 assertions. They covered rollback and reapplication, tenant and branch isolation, signed audit and failure rollback, currency rounding, repeat requests, immutable history, order reconciliation, lot assignments and clinical deduction. See [line tests](../../tests/Feature/StockTransactionLineTest.php), [receipt tests](../../tests/Feature/GoodsReceiptItemTest.php) and [clinical tests](../../tests/Feature/TreatmentMaterialUsageTest.php).
- Reviewed the scoped diff and new files, including the integration points in the existing workflows. Scoped whitespace checks passed.
- All 41 frontend tests in six suites passed. TypeScript, scoped Pint and production PHPStan checks passed. Both translation catalogs contained all 129 scanned messages. Headless Edge passed 36 line cases and 36 header cases at 375 and 1280 pixels across English, Dari and Pashto. These checks used real React components and CSS with synthetic page data and intercepted requests. A 40-character transaction number now wraps on narrow screens.
- No persistent migrations, seed runs, permission sync, grants, commit or push. Deployment still requires the missing prerequisites. Work stopped before table 165.

### Disposable PostgreSQL verification

The [overlapping writer test](../../tests/Feature/StockPostingPostgresTest.php) passed with 45 assertions in its parent process. The test used the real 163 and 164 migrations, guard functions, services and audit code. Earlier SQLite-only dependencies required synthetic parent, permission, source and audit tables. The PostgreSQL run covered adjustment posting. Receipt and treatment integration ran on SQLite. The password-protected server listened on loopback only. The temporary cluster was stopped and removed.

| Case | Observed result for both tracked and untracked items |
| --- | --- |
| Issue against zero | Rejected before posting |
| Edit during posting | A second PHP process waited for the posting lock and then refused the edit |
| Two issues of four against five | PostgreSQL confirmed a blocked second writer. The first posted two lines of −2. The second rechecked availability and failed for insufficient stock. One remained. |
| Retry and rollback | One success audit for the winner. The loser remained a draft with no posting audit. Retrying the winner left one unit. |
| Direct database writes | PostgreSQL rejected an edit of a posted line, header deletion and an overdraft even with a posting audit present. |
| Compensation | Reversing the opening balance was rejected. Reversing the issue twice restored five units exactly once. |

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
- 19 Delete / restore is N/A because the approved lifecycle protects drafts and posted evidence.
- [x] 20 Localization
- 21 Exports is N/A because exports are outside the approved screen.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Owner sign-off · 30 December 2026

The owner wrote “accept build” in response to the joint acceptance request for tables 163 and 164. This closes table 164 for the approved scope and verification recorded above. Deployment and permission grants remain separate. Work stopped before table 165.
