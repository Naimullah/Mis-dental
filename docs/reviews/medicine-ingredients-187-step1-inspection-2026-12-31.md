# 187 medicine_ingredients | SQLite implementation review | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · S · Working day 346 · Association

**Accepted and closed on SQLite · 31 December 2026.** The owner authorized implementation with “complete it” and signed off with “Accept and close 187 on SQLite”.

## Inspection before implementation

The new application has no dedicated link migration, model, factory, seeder, policy, grant, request, write service, route or React workflow. The development SQLite file contains 208 application tables and views. Read-only inspection found no medicine–ingredient mapping or equivalent ID fields. The parent migrations are in source but neither parent table is present in that file. Replay 185, 186 and 187 in order on in-memory SQLite. No persistent migration or role change is proposed.

The generic medicine name, prescription snapshot, patient medication name and reported allergy substance are independent text values. They do not identify authoritative ingredient pairs. Do not infer or backfill associations from them.

**Legacy fields to map — none found.** Searched accessible source, migrations, SQL, routes, frontend and documentation under `D:\dental\dentalMIS`. Read-only table and column inspection covered `database/database.sqlite` (10 application tables), `database/p03_dev.sqlite` (46) and four adjacent backup schemas (46 each). No matching association table or equivalent field was found. The separate v5 design catalog also had no matching definition. External databases were not inspected.

## Parent sign-off and integration

| Parent | Written acceptance | Existing behavior |
|---|---|---|
| [185 medicines](medicines-185-step1-inspection-2026-12-31.md#L5) | Closed on SQLite, 31 December 2026 | [Archive check](../../app/Services/Medicines/MedicineCatalog.php#L81) counts every matching medicine_id. |
| [186 ingredients](ingredients-186-step1-inspection-2026-12-31.md#L5) | Closed on SQLite, 31 December 2026 | [Archive check](../../app/Services/Ingredients/IngredientCatalog.php#L93) counts every matching ingredient_id. |

Both parents are signed off. The [medicine test](../../tests/Feature/MedicineTest.php#L100) and [ingredient test](../../tests/Feature/IngredientTest.php#L114) create placeholder tables under the proposed name. Those fixtures would collide with a real migration. Replace them with real association cases and preserve coverage of unavailable or malformed schemas. The [dentist specialties migration](../../database/migrations/staff/2026_12_23_130000_create_dentist_specialties_table.php#L23) provides a local precedent for a composite key and logical removal.

## Implemented schema

| Column | Type | Required | Rule |
|---|---|---|---|
| medicine_id | BIGINT | Yes | FK medicines.id, first part of the primary key |
| ingredient_id | BIGINT | Yes | FK ingredients.id, second part of the primary key |
| deleted_at | TIMESTAMPTZ | No | Proposed lifecycle addition. UTC DATETIME on SQLite. Null means a current link. |

## Approved recommendations

1. Approve the two required IDs plus nullable `deleted_at` for three columns. Use primary key `(medicine_id, ingredient_id)`, reverse lookup index `(ingredient_id, deleted_at, medicine_id)`, restricted parent deletion and immutable keys. Block physical deletion and replacement in place. Use explicit scopes and both keys for every mutation. Add a migration, model, factory and synthetic local/testing seed data only.
2. Approve the actions below. Check the exact source and destination pairs inside the transaction. Require an active, unarchived medicine and an unarchived ingredient for new and restored links. Allow removal when a medicine is inactive. Reject duplicate, stale, missing and invalid transitions. Never silently restore a previously removed destination.
3. Change the two parent archive checks to count current links only. Keep their other protection rules and fail closed on an unexpected link schema. An inactive medicine retains its current composition but is hidden from clinic lookup. Parent restoration never restores removed pairs.
4. Require platform view plus explicit create, update, remove or restore grants as applicable. Require parent catalog visibility. Staff and Clinical access is read-only through effective branch membership and explicit association and parent view grants. Exclude wildcard grants. Validate requests, use transactions and sign each action using [AuditTrail](../../app/Services/Audit/AuditTrail.php#L14) with both IDs. Record both sides of a correction and roll back both on failure.
5. Provide a React list and form with search, sorting, current/removed filters, pagination, English, Dari and Pashto labels and RTL checks. Show loading, empty, validation and denied states. Preserve existing clinical history and manual safety review. No automatic allergy decisions, prescription changes or inferred links.
6. Test real parent integration, pair uniqueness, isolated mutations, role and branch denial, replacement rollback, removal, restoration, archive guards, audit integrity and UI states on disposable SQLite. Review results before final acceptance. Propose N/A for 21 because no export is requested.

| Named action | Effect | Required action grant |
|---|---|---|
| Link | Insert a new pair | Create |
| Replace ingredient | Logically remove the old pair and insert a new pair for the same medicine atomically | Update, remove and create |
| Remove | Set the current pair’s deletion time | Remove |
| Restore | Clear the deletion time only after fresh authorization and conflict checks | Restore |

## Baseline

## Implementation evidence

- The [migration](../../database/migrations/reference-data/2026_12_31_235200_create_medicine_ingredients_table.php) creates a composite primary key without a rowid, a reverse index and retention triggers. The [pivot](../../app/Models/Medicines/MedicineIngredient.php) exposes current and removed scopes. Both parent archive checks now require the expected link columns and count only current links.
- The [service](../../app/Services/Medicines/MedicineIngredientCatalog.php) checks the source pair and its audit revision. Replacing an ingredient retains the old pair and records two signed events in one transaction. Duplicate and previously removed destinations are rejected. Demo data links only matching synthetic records and skips previously removed pairs.
- The [policy](../../app/Policies/MedicineIngredientPolicy.php) and [routes](../../routes/medicine-ingredients.php) separate platform maintenance from read-only branch lookup. Each branch needs all three catalog view grants. Wildcards exclude all six association permissions.
- The [React workflow](../../resources/js/pages/medicine-ingredients/index.tsx) supports search, sorting, current and removed filters, pagination, confirmations and feedback. Platform editors receive the eligible parent choices when the page loads. Reload to pick up newly added parent choices.

## Verification on 31 December 2026

| Check | Result |
|---|---|
| In-memory SQLite | 87 tests passed with 1,904 assertions across 11 targeted suites. Includes the [eight association cases](../../tests/Feature/MedicineIngredientTest.php), both parents and permission, prescription and clinical regressions. |
| Frontend | 110 tests passed across 13 Vitest files including [six workflow cases](../../tests/frontend/medicine-ingredients.test.tsx). |
| Chrome | English, Dari and Pashto at 360 and 1280 px passed direction, overflow, pagination, link, replace, remove and restore checks. Used the application CSS with simulated Inertia and HTTP responses. |
| Static and source review | TypeScript passed without emitting files. Targeted PHPStan reported zero errors. Syntax passed for 21 PHP files. Both translation files parsed with each of 33 workflow labels present once. Scoped Git whitespace checks passed. |

The initial SQLite test found that reusing the limited read query generated an update referencing rowid. The service now clones the query for reads and checks that exactly one pair changed. The final regression results include this fix, the parent fixture correction, wildcard denial and rollback on a second audit failure.

Verification used disposable SQLite and synthetic data. No persistent migration, data import, permission sync or role grant was applied. No live browser session against a deployed server was tested. Clinical history and manual safety review are unchanged.

## Tracker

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
- N/A 21 Exports. No export was requested for this association.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Owner sign-off recorded on 31 December 2026 for SQLite. All 23 applicable checkpoints are complete. Exports are N/A as documented above. Work stopped before table 188.
