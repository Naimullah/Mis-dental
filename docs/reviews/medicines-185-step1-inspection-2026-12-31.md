# 185 medicines | Closed on SQLite | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · S · Working day 344 · Mutable

**Approved for implementation on SQLite.** On 31 December 2026 the owner wrote “Approve 185 as recommended”. All five recommendations are approved. On 31 December 2026 the owner wrote “Accept and close 185 on SQLite”. No earlier table requires sign-off. The planned child is `medicine_ingredients`.

## New application at inspection

Searches of migrations, SQL, models, services, policies, permissions, controllers, routes, seeders, factories, React pages and tests found no medicine catalog or equivalent generic-name and code registry. Read-only inspection of the 208 application tables and views in `database/database.sqlite` found no matching object. No medicine code list, ingredient mapping or protected seed codes were identified.

| Related data | What it holds | Treatment |
|---|---|---|
| [patient_medications.medication_name](../../database/migrations/patients/2026_12_16_040000_create_patient_medications_table.php#L26) | Medication history for an individual patient | Preserve authored text |
| [patient_allergies.substance_name](../../database/migrations/patients/2026_12_16_030000_create_patient_allergies_table.php#L26) | Reported substance, including potential non-medicine allergens | Preserve the report |
| [prescription_items.medicine_name_snapshot](../../database/migrations/prescriptions/2026_12_31_231000_create_prescription_items_table.php#L21) | Ordered medicine name frozen on issuance | Keep the snapshot independent of later catalog changes |
| inventory_items.sku and name | Clinic-specific stock identifiers and labels | Keep separate from shared reference data |

The item migration exists in source. The development file lacked that table at inspection. No patient values were read to infer catalog entries. These findings concern schema and application usage. Individual names may overlap.

## Legacy check

Searched accessible application, migration, SQL, route, frontend, reference and documentation sources under `D:\dental\dentalMIS`. Read-only table and column checks covered `database/database.sqlite` (10 application tables), `database/p03_dev.sqlite` (46) and four adjacent backup schemas (46 each). **Matching legacy table and fields — none found.** No medicine ID, generic name, drug or formulary field was identified. The legacy `database/seeders/RbacSeeder.php` line 166 defines a prescription-management permission. External databases were not inspected. No import or backfill is proposed.

## Approved schema

| Column | Type | Required | Proposed rule |
|---|---|---|---|
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| code | VARCHAR(40) | Yes | Trim and uppercase. Use letters A–Z, digits, dot, underscore and hyphen. Start with a letter or digit. Globally unique, immutable and reserved after deletion. |
| generic_name | VARCHAR(180) | Yes | Trimmed, nonblank Unicode text. Preserve spelling. Allow duplicate names under distinct codes. |
| is_active | BOOLEAN | Yes | Explicit true or false. Only active, undeleted entries appear in clinical lookups. |
| deleted_at | TIMESTAMPTZ | No | Proposed fifth column for SoftDeletes. Use UTC DATETIME on SQLite. Deleted entries must be inactive. |

## Approved decisions

1. Approve a shared catalog with the four requested columns and nullable lifecycle column above. Use an additive migration, SQLite checks, unique code index and listing index on deletion state, activity, name and ID. Include a model, factory and synthetic local/testing seeder. Do not populate production with invented medicines.
2. Follow the [medical condition policy](../../app/Policies/MedicalConditions/MedicalConditionPolicy.php), [routes](../../routes/medical-conditions.php) and [permission separation](../../app/Models/Permissions/Permission.php#L560). Require default-deny platform grants for view, create, update, delete and restore. Require view alongside writes. Allow Staff and Clinical users with effective branch membership and an explicit clinic view grant to search active entries. A clinic grant cannot change shared records.
3. Allow name corrections and activation or deactivation. Reject physical deletion. Permit soft deletion only after deactivation, authorization and dependency, retention and protected-code checks. Block deletion for linked entries, including future medicine ingredient references when present. Restore only with the separate grant, conflict and protection checks. Leave restored entries inactive until explicitly activated. Validate requests and audit each change in the write transaction.
4. Offer optional active-name lookup for prescription drafts and manual allergy review. Preserve free text and existing safety review requirements. Do not alter earlier schemas, infer ingredients, automatically clear warnings, translate medicine names or rewrite historical snapshots.
5. Provide English, Dari and Pashto React controls for listing, forms, search, sorting, status filtering and pagination. Cover validation, empty, loading, denied and RTL states. Test migration, uniqueness, authorization, audit rollback, inactive visibility, protected deletion, restore conflicts and historical stability on disposable SQLite. Review the diff and results before final acceptance. Propose N/A for checkpoint 21 because no export was requested.

## Baseline

Before implementation, **36 tests passed with 906 assertions** in five in-memory SQLite suites covering the permission catalog, prescription items, safety reviews, medication schema and allergy schema. These are dependency regression results only.

## Implementation evidence · 31 December 2026

**Accepted and closed on in-memory SQLite.** No persistent schema, grants or catalog data were changed.

- **03–05** · The [migration](../../database/migrations/reference-data/2026_12_31_235000_create_medicines_table.php) creates the five approved columns, a globally unique code, a listing index and guards against identity changes, replacement, physical deletion and invalid archive transitions. Rollback refuses populated catalogs. The [model](../../app/Models/Medicines/Medicine.php) uses SoftDeletes. A [factory](../../database/factories/Medicines/MedicineFactory.php) and [demo seeder](../../database/seeders/Reference/DemoMedicineSeeder.php) provide synthetic fixtures. The local/testing seeder uses an authorized platform owner and skips reserved codes.
- **06–10, 17–19** · The [request](../../app/Http/Requests/Medicines/MedicineRequest.php), [policy](../../app/Policies/MedicinePolicy.php), [catalog service](../../app/Services/Medicines/MedicineCatalog.php) and [routes](../../routes/medicines.php) separate platform writes from branch lookup. Platform access follows the configured owner or explicit role grants. The clinic grant requires effective branch membership. Wildcards exclude all six grants. Changes and signed audits share a transaction. Archive requires an inactive, unprotected entry. The service checks the future ingredient link when its table exists and refuses deletion on an unknown link schema. A disposable test table exercised this guard. [Protected codes](../../config/medicines.php) start empty. Restore rechecks permissions, protection and conflicts and keeps the medicine inactive.
- **11–16, 20** · The [catalog page](../../resources/js/pages/medicines/index.tsx) supports code and name searches, status filtering, ordering, ten-row pages and separate archive and restore confirmations. New entries default to inactive in the form. Clinic results contain only active, undeleted rows. The [optional lookup](../../resources/js/pages/clinic/prescriptions/medicine-lookup.tsx) copies a generic name into an editable prescription field and offers read-only reference during manual allergy review. Existing prescription snapshots, patient history and safety decisions remain independent. No automatic allergy or ingredient matching was added. All 42 checked UI and validation labels occur once in each Dari and Pashto catalog.
- **22–23** · Nine backend suites passed **71 tests with 1,616 assertions** on disposable SQLite, including [nine medicine tests](../../tests/Feature/MedicineTest.php). Coverage includes audit rollback, inactive restore, reserved and protected codes, dependency checks, access isolation, free text, snapshot preservation, Unicode search and pagination. Eleven frontend suites passed **98 tests**, including [six new tests](../../tests/frontend/medicines.test.tsx). TypeScript, targeted PHPStan, syntax checks on 20 PHP files and scoped Git whitespace checks passed. Tracked and untracked changes were reviewed.
- **Browser checks** · Chrome exercised the React screens with application CSS and fixture responses in English, Dari and Pashto at 360 and 1280 pixels. All six cases passed layout direction and bounds, pagination, creation, editing, archive, restore and editable prescription lookup. Live end-to-end testing, native-language review, PostgreSQL and deployment were outside this verification.
- **24** · Owner accepted the recorded evidence and closed 185 on SQLite. Stopped before table 186.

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
- N/A 21 Exports — no export requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The project owner accepted all 23 applicable checkpoints on 31 December 2026. Stopped before 186 ingredients.
