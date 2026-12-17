# 054 medical_conditions | R1.4 S01 | 16 December 2026

## Step 1 evidence

The new app has no matching migration, model, factory, seeder, route, controller, request, service, policy, React screen, language entry or test. Searches covered app, bootstrap, config, database, routes, resources/js, tests and lang. Artisan route listing returned no medical-conditions route. A read-only local SQLite schema check found no medical_conditions table and no permission codes containing medical. No earlier table is required. Later consumers are medical_condition_translations and patient_medical_conditions.

Legacy source is D:\dental\dentalMIS\database\migrations\2026_10_13_115528_create_medical_conditions_and_translations_tables.php, lines 11-20. The five fields are id (identity PK), code (required unique VARCHAR(50)), is_active (required boolean default true), created_at and updated_at (nullable timestamps). The base table has no name or deleted_at. Names are VARCHAR(160) on translation rows, unique by condition and locale.

D:\dental\dentalMIS\database\seeders\MedicalConditionSeeder.php supplies DIABETES, HYPERTENSION, ASTHMA and HEART_DISEASE with English, Dari and Pashto labels. All four codes fit 40 characters. This is source inspection only. No live legacy rows or clinical label approval were verified. Never truncate a longer code or automatically merge similar labels.

## Step 2 owner approval recorded on 16 December 2026

The owner replied **"Approve as recommended"** to the inspection, definitions and additive proposal. Clinical label review is separate from schema approval.

| Proposed field | Definition |
|---|---|
| id | Required BIGINT identity primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| code | Required VARCHAR(40), globally unique including archived rows, normalized uppercase ASCII letters, digits and underscores, immutable after creation |
| name | Required VARCHAR(180), trimmed nonblank reviewed English fallback label |
| is_active | Required BOOLEAN, default true, SQLite check for 0 or 1 |

Recommend created_at, updated_at and nullable deleted_at in addition to the four business fields. Use explicit SQLite length checks. Preserve unique codes permanently. Deactivate rather than delete protected or referenced records. Require separate authorization, dependency and retention checks for soft deletion and conflict checks before restoration. Restore inactive. No hard-delete endpoint.

Proposed work after approval

- Add the migration, section-specific model and controller, factory and repeatable seeder. Use the four legacy code and English label pairs only after clinical review. Keep unreviewed examples out of active clinical use. No automatic import.
- Give authorized staff and clinical users read access. Restrict create and update to authorized catalog maintainers and require review for label changes. Default deny. Separate archive and restore permissions. Record changes in the same transaction as the audit. No automatic role grants.
- Provide list, search, sort, status filters, pagination, form, validation, loading, empty and denied states. Localize controls in English, Dari and Pashto and check RTL. Keep the English fallback until reviewed translations are available through Table 055. Preserve distinct clinical concepts. No exports proposed because the requested scope does not include them.
- Verify in-memory SQLite, uniqueness including archived codes, permissions, audit rollback, restore conflicts and browser flows. No development migration or real data writes in this inspection.

## Step 3 evidence | 16 December 2026

- [SQLite migration](../../database/migrations/2026_12_16_000000_create_medical_conditions_table.php) creates the catalog with four required fields, timestamps, soft deletion, a global unique code and retention guards. Deactivate before archive. Protected legacy codes cannot be archived. Codes and identity cannot change. Restoration leaves the condition inactive. Populated rollback is refused.
- [Model](../../app/Models/MedicalConditions/MedicalCondition.php) uses SoftDeletes and a boolean cast. The [factory](../../database/factories/MedicalConditions/MedicalConditionFactory.php) creates synthetic inactive conditions.
- The [opt-in seeder](../../database/seeders/MedicalConditions/MedicalConditionSeeder.php) stages the four legacy labels inactive for clinical review. It preserves existing rows, records a signed console audit per insert, and rolls back the batch if audit storage fails. No default seeding or development database changes.
- [Schema tests](../../tests/Feature/MedicalConditionSchemaTest.php) passed on isolated in-memory SQLite, 5 tests and 67 assertions. Coverage includes migration replay, constraints, duplicate and archived code refusal, identity retention, inactive restoration, seed repeatability, signed audits and failed-audit rollback. Pint passed for all five files. PHPStan reported zero errors for the migration, model, factory and seeder.
- Remaining work starts with Step 4 authorization and application logic. Database checks alone do not authorize actions. No clinical publication or translation records in this step.

## Step 4 evidence | 16 December 2026

Owner reply **"Approve Step 3 and proceed"** accepts the migration, model, factory, seed and integrity evidence for checkpoints 03 to 05.

