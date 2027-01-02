# 186 ingredients | Closed on SQLite | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · S · Working day 345 · Mutable

**Approved for implementation on SQLite.** On 31 December 2026 the owner wrote “Approve 186 as recommended”. All five recommendations are approved. On 31 December 2026 the owner wrote “Accept and close 186 on SQLite”. No earlier table requires sign-off. The planned child is `medicine_ingredients` (187).

## New application at inspection

Searches of migrations, models, services, routes, policies, configuration, seeders, factories, tests and React sources found no ingredient catalog or equivalent structured ingredient field. Read-only inspection of the 208 application tables and views in the development SQLite database found no ingredient object. The [medicine service](../../app/Services/Medicines/MedicineCatalog.php#L81) anticipates a future link. The [medicine test](../../tests/Feature/MedicineTest.php#L100) creates a disposable table containing only `medicine_id`. Neither supplies ingredient records.

| Existing field | Meaning |
|---|---|
| [medicines.generic_name](../../database/migrations/reference-data/2026_12_31_235000_create_medicines_table.php#L20) | Medicine display name. No individual component identities or links. |
| [patient_allergies.substance_name](../../database/migrations/patients/2026_12_16_030000_create_patient_allergies_table.php#L26) | Reported substance for one patient, potentially a non-medicine allergen. |
| [patient_medications.medication_name](../../database/migrations/patients/2026_12_16_040000_create_patient_medications_table.php#L26) | Patient medication history. |
| [prescription_items.medicine_name_snapshot](../../database/migrations/prescriptions/2026_12_31_231000_create_prescription_items_table.php#L21) | Clinician-authored prescription text. |

Names may overlap. The schema provides no authoritative mapping from those strings to ingredients. The medicine and prescription item migrations exist in source but their tables were absent from the persistent development file. No patient values were read or inferred.

## Legacy check

Searched accessible source, migrations, SQL, documentation and frontend files under `D:\dental\dentalMIS`. Read-only table and column inspection covered `database/database.sqlite` (10 application tables), `database/p03_dev.sqlite` (46) and four adjacent backup schemas (46 each). **Matching legacy table and fields — none found.** No ingredient, active substance, compound name or equivalent catalog was identified. The separate v5 design catalog lists the allergy substance field at line 1013. External databases were not inspected. No import or backfill is proposed.

## Approved schema

| Column | Type | Required | Proposed rule |
|---|---|---|---|
| id | BIGINT identity | Yes | Stable primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| name | VARCHAR(180) | Yes | Trimmed, nonblank Unicode display name. Normalize with [SafeText](../../app/Support/SafeText.php), reject controls and enforce length. |
| deleted_at | TIMESTAMPTZ | No | Proposed lifecycle addition for SoftDeletes. UTC DATETIME on SQLite. Null means available to clinics. |

## Approved decisions

1. Approve the two requested fields plus nullable `deleted_at` for **three columns**. “Active ingredient” describes the catalog content. Use archive and restore for availability, without a separate status, code, clinic key or translation column. Add an SQLite migration, model, factory, synthetic local/testing seeder and listing index on deletion state, name and ID.
2. Reserve names across current and archived entries with a unique SQLite NOCASE index. A local in-memory check confirmed ASCII case variants compare equal while accented case variants can differ. Preserve original spelling, including Dari and Pashto. Avoid automatically merging synonyms or inferring equivalence. Allow spelling corrections while retaining IDs. A different substance needs its own entry.
3. Follow the [medicine routes](../../routes/medicines.php) and [policy](../../app/Policies/MedicinePolicy.php) for shared reference data. Require platform view plus action grants for create, update, archive and restore. Require effective branch membership and explicit clinic ingredient-view permission for Staff and Clinical read-only search. Deny by default. Validate requests and record signed audit events in the same transaction as each change.
4. Reject physical deletion. Block archive for protected IDs, retention restrictions or future `medicine_ingredients.ingredient_id` references. Refuse archive if the link table exists but cannot be checked. No protected ingredient IDs were found. Require separate restore authorization, archived state, protection checks and name conflict validation. Preserve earlier clinical text. No automatic allergy decisions or work on table 187.
5. Provide React forms, search, ordering, archive filters, pagination, validation, loading, empty and denied states with English, Dari and Pashto labels. Test RTL, creation and updates, duplicate names, Unicode, isolation, archive, restore, future dependency checks and audit rollback on disposable SQLite. Propose N/A for checkpoint 21 because no export was requested. Review the diff and results before final acceptance.

## Baseline

**45 tests passed with 1,078 assertions** on in-memory SQLite before implementation. Six existing suites covered medicines, permissions, prescription items, prescription safety reviews, medication schema and allergy schema. These results establish the baseline only. No ingredient migration or workflow was run.

## Implementation evidence · 31 December 2026

**Accepted and closed on in-memory SQLite.** No persistent database, role grant or catalog data changed.

- **03–05** · The [migration](../../database/migrations/reference-data/2026_12_31_235100_create_ingredients_table.php) creates the three approved columns, a unique NOCASE name and a listing index. It blocks replacement, hard deletion, ID changes and renaming during archive or restore. Rollback refuses a populated catalog. The [model](../../app/Models/Ingredients/Ingredient.php) uses SoftDeletes. The [factory](../../database/factories/Ingredients/IngredientFactory.php) and [local/testing seeder](../../database/seeders/Reference/DemoIngredientSeeder.php) create synthetic entries. The seeder needs an authorized platform owner and skips existing or archived names.
- **06–10, 17–19** · The [request](../../app/Http/Requests/Ingredients/IngredientRequest.php), [policy](../../app/Policies/IngredientPolicy.php), [routes](../../routes/ingredients.php) and [catalog service](../../app/Services/Ingredients/IngredientCatalog.php) separate platform maintenance from current-only clinic reads. The platform owner or an authorized platform role needs view and the applicable action. Branch reads require effective membership and an explicit grant. All six permission codes are excluded from wildcard synchronization. Each change and its signed audit share a transaction. Protection uses [stable IDs](../../config/ingredients.php), initially empty. Archive checks future ingredient links and refuses an unrecognized mapping schema. Restore rechecks authorization, protection, archived state and name availability. A disposable test fixture exercised the future dependency guard. Table 187 was not implemented.
- **11–16, 20** · The [React page](../../resources/js/pages/ingredients/index.tsx) supports search, sorting, ten-row pages, platform archive filters, create, rename and confirmation forms. All 33 checked labels and messages occur once in each Dari and Pashto catalog. Ingredient names retain their authored language. SQLite case matching remains ASCII-only.
- **22–23** · [Eight new backend tests](../../tests/Feature/IngredientTest.php) passed with 161 assertions. The broader in-memory SQLite run including those tests passed **79 tests with 1,777 assertions in ten suites**. It covered reserved names, Unicode, SQL retention, authorization, cross-clinic denial, protected IDs, future links, audit rollback on all four writes and idempotent demo data. Vitest passed **104 tests in 12 suites**, including [six new UI tests](../../tests/frontend/ingredients.test.tsx). TypeScript, targeted PHPStan, syntax checks on 18 PHP files and scoped Git whitespace checks passed. Tracked and untracked changes were reviewed.
- **Browser checks** · Headless Chrome exercised the React catalog with application CSS and fixture responses in English, Dari and Pashto at 360 and 1280 pixels. All six combinations passed direction and bounds checks, pagination, creation, editing, archive, search and restore. Live end-to-end testing, native-language review, PostgreSQL and deployment were outside the verified scope.
- **24** · The owner accepted the recorded evidence and closed 186 on SQLite. Stopped before 187 medicine_ingredients.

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

The project owner accepted all 23 applicable checkpoints on 31 December 2026. Stopped before 187 medicine_ingredients.
