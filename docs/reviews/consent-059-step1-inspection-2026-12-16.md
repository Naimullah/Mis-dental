# 059 consent_templates | T09 | 16 December 2026

## Inspection and approval

No prior migration, model, route, service or React page was found in the new app. The legacy source and six SQLite files under D:\dental\dentalMIS had no matching table. The configured PostgreSQL endpoint refused the connection, so legacy fields remain unverified. No legacy data was imported.

The [clinics sign-off](../../P05-module-review.md#L345) is dated 5 December 2026. On 16 December 2026 the owner wrote “Approve Table 059 as recommended” after receiving the inspection, legacy limitation, five proposed fields, indexes, lifecycle and eight seed pairs.

## Step 3 evidence

- The [additive migration](../../database/migrations/2026_12_16_050000_create_consent_templates_table.php) uses SQLite integer identity for id and a required clinic_id referencing clinics.id with restricted updates and deletes. Both consent_code and consent_type are required VARCHAR(40) identifiers using uppercase ASCII letters, digits and underscores. The required is_active flag defaults to false. Timestamps and deleted_at are nullable.
- Unique keys cover (clinic_id, consent_code) including archived rows and (clinic_id, id) for future references. An index covers (clinic_id, is_active). Identity and tenant cannot change. Hard deletion, replacement, active archives, active restoration and populated rollback are blocked.
- The [model](../../app/Models/ConsentTemplates/ConsentTemplate.php) supplies SoftDeletes, a clinic relationship, explicit clinic scope and boolean cast. The [factory](../../database/factories/ConsentTemplates/ConsentTemplateFactory.php) creates inactive test data.
- The [seeder](../../database/seeders/ConsentTemplates/ConsentTemplateSeeder.php) requires a selected clinic. From a Laravel seeder use $this->callWith(\Database\Seeders\ConsentTemplates\ConsentTemplateSeeder::class, ['clinicId' => $clinicId]) with that clinic's ID. No automatic seeding. Existing and archived rows are preserved. Each insertion has a signed clinic audit in the same transaction. No consent wording or versions are created.

| Draft code | Type |
|---|---|
| GENERAL_TREATMENT | GENERAL |
| TOOTH_EXTRACTION | SURGICAL |
| ROOT_CANAL | ENDODONTIC |
| DENTAL_IMPLANT | IMPLANT |
| ORTHODONTIC_TREATMENT | ORTHODONTIC |
| LOCAL_ANESTHESIA | ANESTHESIA |
| DENTAL_RADIOGRAPHY | RADIOGRAPHY |
| CLINICAL_PHOTOGRAPHY | PHOTOGRAPHY |

The [schema tests](../../tests/Feature/ConsentTemplateSchemaTest.php) passed on in-memory SQLite, 6 tests and 107 assertions. They cover migration replay, indexes, identity, clinic isolation, archive retention, seed repeatability, missing clinics, audit signatures and rollback. Focused Pint passed. PHPStan found zero errors in the migration, model, factory and seeder. Development data was unchanged.

The owner accepted checkpoints 03 through 05 on 16 December 2026 with “Approve Step 3 and proceed to Step 4”. No Table 060 work.

## Step 4 evidence | 16 December 2026

- The [routes](../../routes/consent-templates.php) expose clinic-scoped listing, creation, update, archive and restore under /clinic/{clinic}/consent-templates. The listing currently returns JSON. It supports literal code and type search, status, sorting and pagination.
- The [policy](../../app/Policies/ConsentTemplates/ConsentTemplatePolicy.php) checks an active clinic, an effective membership and explicit clinic_admin grants on that membership. The five clinic.consent_templates permissions cover view, create, update, archive and restore. Writes also require view. This policy checks grants directly because the generic clinic administrator helper returns every clinic permission. No role grants were made. Deployment requires catalog sync and explicit grants.
- The [request](../../app/Http/Requests/ConsentTemplates/ConsentTemplateRequest.php) normalizes identifiers and rejects tenant overrides and changes to the consent code. The [service](../../app/Services/ConsentTemplates/ConsentTemplateService.php) authorizes within each transaction, scopes lookups to the authorized clinic and records signed actor, clinic and template events for changes. Archive rejects active, protected or referenced rows and unknown dependency layouts. Restore checks conflicts and leaves templates inactive. The [protected code list](../../config/consent-templates.php) starts empty because no specific reserved codes were supplied. All archived codes remain reserved within their clinic.
- [Access tests](../../tests/Feature/ConsentTemplateAccessTest.php) cover denial, revocation, future membership, cross-clinic access, validation, signed lifecycle changes, simulated version dependencies and failed-audit rollback. The two consent template test files passed 12 tests with 220 assertions on isolated in-memory SQLite. Including clinic user management, permission catalog, catalog guards, access hardening and administrator baseline checks, 37 tests passed with 701 assertions. Focused Pint and PHPStan passed. Tracked integration changes passed the Git whitespace check.
- Development data unchanged. The owner accepted checkpoints 06 through 10 on 16 December 2026 with "Approve Step 4 and proceed to Step 5."

## Step 5 evidence | 16 December 2026

- The [React page](../../resources/js/pages/clinic/consent-templates/index.tsx) at /clinic/{clinic}/consent-templates has a permission-aware sidebar entry and controls, literal search, status filters, sorting, page size and navigation. It includes create, edit, archive and restore dialogs, inline errors, empty and loading states and translated access denial. Codes stay read-only during edits. The existing JSON response remains available.
- English, Dari and Pashto controls use the interface locale. Template identifiers remain left-to-right. A temporary Edge fixture with synthetic rows checked the listing, create and edit dialogs, direction, code editability and horizontal overflow in each language at 504 and 1170 CSS pixels.
- A second temporary Edge fixture submitted the React form to the Laravel test kernel with a synthetic authenticated administrator. It verified create, duplicate feedback, update, one active row and two audit events. It supplied authentication and Inertia version headers. Login, full application navigation and browser archive and restore submissions were outside that fixture.
- The [access tests](../../tests/Feature/ConsentTemplateAccessTest.php) include browser response checks for empty and read-only views, isolated search, filtering, sorting, pagination, authorized controls and revoked access. The two consent test files passed 14 tests with 292 assertions. The expanded run including Step 4 regression files passed 39 tests with 773 assertions. TypeScript, page lint, focused PHPStan and Pint and tracked integration whitespace checks passed.
- The owner accepted checkpoints 11 through 20 on 16 December 2026 with “Approve Step 5 and proceed to Step 6”. Development data was unchanged. No Table 060 work.

## Step 6 evidence | 16 December 2026

- The [two-admin test](../../tests/Feature/ConsentTemplateAccessTest.php) uses separate administrators for clinics 41 and 42. Each created the same code. Clinic 42 updated its own row, while both cross-clinic list requests returned 403. A foreign update through the other clinic's URL returned 403. A foreign ID under the caller's clinic returned 404 for update and archive. The first template stayed unchanged. Exactly three signed events matched the successful changes, actors, clinics and template IDs.
- Direct PHPUnit runs on isolated in-memory SQLite exited 0. The consent template files passed 15 tests with 324 assertions. The expanded run including clinic user management, permission catalog, catalog guards, access hardening and administrator baseline passed 40 tests with 805 assertions. Focused Pint passed.
- A temporary headless Edge fixture exercised create, duplicate feedback, update, deactivation, archive, archived filtering and restore through the React page and Laravel test kernel. One test passed with seven assertions. One inactive template and five audit events remained. The fixture supplied test authentication and Inertia version headers. Login and production sessions were outside this check.
- Development data was unchanged. On 16 December 2026 the owner accepted checkpoints 22 and 23 and agreed that checkpoint 21 is N/A because exports are outside the requested scope.

## Step 7 review | 16 December 2026

- Reviewed the Table 059 files and shared integration changes for tenant scoping, permissions, validation, audit, retention, seed behavior, routes, translations and React controls. The archive test now conditionally drops the dependency table before simulating version references in isolated in-memory SQLite. This removes the test's assumption that Table 060 is already installed. No Table 060 files were changed in this review.
- Final focused PHPUnit run passed 15 tests with 324 assertions. The expanded run passed 40 tests with 805 assertions including the focused tests. Both exited 0. An intermediate run reported 14 errors when the shared permission catalog referenced a missing Table 060 constant. The constant was present on recheck and the expanded run passed without any permission edits in this review.
- Focused PHP Pint, PHPStan, page lint, TypeScript and tracked integration whitespace checks passed. Step 6 records browser coverage and limitations.
- SQLite only. Deployment requires migration, permission catalog sync and explicit grants. The protected-code list is empty. The optional draft seeder requires a clinic ID. No development data changes.

## Closed | 16 December 2026

The owner approved Step 7 and closed Table 059 with “Approve Step 7 and close Table 059.” Checkpoint 24 is complete.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close