- [Routes](../../routes/medical-conditions.php) register five platform endpoints under /platform/master-data/medical-conditions and one branch GET under /clinics/{clinic}/branches/{branch}/medical-conditions. Listings return JSON ahead of Step 5. Authenticated branch members need clinic.medical_conditions.view for the selected branch. The [policy](../../app/Policies/MedicalConditions/MedicalConditionPolicy.php) requires platform.medical_conditions.view plus the respective create, update, delete or restore grant for mutations. Platform access now ignores soft-deleted permissions. No new role grants were made.
- The [request](../../app/Http/Requests/MedicalConditions/MedicalConditionRequest.php) normalizes codes and labels and validates uniqueness including archived records. The [service](../../app/Services/MedicalConditions/MedicalConditionCatalog.php) checks authorization, records signed audit events in the write transaction and guards against active, protected or referenced archives. Restore only accepts archived, inactive, conflict-free entries.
- The [reviewed label list](../../config/medical-conditions.php) starts empty. Inactive drafts can be created. Activation, renaming and branch visibility require an exact clinically reviewed code and name pair. The reviewer must supply approved pairs before clinical use. No real labels were approved or published.
- The [access tests](../../tests/Feature/MedicalConditionAccessTest.php) include authorization, branch isolation, exact label matching, duplicate refusal, audit rollback, inactive restore and simulated dependency checks in disposable SQLite. Schema and access tests passed 11 tests with 164 assertions. Including permission catalog, access hardening, user role and administrator baseline regression tests, 37 passed with 679 assertions. Focused Pint and PHPStan checks passed.
- Development database unchanged. Deployment needs the migration and permission catalog sync before use. Later steps cover the React screen, translations, browser checks and final acceptance.

## Step 5 evidence | 16 December 2026

- The [React screen](../../resources/js/pages/medical-conditions/index.tsx) uses the existing platform and branch URLs. Browser visits receive Inertia pages. JSON clients retain the paginated response. Sidebar entries follow platform and selected branch permissions.
- Added code and name search, sorting, status filtering, page size and navigation, loading and empty states, validation feedback, and translated 403 handling. Platform actions follow policy grants. Branch access is read-only and limited to active reviewed pairs. The review list remains empty.
- Focused PHPUnit run on in-memory SQLite passed 12 tests with 216 assertions, including browser response permissions, literal underscore search, descending pagination, denied access and branch isolation. TypeScript, page lint and focused PHP Pint passed.
- A temporary Vite fixture rendered the screen in headless Edge with synthetic data. Initial narrow RTL checks failed. With explicit Tailwind sources and more rendering time, the list and both create and edit dialogs passed direction and page overflow checks at 504 and 1170 CSS pixels in Dari and Pashto and at 1170 in English. Edit codes remained read-only. This fixture did not exercise authenticated browser submissions.
- The owner accepted Step 5 on 16 December 2026. No clinical publication, development data changes or Table 055 work.

## Step 6 evidence | 16 December 2026

- The [access test](../../tests/Feature/MedicalConditionAccessTest.php) verifies Inertia redirects, signed create and update events for the correct actor and record, and rejection of a normalized duplicate without changing the existing row or audit history.
- Running php vendor/bin/phpunit --filter MedicalCondition passed 13 tests and 246 assertions on isolated in-memory SQLite. Focused Pint passed.
- A separate temporary headless Edge fixture passed one test with 7 assertions using the actual React form and Laravel test kernel with an authenticated synthetic platform user. Creation returned 303, a repeated code returned 302 with inline validation, and a reviewed rename and activation returned 303. One active record and two audit events remained. The fixture supplied authentication and Inertia version headers, so login and production session handling were outside this check.
- No development data or clinical review configuration changed. The owner accepted Step 6 and confirmed exports as N/A on 16 December 2026.

## Step 7 review | 16 December 2026

- Reviewed Table 054 files and integration changes covering database integrity, permission registration, clinical review, transactional audit, archive and restore guards, platform and branch routes, React controls and translations. No blocking finding in scope. Unrelated workspace changes were left in place.
- Explicit PHPUnit file runs exited 0. MedicalConditionAccessTest and MedicalConditionSchemaTest passed 13 tests with 246 assertions. Adding AccessHardeningTest, AdministratorBaselineTest, PermissionCatalogGuardMigrationTest, PermissionCatalogTest, UserRoleListingTest and UserRoleTest passed 44 tests with 914 assertions including the focused tests.
- Using --filter across the repository also reported all selected tests passing but exited 1 during discovery. PHPUnit logged unrelated UserListingTest data providers passing too many arguments. Those tests were left unchanged.
- Focused Pint and React lint, TypeScript checking and whitespace checks for tracked integration changes passed.
- SQLite only. Deployment requires migration and permission catalog sync. Clinical publication requires reviewed labels. No changes were made to live data.
- Owner accepted checkpoints 22 and 23 on 16 December 2026. Checkpoint 21 is N/A by owner agreement because exports are outside Table 054 scope. The owner approved Step 7 and closed Table 054 on 16 December 2026 with "Approve Step 7 and close Table 054".

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Owner accepted 01 through 05 on 16 December 2026. Owner accepted 06 through 10 on 16 December 2026 with “Approve Step 4 and proceed to Step 5.” Owner accepted 11 through 20 on 16 December 2026 with "Approve Step 5 and proceed to Step 6." Table 055 remains unopened.
