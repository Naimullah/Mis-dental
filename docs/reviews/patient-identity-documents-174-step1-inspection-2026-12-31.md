# 174 patient_identity_documents | Inspection and owner review | 31 December 2026

R3.1 · S01 Patient registry, history and identity · M · Working days 320–321

**Closed on SQLite | 31 December 2026.** The owner wrote “Accept and close 174 on SQLite”. All 22 applicable checkpoints are accepted on the recorded evidence, including checkpoint 24. Checkpoints 19 and 21 are N/A for the reasons recorded below.

**Written owner approval, 31 December 2026.** The owner replied “Approve 174 as recommended”. Inspection and schema decisions 1–6 are accepted on the SQLite track. Retain all 12 fields and verified_by. No production changes or PostgreSQL acceptance are implied.

## Dependency evidence

Read-only inspection of the new application's `database/database.sqlite` found all four parents and zero patient identity document rows.

| Dependency | Rows | Recorded scope |
|---|---:|---|
| [clinics](../../P05-module-review.md) | 2 | Owner signed off 5 December. PostgreSQL excluded. |
| [countries](Dental-MIS-v5.1-CRUD-countries.md) | 249 | SQLite accepted 23/23 under conditional authorization. PostgreSQL outstanding. |
| [identity_document_types](identity-document-types-092-step1-inspection-2026-12-22.md) | 3 | Owner accepted 01–23 on SQLite by 22 December. 24 remains open pending the PostgreSQL rule test. |
| [patients](Dental-MIS-v5.1-CRUD-inspection.md#L1500) | 6 | Owner accepted table 049 on disposable SQLite on 7 December, including closure. |

Full sign-off on all four dependencies could not be confirmed. The existing extra field also references `users.id`.

## Legacy evidence

No matching table or patient document fields were found in the migrations or either local SQLite schema under `D:\dental\dentalMIS\database`. The legacy feature test `PatientRegistrationWithoutIdentityDocumentTest.php` checks for the table conditionally and allows registration without identity information. No external database was inspected.

Related fields in `p03_dev.sqlite` follow. These contain patient demographics and reference data. There is no patient document number to import from these fields.

| Table | Fields |
|---|---|
| `patients` | `id, clinic_id, patient_number, given_name, family_name, father_name, date_of_birth, sex_code, preferred_locale, is_active, created_by_user_id, registered_at, created_at, updated_at` |
| `identity_document_types` | `id, country_code, code, name, optional_format_regex, is_active` |
| `identity_document_type_translations` | `document_type_id, locale_code, display_name, help_text` |

## Application at inspection

- [Registry migration](../../database/migrations/patients/2026_12_21_170000_add_patient_history_and_registry.php#L70) creates the table. Database triggers prevent deletion, replacement, editing original evidence and changing a completed verification. There is no `deleted_at`.
- [Routes](../../routes/patients.php#L41) expose patient-scoped create, verify and make-primary actions. [PatientRegistryController](../../app/Http/Controllers/Clinic/Patients/PatientRegistryController.php) validates inline.
- [PatientRegistry](../../app/Services/Patients/PatientRegistry.php) checks patient visibility, branch and clinic, uses transactions, encrypts numbers, computes a keyed digest scoped to clinic and type, masks profile output and audits changes. Document permissions are currently `clinic.patient_identity_documents.view` and `.manage`, in addition to patient and sensitive-data access.
- [Patient profile](../../resources/js/pages/clinic/patients/show.tsx#L217) embeds the [registry component](../../resources/js/components/patients/patient-registry.tsx#L334) with a masked list, add, verify, primary and empty states. Key labels exist in English, Dari and Pashto. No dedicated searchable, paginated list was found.
- No dedicated document model, factory, seeder, policy or Form Request was found. The [platform type service](../../app/Services/IdentityDocumentTypes/IdentityDocumentTypeService.php#L100) counts usage across clinics. This is a separate aggregate query with no document numbers. Decide its scope explicitly.

## Confirm the existing 12 definitions

All are required unless marked optional. The SQLite schema uses an integer autoincrement key and UTC DATETIME values. The PostgreSQL migration specifies BIGINT identity and TIMESTAMPTZ.

| Column | Proposed definition | Existing rule |
|---|---|---|
| `id` | BIGINT identity PK | Database generated |
| `clinic_id` | BIGINT | FK to clinics.id |
| `patient_id` | BIGINT | (clinic_id, patient_id) references patients(clinic_id, id) |
| `document_type_id` | BIGINT | (issuing_country_code, document_type_id) references identity_document_types(country_code, id) |
| `issuing_country_code` | CHAR(2) | FK to countries.iso2, derived from document type |
| `document_number_encrypted` | TEXT | Nonempty, restricted |
| `document_number_hmac` | CHAR(64) | Length 64, restricted, unique per clinic and type |
| `issued_on` | DATE | Required when a document is recorded |
| `expires_on` | DATE optional | On or after issue date |
| `is_primary` | BOOLEAN | Defaults to false, at most one primary per clinic and patient |
| `verified_at` | TIMESTAMPTZ optional | Set once with verified_by |
| `created_at` | TIMESTAMPTZ | Server assigned |

Keep the existing thirteenth column `verified_by BIGINT NULL REFERENCES users(id)`. The database requires both verification fields to be present or both absent.

## Decisions for written approval

1. Accept inspection and authorize SQLite work with the dependency limits above. Leave table 092 and PostgreSQL acceptance open.
2. Confirm all 12 definitions and retain `verified_by`. Keep registration optional. Require a number only when recording a document or confirming the original.
3. Preserve evidence. Allow updates only to verify and select or demote a primary document. Recommend no delete or restore until a retention rule authorizes archival. A future archive design must define unique-number reuse, primary conflicts, authorization and audit on restore. No exports.
4. Add the requested composite index `(clinic_id, patient_id, document_type_id, issuing_country_code)` in a new migration. Preserve the existing foreign keys, patient lookup, primary and duplicate protections. Add a model with hidden secrets, a factory and synthetic local/test seed data.
5. Add a policy, Form Request and transactional document service. Keep view and add separate default-deny create and update permissions. Do not silently grant them to current managers. Keep clinic, branch and sensitive access checks. Limit the document feature to the signed-in clinic and suppress global type usage counts where no clinic is selected, subject to approval of this change to table 092.
6. Extend the patient screen with search by non-secret metadata, sorting, filters, pagination, validation, loading, empty and denied states, and English, Dari and Pashto labels with RTL checks for Dari and Pashto. Test audit success and rollback, redaction, direct foreign-key violations and cross-clinic read, create and update attempts. Keep numbers, ciphertext and digests out of logs, audit payloads, searches and exports.

## Baseline before implementation and initial approvals

At inspection, [PatientRegistryTest](../../tests/Feature/PatientRegistryTest.php) passed on in-memory SQLite, 11 tests and 263 assertions. The document case covered invalid dates, duplicate rejection, encryption, masking, verification, primary selection and deletion protection. The original cross-clinic case exercised addresses. The implementation added document isolation and audit assertions.

The [React registry suite](../../tests/frontend/patient-registry.test.tsx) passed all 3 baseline tests. PostgreSQL and browser RTL checks had not run at inspection.

- [x] 01 Inspect
- [x] 02 Approve schema
- 19 Delete / restore is N/A by owner decision to retain original evidence.
- 21 Exports is N/A by owner decision to protect sensitive documents.

## Implementation and verification | 31 December 2026

**Owner accepted the SQLite implementation and verification evidence below on 31 December 2026.**

### Changes reviewed

- The [additive migration](../../database/migrations/patients/2026_12_31_210200_index_patient_identity_documents.php) adds only `patient_documents_owner_type_country`. Its rollback drops that index. The original columns, keys, retention triggers and verifier link remain in place. The [model](../../app/Models/Patients/PatientIdentityDocument.php) hides ciphertext and HMAC. Date-only values stay in ISO date format to meet the SQLite check.
- The [factory](../../database/factories/Patients/PatientIdentityDocumentFactory.php) uses synthetic values. The [demo seeder](../../database/seeders/Patients/DemoPatientIdentityDocumentSeeder.php) runs only in local/testing, selects the first demo patient by demo number in each named demo clinic, and skips existing records. It skips if the lookup key or a suitable type is missing. Each insert and its console audit share a transaction.
- The [policy](../../app/Policies/PatientIdentityDocumentPolicy.php) requires patient view, sensitive data access and document view at the same branch. The [Form Request](../../app/Http/Requests/Patients/PatientIdentityDocumentRequest.php) and [service](../../app/Services/Patients/PatientIdentityDocumentService.php) check write permissions independently. The [matrix sync](../../app/Services/RolePermissions/RolePermissionMatrixSync.php) excludes both document write grants from wildcard expansion. The legacy manage permission no longer authorizes any write.
- Creation checks active types and applies their optional format rule. The [number protection helper](../../app/Services/Patients/PatientDocumentNumber.php) preserves the existing normalization, encryption and clinic/type-bound keyed digest. Original details cannot be edited. Verification requires re-entry, and only verified, unexpired documents can become primary. Changes including demotion are audited transactionally. Audit details use identifiers only. Platform type listings return unknown usage without querying patient records.
- The [patient profile](../../resources/js/components/patients/patient-registry.tsx) uses the authorized patient’s masked list. Type and country-code search, verification/primary filters, sorting by issue date or primary first, and five-row pages run in the browser. The full masked list for one patient is loaded. Search text stays off the network. The form clears number fields on submission. Empty, busy, error and translated forbidden states are covered. Type names use available translations with a fallback to the base name.

### Evidence

| Check | Result |
|---|---|
| In-memory SQLite PHPUnit | 79 passed, 1,190 assertions across PatientRegistryTest, PatientAddressTest, PermissionCatalogTest and the seven IdentityDocumentType access, HTTP, guard, service, translation, schema and acceptance suites |
| Document acceptance scenarios | Create, verify, promote and demote with actor and clinic audit, rollback on audit failure, separate grants, wildcard exclusion, denied requests, format and date validation, missing lookup key, masking, redaction, duplicate handling, retention, tenant and country foreign keys, foreign-clinic read/write rejection, model, factory and repeat seeding |
| Vitest | 25 passed in patient-registry, patient-addresses and identity-document-types. Includes metadata-only search, pagination, sorting, filters, restricted controls, submission, busy/error handling and three locales |
| Chrome | Isolated React registry component bundled with app CSS and synthetic data, with Inertia props supplied by a fixture. English LTR, Dari RTL and Pashto RTL passed at 360 and 1280 pixels. Checked direction, five visible rows, control bounds, horizontal overflow, next page and search. No authenticated end-to-end browser session or native-language review |
| Static and diff review | TypeScript project check passed. PHPStan passed on eight new PHP files and RolePermissionMatrixSync. Reviewed changed code and tests. Git diff whitespace check passed |

### Final SQLite acceptance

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
- [x] 20 Localization
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

No persistent database was migrated or seeded. No permission catalog synchronization, user grants or configuration changes were applied to a running installation. Deployment requires the migration, catalog sync, a stable server-side `PATIENT_DOCUMENT_LOOKUP_KEY` of at least 32 characters and explicit grants for `clinic.patient_identity_documents.create` and/or `clinic.patient_identity_documents.update` for authorized staff. Keep the existing key for existing evidence.

The SQLite sign-off excludes PostgreSQL verification, authenticated end-to-end browser testing, native-language review and deployment. Table 092 remains open for its PostgreSQL rule test. Work stopped at 174.
