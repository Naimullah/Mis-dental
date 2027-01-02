# 183 patient_documents | Closed on SQLite | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · L · Working days 339–342 · Protected

**Approved for implementation on SQLite.** On 31 December 2026 the owner wrote “Approve 183 as recommended”. This covers all six recommendations and the named actions below. On 31 December 2026 the owner wrote “Accept and close 183 on SQLite”.

## New application at inspection

No dedicated clinical patient document migration, model, route, controller, service, policy, factory, seeder, React page or tests were found. There are two important name collisions.

- The [registry migration](../../database/migrations/patients/2026_12_21_170000_add_patient_history_and_registry.php#L83) creates an index named `patient_documents` on `patient_identity_documents(clinic_id, patient_id)`. Read-only inspection of the development SQLite schema confirmed that exact index and no table of this name. The [174 index](../../database/migrations/patients/2026_12_31_210200_index_patient_identity_documents.php) is separate. Leave it intact.
- Existing [permission constants](../../app/Models/Permissions/Permission.php#L634) and [document routes](../../routes/patients.php#L47) cover identity records. Keep those permissions and URLs unchanged. Use distinct clinical document constants and a separate branch and patient route.

Reuse [branch permissions](../../app/Services/Access/BranchMembershipAccess.php), [patient visibility](../../app/Policies/PatientBranchAccessPolicy.php), the [patient journal](../../app/Services/Patients/PatientAccessJournal.php) and [signed audit](../../app/Services/Audit/AuditTrail.php). The [employee file service](../../app/Services/Clinics/EmployeeDocuments.php) provides examples of private storage, controlled download and rollback cleanup. Clinical files require additional encryption, integrity checks and permanent retention.

## Legacy check

Searched source, migrations, routes, resources and reference files under `D:\dental\dentalMIS`. Read-only inspection of `database\database.sqlite` and `database\p03_dev.sqlite` found 10 and 46 application tables respectively, excluding SQLite internals. No equivalent clinical document table was found. **Legacy fields to map — none found.** The identity document type and translation tables contain reference data. External databases were not inspected.

The separate design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` at line 1393 lists the same 16 names. It permits null branch, capture time and digest, and uses lengths 255, 120 and 24 for name, MIME type and status. Prefer the current sheet's required values and lengths. Lines 1155 and 1506 identify a later reference from `patient_document_teeth.document_id` to this ID despite the sheet's “no other table” entry. Preserve stable IDs. Do not implement 184.

## Dependency evidence

All seven parents have written SQLite acceptance and are present in the development database. Counts are read-only observations, separate from acceptance.

| Parent | Rows | SQLite evidence |
|---|---:|---|
| [clinic_branches](Dental-MIS-v5.1-CRUD-inspection.md#L1095) | 2 | Table 029 accepted 7 December |
| [clinics](../../P05-module-review.md#L345) | 2 | Owner sign-off 5 December |
| [examinations](examinations-072-step1-inspection-2026-12-17.md#L163) | 0 | Table 072 closed 17 December |
| [locales](currencies-locales-sqlite-acceptance-2026-12-07.md) | 3 | Accepted for SQLite 7 December |
| [patients](Dental-MIS-v5.1-CRUD-inspection.md#L1500) | 6 | Table 049 accepted 7 December |
| [treatment_sessions](treatment-sessions-078-step1-inspection-2026-12-20.md#L236) | 0 | Table 078 closed 20 December |
| [users](Dental-MIS-v5.1-CRUD-inspection.md#L745) | 11 | SQLite sign-off recorded |

## Approved definitions

| Column | Type | Required | Rule |
|---|---|---|---|
| id | BIGINT identity | Yes | PK, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id, authorized clinic |
| patient_id | BIGINT | Yes | FK patients.id in clinic |
| branch_id | BIGINT | Yes | FK clinic_branches.id in clinic |
| examination_id | BIGINT | No | FK examinations.id in clinic, patient and branch |
| session_id | BIGINT | No | FK treatment_sessions.id in clinic, patient and branch |
| document_type | VARCHAR(40) | Yes | Controlled classification |
| storage_key | VARCHAR(500) | Yes | Unique opaque server-generated private locator, hidden |
| original_name | VARCHAR(180) | Yes | Validated basename, restricted metadata |
| mime_type | VARCHAR(40) | Yes | Verified from file contents |
| size_bytes | BIGINT | Yes | Positive original byte count from server |
| captured_at | TIMESTAMPTZ | Yes | Actual capture time, UTC |
| sha256_hex | CHAR(64) | Yes | Server digest of original bytes, lowercase hex |
| uploaded_by | BIGINT | Yes | FK users.id, authenticated uploader |
| created_at | TIMESTAMPTZ | Yes | Server UTC time |
| status | VARCHAR(40) | Yes | PHP enum and SQLite CHECK, initially active |
| content_locale_code | VARCHAR(20) | No | Include optional FK locales.code for declared original language only, allow unknown, no translation |

## Approved changes

1. Approve all 16 core definitions and the nullable language field for **17 columns**. Use UTC DATETIME on SQLite. Add a new transactional migration. Verify the conflicting index definition, create an equivalent `patient_identity_documents_clinic_patient` index, then drop only the old index name and create the table. Stop on unexpected schema drift. Preserve historical migrations and all identity rows. Restore the original index on empty rollback and refuse rollback with retained evidence.
2. Add composite FKs for clinic plus patient and branch. Both source tables already expose unique clinic/branch/id and clinic/patient/id keys. Use both sets for each optional link. Add the requested (clinic_id, patient_id, branch_id, examination_id, session_id) index and supporting source, branch, uploader, locale and status/time indexes.
3. Approve classifications `radiograph`, `clinical_photo`, `lab_report`, `referral`, `consent` and `other`. Initially allow validated PDF, JPEG and PNG up to 10 MiB each, with image classes restricted to JPEG and PNG. Preserve original bytes. Defer DICOM and other formats. Encrypt files using authenticated encryption on private storage. Verify integrity before release. Clean up failed uploads and keep storage keys, filenames, hashes and file contents out of logs, audit values, URLs and exception reports.
4. Require explicit high-sensitivity `clinic.patient_documents` grants for view, create, update and download. Exclude wildcard grants. Require patient and sensitive access, effective branch access, and source permissions for linked records. Scope every operation to the authorized clinic, branch and patient. Use transactional writes, signed action audits and journaled patient access. Audit downloads before releasing a verified attachment with safe filename and private no-store headers. Limit routine downloads to active files. Keep historical metadata visible and require separate explicit history-download permission alongside download for retained files.
5. Approve the named actions below. Enforce transitions in the service and SQLite. No generic edit, replacement in place, routine deletion, restore or bulk export. Record correction reason codes and replacement IDs in signed audit changes. File contents and original metadata remain immutable.
6. Add a factory, synthetic local/testing fixtures, validation, a branch-scoped React workflow with named controls, search, filters, sorting, pagination, English, Dari and Pashto including RTL, validation, loading, empty and denied states. Test fresh migration and index preservation, file validation, encryption, tampering, audit rollback, cross-clinic, cross-patient and branch denial, retention and invalid actions. Review results with the owner before closure.

| Named action | State change | Conditions |
|---|---|---|
| Upload | New → active | Authorized create and validated file |
| Supersede | Active → superseded | Require create and update. Create a new active file for the same clinic, patient and branch in the same transaction. Retain the old file and link the two IDs in audit. |
| Mark entered in error | Active → entered_in_error | Require update and a controlled reason |
| View or download | No change | Check grants and record access. Both historical states are terminal. |

## Baseline

A disposable SQLite reproduction failed with “there is already an index named patient_documents”. Creating the equivalent index under the proposed name and releasing the original name allowed table creation and returned `ok` from the integrity check. This was an isolated naming experiment. The implementation results follow below.

**49 tests passed with 1,066 assertions** on in-memory SQLite before implementation across PatientRegistry, PatientAccessHttp, ExaminationSchema, TreatmentSessionSchema and PermissionCatalog. No persistent database or grant changed.

## Implementation evidence · 31 December 2026

**Accepted and closed on in-memory SQLite.** No persistent schema, data, role assignment or PHP setting was changed.

- **03–05** · The [migration](../../database/migrations/patients/2026_12_31_233000_create_patient_documents_table.php) checks the original index, preserves its columns under the new name, creates 17 columns, and enforces source ownership, retention and audited corrections. Empty rollback restores the old index. The [model](../../app/Models/Patients/PatientDocument.php) hides the locator, filename and digest by default. A [factory](../../database/factories/Patients/PatientDocumentFactory.php) builds synthetic metadata. The [demo seeder](../../database/seeders/Patients/DemoPatientDocumentSeeder.php) writes a synthetic image through the service only with a matching demo patient and authorized user.
- **06–10, 17–18** · [Request validation](../../app/Http/Requests/Patients/PatientDocumentRequest.php), the [policy](../../app/Policies/PatientDocumentPolicy.php) and [service](../../app/Services/Patients/PatientDocumentService.php) check explicit grants, clinic, branch, patient and optional sources. [Routes](../../routes/patients.php) expose listing, upload, supersede, mark entered in error and download. Corrections store a controlled reason and replacement ID where applicable. Access uses the patient journal. Each issued download requires audit success. Historical files require both download grants.
- **File handling** · [Private storage](../../app/Services/Patients/PatientDocumentFiles.php) uses random locators and authenticated encryption. Downloads check original size and digest before sending a generated filename. Validation checks MIME, extension, PDF header and cross-reference structure or image decoding. The image decoder has a 25-megapixel guard to bound memory use. PDF checks are structural and do not scan for malware. The application allows 10 MiB. The local PHP CLI reports 2M uploads and 8M posts by default. Tests used temporary 10M upload and 12M post settings. A serving environment needs compatible PHP and request limits, GD, fileinfo, a protected application key and private storage.
- **11–16, 20** · The [patient profile](../../resources/js/pages/clinic/patients/show.tsx) opens the [clinical documents screen](../../resources/js/pages/clinic/patients/clinical-documents.tsx). Search, filters, capture-time ordering and eight-record pages operate locally on the authorized list. All 57 checked labels and messages occur once each in the Dari and Pashto catalogs. The original content language is metadata only.
- **22–23** · The SQLite run passed **93 tests with 2,214 assertions across ten suites**, including [ten new document tests](../../tests/Feature/PatientDocumentTest.php). Checks covered index preservation and schema drift, foreign keys, branch and tenant denial, permissions, a 10 MiB PDF round trip, JPEG and PNG, damaged, swapped and missing files, audit failure cleanup, history, locale, seeding and invalid transitions. Vitest passed **92 tests across ten suites** including [six new screen tests](../../tests/frontend/clinical-documents.test.tsx). TypeScript, targeted PHPStan, syntax checks on 20 PHP files and scoped Git whitespace checks passed. The review included untracked sources and the existing shared files.
- **Browser checks** · Chrome exercised the React page with application CSS and fixture responses at 360 and 1280 pixels in English, Dari and Pashto. All six combinations passed layout direction, bounds, search, pagination, upload, supersession, error marking and download filename checks. Live end-to-end testing, native-language review, PostgreSQL and deployment were outside the verified scope.
- **24** · The owner accepted the recorded evidence and closed 183 on SQLite. Work stopped before table 184.

## Tracker

All 22 applicable checkpoints were accepted. The two exclusions are documented below.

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
- N/A 19 Delete / restore — protected records are retained.
- [x] 20 Localization
- N/A 21 Exports — bulk export is excluded. Authorized downloads remain in scope.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Signed off by the project owner on 31 December 2026. Stopped before table 184.
