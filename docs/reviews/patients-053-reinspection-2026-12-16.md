# 053 patient_contacts | R1.4 S01 | 16 December 2026

## Step 1 reinspection for owner review

[Prior review](patients-053-step1-inspection-2026-12-13.md) records schema approval on 13 December and owner closure for disposable SQLite on 14 December. Its initial inventory predates implementation. [Clinics](../../P05-module-review.md#L345) were signed off 5 December. [Patients 049](Dental-MIS-v5.1-CRUD-inspection.md#L1889) was accepted on SQLite on 7 December per the prior review.

Legacy source D:\dental\dentalMIS\database\migrations\2026_10_13_120859_create_patient_registration_tables.php lines 99-139 contains id, clinic_id, patient_id, contact_type VARCHAR(20), nullable contact_name VARCHAR(150), nullable relationship_to_patient VARCHAR(50), nullable phone VARCHAR(40), nullable email VARCHAR(254), nullable address TEXT, is_primary BOOLEAN default false, created_at and updated_at. It has a composite patient FK and clinic/patient index. No legacy import or address field is proposed. Direct patient communications stay in 052.

## Ten definitions for written confirmation

| Column | Definition |
|---|---|
| id | BIGINT identity PK, required |
| clinic_id | BIGINT required FK clinics.id |
| patient_id | BIGINT required, composite FK with clinic_id to patients(clinic_id,id) |
| contact_name | VARCHAR(180) required |
| relationship | VARCHAR(40) required, controlled codes |
| contact_type | VARCHAR(40) required, relative, guardian, caregiver or other |
| phone_e164 | VARCHAR(16) optional, sensitive |
| email | VARCHAR(254) optional, sensitive |
| is_emergency | BOOLEAN required default false |
| is_primary | BOOLEAN required default false |

The [migration](../../database/migrations/2026_12_13_000000_create_patient_contacts_table.php) uses SQLite 64-bit INTEGER keys and an autoincrement PK. It adds created_at, updated_at and nullable deleted_at. At least one phone or email is required. The clinic/patient index and partial unique index support lookup and one active primary. Retention guards prevent physical removal. Restore requires permission and conflict checks. Local migration status reports batch 1 ran. PostgreSQL remains deferred.

## Current implementation

- [Model](../../app/Models/Patients/PatientContact.php), [factory](../../database/factories/Patients/PatientContactFactory.php), [routes](../../routes/patients.php#L35), [controller](../../app/Http/Controllers/Clinic/Patients/PatientContactController.php), [request](../../app/Http/Requests/Patients/PatientContactRequest.php), [service](../../app/Services/Patients/PatientContactService.php) and [list](../../app/Services/Patients/PatientContactList.php) exist.
- The service checks clinic, branch, patient view and sensitive-data access. All writes additionally require patient update. There is no separate contact policy or contact-specific permission set. Transactions include signed audits without contact values.
- The [profile](../../resources/js/pages/clinic/patients/show.tsx#L171) embeds the [contacts panel](../../resources/js/components/patients/patient-contacts.tsx) with list, search, filters, sorting, pagination, form, validation, loading, empty, remove and restore states. Unauthorized readers get no panel or contact payload. Direct unauthorized writes return 403. Earlier acceptance covered English, desktop Dari RTL and mobile Pashto RTL. Browser acceptance and native-language review were not repeated.
- The earlier scope excluded seeders. [DemoPatientSeeder](../../database/seeders/Patients/DemoPatientSeeder.php#L72) now inserts a synthetic relative during demo patient creation. It was not run in this review.
- On 16 December the PatientContact schema, service and HTTP suites passed 16 tests with 430 assertions on in-memory SQLite, including isolation, audit rollback and restoration. The patient-contacts frontend suite passed 3 tests.

## Step 2 approved on 16 December 2026

Owner response **"Approve as recommended"** covers inspection, all ten definitions and the proposed additions.

Original recommendation was to retain the schema, patient permissions and hidden panel. Accept the existing demo fixture as seed coverage. Proposed additions are fixture regression coverage and a localized access-denied state if access is lost while the panel is open. No duplicate seeder, new migration, role grants or separate page. Prior checkpoint 21 was excluded because exports were outside scope.

## Steps 3 through 6 evidence on 16 December 2026

- Kept the existing migration, model, factory, seed data, validation, authorization and service. No change to development data or permissions.
- [New fixture test](../../tests/Feature/PatientContactSeederTest.php) verifies six contacts across two demo clinics, one primary emergency relative per patient, separate direct numbers, stable IDs on repeat seeding and no foreign key violations. The disposable SQLite tests include migration replay, retained rows, duplicate conflicts, sensitive fields and rollback if auditing fails.
- [Exception response](../../bootstrap/app.php#L95) now renders the existing localized forbidden page for denied Inertia writes to the four named contact routes. The response retains HTTP 403. [HTTP regression](../../tests/Feature/PatientContactHttpTest.php) revokes sensitive access after opening the profile and checks create, update, remove and restore for excluded patient and contact props. Other request types keep existing handling.
- Focused PHPUnit run passed 18 tests with 520 assertions on in-memory SQLite. Four frontend tests passed across patient-contacts and permissions-forbidden. Pint passed for the two changed tests.
- Authenticated headless Edge on an isolated SQLite file with synthetic staff and patient data verified successful create and update in English. After revocation, an update in English and creates in Dari and Pashto returned 403, replaced the profile and displayed the translated alert. English and Dari used 1280 px, Pashto 375 px. Direction matched the locale and there was no horizontal overflow with the form open or on the refusal page. Native linguistic review remains separate.
- Change review covered the exception handler, the HTTP and seeder tests, and this record. No new schema, permission, role or frontend component was needed.

## Final owner acceptance on 16 December 2026

Owner response **"Accept and close 053"** finalizes the applicable checkpoints for table 053 (patient_contacts).

- Evidence re-run before recording: the PatientContact PHPUnit filter passed 18 tests with 520 assertions, and the patient-contacts and permissions-forbidden frontend suites passed 4 tests.
- Checkpoint 21 (Exports) is not applicable: exports were outside the approved scope.
- Native Dari and Pashto linguistic review remains separate from this acceptance. Historical closure remains separate. Development data was not changed by this acceptance.

## Checkpoint tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[-] 21 Exports (not applicable) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Table 053 closed on 16 December 2026. Table 054 (medical_conditions) remains unopened.
