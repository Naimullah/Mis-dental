# Table 169 · stock_balances

R2.4 · S08 Purchasing, goods receipt & stock operations · Working day 305 · 30 December 2026

**Closed on 30 December 2026.** The project owner accepted the build and closed table 169.

The owner approved implementation on 30 December 2026 with “Approve table 169 as recommended”.

## Findings

- No stock balance table, migration, model, dedicated writer, route, API or page was found in the new app. Read-only inspection of development SQLite found no equivalent stored total. Goods receipt quantities are individual movements, reorder quantities are thresholds and inventory_lot_locations records assignments only.
- [StockPosting](../../app/Services/Inventory/StockPosting.php#L184) already checks availability from posted ledger lines under item locks. Its [balances method](../../app/Services/Inventory/StockPosting.php#L207) also supplies the existing [transaction line screen](../../app/Http/Controllers/Clinic/Management/StockTransactionLineController.php#L67). Preserve that behavior. The proposed table stores a derived total and has no direct user interface.
- The legacy project at D:\dental\dentalMIS had no matching table or field in the searched source, migrations, reference files, two SQLite databases or four SQLite backups. The inventory translation file is empty. The locally configured legacy PostgreSQL server refused the read-only metadata connection. No legacy field list or opening balance import can be verified.
- The three required tables are present in development SQLite. The movement source is implemented and accepted in code, but this database lacks treatment_material_usages, stock_transactions and stock_transaction_lines. A future rollout needs migrations 162, 163 and 164, including the stock posting integration, before rebuilding balances. Missing ledger tables must never be treated as zero stock.

## Dependency evidence

| Dependency | Recorded owner decision |
| --- | --- |
| [stock_locations #125](stock-locations-125-step1-inspection-2026-12-24.md) | Signed off 24 December 2026 |
| [inventory_items #123](inventory-items-123-step1-inspection-2026-12-24.md) | Closed 24 December 2026 |
| [inventory_lots #155](inventory-lots-155-step1-inspection-2026-12-29.md) | Closed 29 December 2026 |
| [clinics](../../P05-module-review.md#L345) | Signed off 5 December 2026 |
| [Stock transactions #163](stock-transactions-163-step1-inspection-2026-12-29.md) and [lines #164](stock-transaction-lines-164-step1-inspection-2026-12-30.md) | Closed 30 December 2026. Transfer posting still depends on transfer lines from #161. |

## Approved additive changes

Keep exactly the six requested columns. No surrogate ID, user-editable fields or soft deletion.

| Column | Type | Rule |
| --- | --- | --- |
| clinic_id | BIGINT | Required, references clinics.id |
| stock_location_id | BIGINT | Required, same-clinic stock_locations.id |
| item_id | BIGINT | Required, same-clinic inventory_items.id |
| lot_id | BIGINT | Nullable, same-clinic inventory_lots.id for the correct item and location |
| quantity_base | NUMERIC(18,4) | Required, nonnegative, within range and consistent with base unit precision |
| updated_at | TIMESTAMPTZ | Required UTC time of the last balance change, with a SQLite-compatible representation |

1. Use restrictive foreign keys including clinic_id for location, item and lot. Validate lot tracking, lot ownership and the location assignment. Keep two partial unique indexes. One covers clinic, location and item where lot_id is null. The other adds lot_id where it is present. This prevents duplicate untracked balances on SQLite and PostgreSQL.
2. Add a read-only model, factory, opt-in local/test seeder and a single transactional balance service. Demo balances must come from posted demo movements. No manual balance inputs or direct create, update, delete, restore, export, page or API.
3. Refresh affected keys inside the existing posting transaction after the header is posted. Reuse its ordered item locks. Sum signed quantity_delta_base values from matching clinic, branch and location with posted_at set. Count original and compensating entries once each. Ignore drafts and avoid counting receipt or usage documents separately. Leave transfer posting unchanged.
4. Rebuild from the ledger per clinic with the same locking and decimal arithmetic. Insert missing balances, repair drift and retain zero balances. Unchanged totals keep their timestamps. Reject invalid totals and roll back on failure. Preserve posted history and the existing signed posting audit. Audit rebuild corrections within the same transaction.
5. Verify in-memory SQLite migration, tenant and lot integrity, null-lot uniqueness, fractional quantities, draft exclusion, repeated posting, reversal, rollback, rebuild equivalence and absence of direct HTTP or UI access. Review the diff and submit evidence for owner acceptance. Persistent deployment and table 170 are outside this approval.

## Implementation and verification · 30 December 2026

- [Migration](../../database/migrations/inventory/2026_12_30_180000_create_stock_balances_table.php) creates the six columns, tenant foreign keys, lot assignment reference and separate unique indexes for tracked and untracked stock. It checks base unit precision and protects row identity. Empty rollback is supported. Deletion, replacement and populated rollback are blocked.
- [StockBalances](../../app/Services/Inventory/StockBalances.php) is the sole application writer. [StockPosting](../../app/Services/Inventory/StockPosting.php) refreshes affected keys after saving the posted header, under the same item locks and transaction. The existing screen and overdraft check still read the ledger. [Lot edits](../../app/Services/Inventory/InventoryLots.php) reject removal of referenced assignments with a validation message.
- The [read-only model](../../app/Models/Inventory/StockBalance.php) and [factory](../../database/factories/Inventory/StockBalanceFactory.php) support reads and expected snapshots. The opt-in [local/test seeder](../../database/seeders/Inventory/StockBalanceSeeder.php) rebuilds only DEMO-KABUL and DEMO-HERAT from their ledgers. No direct route, controller, API, page, new user permission or role grant was added.
- For an authorized deployment, install the ledger and posting integration before this migration. Then call `app(StockBalances::class)->rebuild($clinicId)` for each clinic with existing movements. It returns the number of rows repaired. Missing ledger tables stop the rebuild. Unchanged balances preserve timestamps. Rebuild repairs have signed before and after quantities. Validate historical lot assignments before rollout because each tracked balance requires its location assignment.

| Check | Result |
| --- | --- |
| [StockBalanceTest](../../tests/Feature/StockBalanceTest.php) on in-memory SQLite | 9 tests passed, 137 assertions |
| StockTransactionTest, StockTransactionLineTest, GoodsReceiptItemTest, TreatmentMaterialUsageTest and InventoryLotTest | 42 tests passed, 1,155 assertions |
| Static verification | Focused PHPStan and Pint passed. Reviewed the changed files and checked for whitespace errors and conflict markers. |
| Exposure | Route enumeration and source search found no direct stock balance page or API. |

The tests covered fractional deltas, draft exclusion, duplicate posts and reversals, lot separation, cross-clinic rejection, overdraft protection despite a corrupted balance, zero retention, migration rollback, missing ledger refusal, rebuilding pre-existing movements and recovery after drift. Forced failures rolled back both posting and rebuild changes. Receipt and treatment usage tests verified quantities after retries and reversals.

**Separate migration finding.** An in-progress supplier payments migration appeared during verification. A missing closing parenthesis in its journal condition prevented SQLite setup. One parenthesis was added to let the full migration chain run. The separate supplier payment suite initially passed 8 of 9 tests. Its pagination fixture expected PAY-73 after SP-prefixed numbers in ascending order. This is outside the stock balance test counts.

## Owner sign-off · 30 December 2026

The project owner wrote “Accept build and close table 169” in chat after receiving the verification results. Acceptance covers the SQLite build and the checks recorded above. PostgreSQL execution and concurrency for stock balances remain unverified. The separate supplier payment test finding remains outside this sign-off.

No persistent database migration, seeding, permission changes or commit were performed. Work stopped before table 170.

## Micro-checkpoints

The owner accepted all 15 applicable checkpoints. The other nine are N/A for the reasons recorded below.

- [x] 01 Inspect
- [x] 02 Approve schema
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP · Verified absence of direct routes
- 11 Listing · N/A because there is no direct balance listing.
- 12 Search · N/A because there is no direct balance listing.
- 13 Sorting · N/A because there is no direct balance listing.
- 14 Filtering · N/A because there is no direct balance listing.
- 15 Pagination · N/A because there is no direct balance listing.
- 16 React UI · N/A because the service has no direct screen.
- [x] 17 Create · Service inserts only
- [x] 18 Update · Service updates only
- 19 Delete / restore · N/A because protected balances are corrected through the ledger and rebuild service.
- 20 Localization · N/A because no user interface or new labels were added.
- 21 Exports · N/A because no export is in scope.
- [x] 22 Automated tests
- [x] 23 Acceptance tests · Owner accepted the reported SQLite results
- [x] 24 Close

Signed off by the project owner on 30 December 2026.
