# Table 162 · treatment_material_usages

R2.4 · S08 Purchasing, goods receipt and stock operations · 29 December 2026

**Accepted and closed on 29 December 2026.** All 22 applicable checkpoints are complete. Checkpoints 19 and 21 are N/A for the reasons recorded below.

The owner approved the eleven columns, protected draft workflow and isolated verification on 29 December 2026 with “Accept and close table 155, and approve table 162 as recommended”.

## Inspection before implementation

At inspection the new app had no dedicated migration, model, route, controller, request, policy, permissions, service, factory, seeder, React page or tests for treatment material usage. No stock_transactions implementation was found.

Searches of source, SQL, migrations and documentation under `D:\dental\dentalMIS` and read-only inspection of database/database.sqlite (11 tables) and database/p03_dev.sqlite (47 tables) found no corresponding material usage or consumption table. There are no matching legacy fields to list.

Development SQLite contains clinics, inventory_items, treatment_sessions, session_procedures and stock_locations. The last three are empty. It lacks inventory_lots, inventory_lot_locations, treatment_material_usages and stock_transactions. No material usage permissions were installed. A later deployment requires the lot migration before table 162.

## Dependency evidence

| Parent | Recorded decision |
| --- | --- |
| clinics | [Owner sign-off on 5 December](../../P05-module-review.md#L345) |
| inventory_items | [Closed on 24 December](inventory-items-123-step1-inspection-2026-12-24.md#L86) |
| inventory_lots | [Closed on 29 December](inventory-lots-155-step1-inspection-2026-12-29.md#L100) |
| session_procedures | [Closed on 20 December, SQLite scope](session-procedures-079-step1-inspection-2026-12-20.md#L207) |
| stock_locations | [Owner sign-off on 24 December](stock-locations-125-step1-inspection-2026-12-24.md#L29) |
| treatment_sessions | [Closed on 20 December, SQLite scope](treatment-sessions-078-step1-inspection-2026-12-20.md#L236) |

The [lot review](inventory-lots-155-step1-inspection-2026-12-29.md#L63) records earlier SQLite, React and browser results. No tests were rerun in this inspection. The clinical parent migrations are SQLite-only under their recorded waivers.

## Approved additive schema

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id from authenticated context |
| session_id | BIGINT | Yes | (clinic_id, session_id) references treatment_sessions |
| procedure_id | BIGINT | No | (clinic_id, session_id, procedure_id) references session_procedures(clinic_id, session_id, id) |
| item_id | BIGINT | Yes | (clinic_id, item_id) references inventory_items |
| lot_id | BIGINT | No | (clinic_id, lot_id) references inventory_lots. Require the selected item and assigned location |
| stock_location_id | BIGINT | Yes | (clinic_id, stock_location_id) references stock_locations. Must belong to the session branch |
| quantity_base | NUMERIC(18,4) | Yes | Positive, at most four decimals and within the base unit precision |
| unit_cost_snapshot | NUMERIC(19,4) | Yes | Nonnegative cost per base unit, up to four decimals |
| posted_at | TIMESTAMPTZ | No | Null for drafts, set in UTC on posting and retained on reversal |
| status | VARCHAR(40) | Yes | Default draft. CHECK and PHP enum for draft, posted, reversed |

Use restrictive foreign keys, individual indexes on all six foreign key columns and UNIQUE (clinic_id, id) for future child references. The [procedure schema](../../database/migrations/treatment/2026_12_20_130000_create_session_procedures_table.php#L69) already has the required three-column unique key. Enforce location branch and lot-item consistency in both the service and database. Do not add deleted_at or a stock transaction ID to this table.

## Approved rules

1. Require active clinic and branch membership, existing [clinical patient visibility](../../app/Services/TreatmentPlans/TreatmentSessionService.php#L47), session view and explicit usage view plus the relevant action permission. Check [procedure access](../../app/Services/TreatmentPlans/SessionProcedureService.php#L54) for linked procedures. Keep clinical notes out of inventory responses and audits.
2. Allow draft creation and editing on in-progress or completed unsigned sessions for an editable patient. An optional procedure must be performed or signed in that session. Keep session and clinic fixed. Allow corrections to the other usage details with full revalidation and signed audit history. Preserve read-only history when the session is signed or cancelled or a linked procedure is entered in error. Do not change clinical signing or cancellation rules.
3. Use an active, unarchived item and location in the session branch. Require a lot exactly when the item tracks lots. Reuse [InventoryLots::requireUsable](../../app/Services/Inventory/InventoryLots.php#L173) inside the transaction for lot access, assignment, receipt and expiry checks using branch-local dates. Protect the referenced item's base unit against changes. An assignment alone does not establish available stock.
4. Keep the requested eleven columns. Use the session branch currency for inventory costs, independent of procedure billing. Record the currency code, minor units and base unit in the signed creation audit for historical interpretation. Reject silent currency changes. Use exact decimal multiplication and round each usage total half up to that currency's minor units. Reject values SQLite cannot represent accurately.
5. No draft deletion, soft deletion, hard deletion, restore or manual status changes. Retain protected history. Exports are outside this workflow. Do not convert a draft into evidence of consumption before stock posting exists.

| Action | Transition | Approved availability |
| --- | --- | --- |
| Create draft | New → draft | Table 162, no stock change |
| Edit draft | draft → draft | Table 162, no stock change |
| Post | draft → posted | Block at 162. Later require authorized stock checks, one uniquely linked posted deduction per clinic and usage, and an atomic audit and timestamp |
| Reverse | posted → reversed | Block at 162. Later require separate authorization, a reason and one compensating movement. Retain the original deduction and timestamp |

Reject all other transitions. Reversed is terminal. At 162 keep Post and Reverse visibly unavailable with an explanation and reject attempts in the service and database. The later ledger must enforce source uniqueness and retry safety. Table existence alone must not enable the actions.

## Implementation and review · 29 December 2026

The [additive migration](../../database/migrations/inventory/2026_12_29_210000_create_treatment_material_usages_table.php) creates the eleven approved columns and guards writes, deletion and base unit changes. The model, status enum, factory and opt-in local or testing demo seeder accompany it. The lot rollback test now removes the dependent usage table first and reapplies it last.

The [routes](../../routes/treatment-material-usages.php) and [policy](../../app/Policies/TreatmentMaterialUsagePolicy.php) use five catalog permissions. The [service](../../app/Services/Inventory/TreatmentMaterialUsages.php) checks patient, branch, lot and procedure visibility and saves a validated draft and [signed audit changes](../../app/Services/Inventory/MaterialUsageAudit.php) in one transaction. Each form sends the currency shown to the user as a precondition. A branch currency change during entry rejects the save. Historical totals use verified currency and precision from the creation audit.

The [React workflow](../../resources/js/pages/clinic/treatment-material-usages/index.tsx) opens from an authorized treatment session. It includes a list, search, sorting, status filtering, pagination, create and edit forms, and localized validation, loading, empty and denied states. Post and Reverse remain disabled for authorized users. The service and database reject stock transitions. No stock movement is created.

The review covered the shared session link, access checks, navigation, permissions, inventory item protection, translations and the new table files. No persistent migration, seeding, permission sync or grants were performed. PostgreSQL remains unverified because the clinical parent migrations are SQLite-only. Table 163 remains separate.

## Verification · 29 December 2026

- The final in-memory SQLite run passed all 89 tests with 2,249 assertions across ten suites covering material usage, lots, items, locations, treatment sessions, procedures, permissions and administrator defaults. This includes the corrected cross-branch database fixture and rejection of stale currency submissions.
- TypeScript passed without emitting files. Pint passed for the new PHP files and two touched feature tests. PHPStan reported zero errors for the eleven new production PHP files.
- [Backend coverage](../../tests/Feature/TreatmentMaterialUsageTest.php) includes migration rollback and reapplication, foreign key integrity, repeatable demo seeding, audit failure rollback, clinic and patient isolation, branch and procedure access, lot assignment and dates, quantity precision, AFN, JPY and KWD rounding, protected history and rejected state changes.
- All 44 Vitest tests passed across [material usage](../../tests/frontend/treatment-material-usages.test.tsx), treatment sessions, inventory items and inventory lots. Both Dari and Pashto catalogs contain all 66 scanned workflow and shared validation keys.
- All 36 headless Edge cases passed at 375 and 1280 pixels across English, Dari and Pashto. The checks used the actual components, styles and translations with synthetic props and intercepted Inertia submissions. They covered draft entry and editing, validation, loading, empty results, signed sessions, posted and reversed examples, access denial, RTL layout and numeric direction. These were isolated browser checks without a live signed-in deployment.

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
- 19 Delete / restore is N/A because the protected lifecycle forbids both actions. Database tests cover deletion attempts.
- [x] 20 Localization
- 21 Exports is N/A because the approved workflow excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

## Owner sign-off · 29 December 2026

The owner wrote “Accept build and close table 162.” This closes the protected draft workflow within the verified SQLite, React and browser scope. Deployment and PostgreSQL verification remain separate. Posting and reversal remain disabled pending the stock ledger. Table 163 had not been started at closure.

## Reinspection · 30 December 2026

The eleven approved definitions, six dependency sign-offs and 22 accepted checkpoints remain unchanged. The migration, enum, model, factory, seeder, policy, permissions, request, controller, routes, service, signed audit and session-linked React workflow are present. The legacy source and both SQLite schemas yielded no matching material usage table or fields. The development database inspected had no usage table or installed usage permissions.

The [stock transaction header](../../database/migrations/inventory/2026_12_29_220000_create_stock_transactions_table.php#L42) now has a tenant foreign key and a unique key on (clinic_id, treatment_usage_id). Its guards only permit adjustment drafts. Post and Reverse stay blocked until there are actual stock lines, transactional balance checks and verified posting and compensation. No stock was deducted. The [ledger review](stock-transactions-163-step1-inspection-2026-12-29.md) tracks that separate work.

The [room archive test](../../tests/Feature/ClinicRoomAccessTest.php#L234) previously replaced the session table with a stand-in that lacked the keys required by material usage. It now renames the protected table inside the isolated SQLite test, keeps its dependencies intact and verifies foreign key integrity after exercising the substitute schema. The change affects only the test and this record. No application, persistent database or permission changes were made.

The four backend suites for material usage, stock transactions, session access and room access passed 39 tests with 1,134 assertions. Five frontend suites passed 51 tests. All 36 isolated Edge cases passed at 375 and 1280 pixels in English, Dari and Pashto with synthetic data and intercepted submissions. The Dari and Pashto catalogs contained all 66 scanned keys. Pint passed.

PHPStan passed with zero errors on all eleven table 162 PHP files in single-process mode after the parallel worker timed out.
