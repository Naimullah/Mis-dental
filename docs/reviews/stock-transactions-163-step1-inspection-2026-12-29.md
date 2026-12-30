# Table 163 · stock_transactions

R2.4 · S08 Purchasing, goods receipt and stock operations · Working days 287–290 · 29 December 2026

**Accepted and closed on 30 December 2026.** All 22 applicable checkpoints are complete. Checkpoints 19 and 21 are N/A for the reasons recorded below.

**Approved for implementation on 29 December 2026.** The owner wrote “Accept and close table 160, and approve table 163 as recommended,” covering the eleven columns and protected draft workflow. The PostgreSQL concurrency test passed on 30 December 2026.

## Inspection before implementation

The v5.1 data dictionary (S08.09) reports a visible stock adjustment UI. I searched the current migrations, models, factories, seeders, routes, controllers, requests, services, policies, permissions, React pages, translations and tests for stock transactions, movements, adjustments, ledger and balance equivalents. I found no dedicated implementation or reusable adjustment page. The following related workflows already exist and should be retained.

| Existing work | Integration boundary |
| --- | --- |
| [Goods receipts](../../app/Services/Inventory/GoodsReceipts.php#L97) and [database guard](../../database/migrations/inventory/2026_12_29_170000_create_goods_receipts_table.php#L66) | Receipt drafts cannot post or reverse. Receipt items (159) are missing. |
| [Transfers](../../app/Services/Inventory/StockTransfers.php) and [workflow guard](../../database/migrations/inventory/2026_12_29_180000_create_stock_transfers_table.php#L72) | Requested and cancelled only. Source and destination locations determine the branches. Transfer items (161) are missing. |
| [Treatment material usage](../../app/Services/Inventory/TreatmentMaterialUsages.php#L196) and [database guard](../../database/migrations/inventory/2026_12_29_210000_create_treatment_material_usages_table.php#L60) | Protected drafts. The session determines the branch. Posting and reversal are blocked. |
| [Inventory items](../../database/migrations/inventory/2026_12_24_100000_create_inventory_items_table.php#L8), locations and lots | Item definitions and lot assignments do not establish quantities on hand. No transaction lines (164) or posted balance calculation were found. |

The three source migrations already provide unique (clinic_id, id) keys. Reuse those keys, the branch permission system, clinical visibility rules and signed audit service. Keep existing source guards until the corresponding posting workflows are integrated.

**Legacy search.** No matching table or fields were found in the application, migrations, drafts, SQL, documentation, reference source or routes under `D:\dental\dentalMIS`. Read-only schema checks of `database/database.sqlite` (11 tables) and `database/p03_dev.sqlite` (47 tables) found no inventory movement or adjustment table. There are no legacy columns to map.

**Development SQLite.** Read-only inspection found clinics, clinic_branches, users and stock_locations. It lacks goods_receipts, stock_transfers, treatment_material_usages, goods_receipt_items, stock_transfer_items, stock_transactions and stock_transaction_lines. There are no stock_transactions permission codes installed. Deployment would first require the missing parent migrations and their prerequisites.

## Dependency decisions

| Parent | Recorded evidence |
| --- | --- |
| clinic_branches | [Accepted 7 December, SQLite scope](Dental-MIS-v5.1-CRUD-inspection.md#L1095) |
| clinics | [Signed off 5 December](../../P05-module-review.md#L345) |
| goods_receipts | [Closed 29 December, protected drafts](goods-receipts-158-step1-inspection-2026-12-29.md#L109) |
| stock_transfers | [Accepted and closed 29 December](stock-transfers-160-step1-inspection-2026-12-29.md#L62) |
| treatment_material_usages | [Closed 29 December, protected drafts](treatment-material-usages-162-step1-inspection-2026-12-29.md#L110) |
| users | [Accepted 5 December, SQLite scope](../../P03-module-review.md#L1185) |

All six parents have owner acceptance in their recorded scopes.

## Eleven approved columns

Use the submitted sheet and `DentalMIS v5.1 data dictionary.xlsx`, rows 1265–1275 of the column sheet. The older v5 catalog at lines 2705–2719 specifies 64 characters for transaction_no, 24 for transaction_type and a required posted_at. Recommend 40, 40 and nullable posted_at as requested so drafts are possible.

| Column | Type | Required | Proposed rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id from authenticated context |
| transaction_no | VARCHAR(40) | Yes | Trimmed, uppercase, nonblank and unique within the clinic |
| transaction_type | VARCHAR(40) | Yes | CHECK and PHP enum, types below |
| branch_id | BIGINT | Yes | Composite FK with clinic_id to clinic_branches |
| goods_receipt_id | BIGINT | No | Composite FK with clinic_id to goods_receipts |
| transfer_id | BIGINT | No | Composite FK with clinic_id to stock_transfers |
| treatment_usage_id | BIGINT | No | Composite FK with clinic_id to treatment_material_usages |
| posted_at | TIMESTAMPTZ | No | Server UTC time on posting, null for drafts |
| posted_by | BIGINT | No | FK users.id, authorized actor on posting, null for drafts |
| reversal_of_id | BIGINT | No | Composite FK with clinic_id to stock_transactions |

Use restrictive deletes, unique (clinic_id, id) for child references, unique (clinic_id, transaction_no), and individual indexes on all seven foreign key columns. Enforce the length and posting pair in SQLite as well. No status, balance, deletion or additional timestamp columns.

## Approved actions and constraints

1. **Create and edit drafts.** Permit manual `adjustment` drafts with no source links. The operator supplies a transaction number and can correct it while unposted. Fix clinic, branch and type at creation. Both posting fields must be null. No draft deletion, soft deletion, replacement or restore.
2. **Generate source movements only through authorized workflows.** Reserve `goods_receipt`, `transfer_out`, `transfer_in` and `treatment_usage`. Require exactly the corresponding link and verify the receipt branch, transfer endpoint or clinical session branch. One original posting per clinic and receipt or usage, and one per clinic, transfer and direction. Enforce uniqueness in the database and handle retries without another movement. Receipt of a transfer must match a prior shipment.
3. **Post atomically.** Only a validated posting operation may set both posting fields. Reject empty transactions, unavailable quantities and inconsistent sources. Preserve all posted rows and lines. No edits or deletion after posting. Block posting in the service and database while lines and balance rules are unavailable.
4. **Reverse by compensation.** A separately authorized `reversal` references exactly one posted original in the same clinic and branch. No other source links, self-reference, reversal chains or repeated reversal. Record a reason in the signed audit, mirror the original quantities with opposite signs, and apply the same balance checks. Preserve the original.
5. **Authorize and audit.** Default deny. Separate branch permissions for view, create, update, post and reverse. Validate every read, search, choice and write against the active clinic and allowed branches. Preserve patient visibility for clinical links. Limit each transfer leg to its branch. Validate form input, lock affected records, and commit every change with its signed audit. No automatic grants.
6. **Deliver after approval.** Add the migration, enum, model, factory, opt-in demo seeder, policy, permissions, requests, service, controller, routes and React list/form. Include search, sorting, filters, pagination, English, Dari, Pashto, RTL, validation, loading, empty and denied states. Test SQLite in memory, migration rollback, tenant and branch isolation, duplicate numbers, link integrity, audit rollback, draft changes, protected history and blocked actions.

## PostgreSQL and sequencing decision

The eleven columns identify a movement but contain no item, location, lot or quantity. Those are defined on table 164. A successful header insert or an isolated mock balance test cannot establish that two real issues cannot overdraw inventory.

**Approved sequence.** Build the header and protected draft workflow first. Keep 163 open and authorize 164 separately before closing 163. Once real lines are available, integrate posting and reversal, with source-specific operations still blocked wherever their prerequisites are missing.

For each posting, aggregate signed line quantities by clinic, location, item and optional lot. Serialize all writers for the same keys in a consistent order, including a key with no previous movements. Recheck committed quantities after taking locks. Reject any negative result. Commit header, lines, source state and audit as one unit. Include reversal and retry paths.

The rule test requires a fresh approved, password-protected, loopback-only disposable PostgreSQL cluster using synthetic data, with teardown after testing. No development or production database. The [table 143 precedent](journal-entry-lines-143-step1-inspection-2026-12-27.md#L205) used synthetic parents because some migrations require SQLite. The [session](../../database/migrations/treatment/2026_12_20_120000_create_treatment_sessions_table.php#L23) and [procedure](../../database/migrations/treatment/2026_12_20_130000_create_session_procedures_table.php#L26) migrations have that limitation. Use the real stock header, lines and posting logic for the rule test.

Start with five posted units. Have two independent connections attempt to issue four units each against the same stock at the same time. Verify one commits, the other is rejected after rechecking availability, exactly one unit remains and the failed issue leaves no posted movement or successful audit. Check retry safety and both lot-tracked and untracked stock. **Keep 163 open until this test passes on an approved disposable PostgreSQL database and the owner accepts the build.**

## Protected draft build · 29 December 2026

The [migration](../../database/migrations/inventory/2026_12_29_220000_create_stock_transactions_table.php) creates the eleven columns and seven foreign keys, including five tenant pairs. It enforces unique numbers within a clinic, compatible source links, one original per source or transfer leg, one reversal per original, and paired posting fields. Guards allow only manual adjustment drafts. They prohibit deletion, changes to identity, posting and source-generated entries. SQLite guards also reject replacement of conflicting rows.

The [model](../../app/Models/Inventory/StockTransaction.php), type enum, branch factory and [opt-in seeder](../../database/seeders/Inventory/StockTransactionSeeder.php) support drafts. The seeder is limited to active demo branches in local and testing environments. The [policy](../../app/Policies/StockTransactionPolicy.php), [routes](../../routes/stock-transactions.php) and [service](../../app/Services/Inventory/StockTransactions.php) require active clinic and branch access and separate action permissions. A draft can be created or renumbered. A repeated save of an unchanged number creates no additional audit event. Actual changes and signed field history commit together.

The [React page](../../resources/js/pages/clinic/stock-transactions/index.tsx) opens through the branch sidebar when authorized. It includes number search, status filtering, sorting, pagination, draft forms, validation, loading, empty and access-denied states. Post and Reverse are unavailable. No action changes stock.

The review covered the shared permission catalog, route registration, access-denied handling, branch navigation, translation catalogs and new files. No persistent migration, seeding, permission synchronization, grants, commit or push occurred. The existing clinic administrator wildcard in the [role matrix](../../config/role-permission-matrix.php#L28) would include the new permissions if applied.

## Verification · 29 December 2026

- The ten related backend suites passed in two final runs, 73 tests with 1,731 assertions plus 15 purchase-order item tests with 325 assertions. This totals 88 tests and 2,056 assertions, including the seven focused tests below. An intermediate run loaded a changing permission catalog. The permission errors cleared in a fresh process. A separate table 159 migration appeared during this work, so the [existing purchase-order fixture](../../tests/Feature/PurchaseOrderItemTest.php#L189) now creates a connection-local temporary SQLite table to simulate legacy references without colliding with the real schema. Its archive and restore assertions are unchanged.
- [Stock transaction tests](../../tests/Feature/StockTransactionTest.php) passed on in-memory SQLite, 7 tests and 241 assertions. Coverage includes rollback and reapplication, foreign key structure, repeatable demo seeding, signed create and update history, audit failure rollback, normalized number collisions, links, unauthorized branches and clinics, blocked posting, deletion and replacement, and list behavior.
- All 29 Vitest tests across [stock transactions](../../tests/frontend/stock-transactions.test.tsx), transfers, goods receipts and treatment material usage passed. TypeScript, Pint and PHPStan passed. Both translation catalogs contained all 38 scanned workflow and validation keys.
- All 36 headless Edge cases passed at 375 and 1280 pixels in English, Dari and Pashto using the application components, CSS and translations. Synthetic props and intercepted submissions covered create and edit forms, loading, validation, RTL, long numbers, read-only and empty lists, access denial and a simulated posted row. No live authenticated browser deployment was tested.

**At the end of the draft build on 29 December**, posting, compensation and concurrent issue testing still required the line table. The linked posting verification below records the subsequent results.

## Reinspection · 30 December 2026

The 29 December approval still covers all eleven column definitions and protected manual adjustment drafts. All six parent sign-offs were rechecked. The legacy source, migrations, SQL and both legacy SQLite schemas yielded no stock transaction or stock adjustment table and no fields to map.

The migration, model, enum, factory, demo seeder, branch policy, permissions, request, service, routes, controller, React page and tests remain present. The migration enforces five tenant foreign keys, a clinic-unique transaction number and seven foreign key indexes. The service and database continue to block posting, source movements and reversal. No header rebuild or schema change is proposed.

The [receipt item implementation](goods-receipt-items-159-step1-inspection-2026-12-29.md) now exists. Read-only inspection confirmed that the development SQLite database contains goods_receipts and goods_receipt_items. It still lacks stock_transfers, stock_transfer_items, treatment_material_usages, stock_transactions and stock_transaction_lines. No stock transaction permissions are installed there. This review changed no application code, database or grants.

- In-memory SQLite passed all 70 tests with 1,625 assertions across stock transactions, goods receipts, receipt items, transfers, treatment usage, purchase order items, the permission catalog and administrator defaults.
- All 34 frontend tests passed across five suites. All 36 isolated Edge cases passed at 375 and 1280 pixels in English, Dari and Pashto with synthetic data and intercepted submissions. The Dari and Pashto catalogs each contained the 38 scanned keys. Pint passed.
- At reinspection, line quantities were still missing. The owner subsequently approved table 164 so the concurrent issue test could run against actual stock lines.

## Linked posting and verification · 30 December 2026

The owner approved table 164 as recommended. The existing header now posts protected adjustment lines, receives goods, deducts treatment materials and creates compensating transactions through the respective authorized actions. Transfer posting remains blocked until table 161 supplies transfer items.

**PostgreSQL verification passed.** The [table 164 evidence](stock-transaction-lines-164-step1-inspection-2026-12-30.md#disposable-postgresql-verification) records 45 assertions, independent lock observations, tracked and untracked issues and cleanup of the disposable cluster. Both competing issues requested four units from five. One posted, one failed for insufficient stock and one unit remained. No second deduction or success audit occurred on retry. SQLite covered the source workflows. The header passed 36 browser cases using synthetic data, including post and reversal confirmation in English, Dari and Pashto at both viewport widths.

The concurrency requirement for table 163 was met before sign-off. No persistent rollout or grants occurred.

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
- 19 Delete / restore is N/A because the approved lifecycle forbids both actions.
- [x] 20 Localization
- 21 Exports is N/A because the approved workflow excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Owner sign-off · 30 December 2026

The owner wrote “accept build” in response to the joint acceptance request for tables 163 and 164. This closes table 163 after the disposable PostgreSQL concurrency test passed for both lot-tracked and untracked stock. Transfer posting remains blocked until table 161 supplies transfer lines.
