# 175 patient_duplicate_reviews | Inspection and owner review | 31 December 2026

R3.1 · S01 Patient registry, history and identity · M · Working days 322–323

**Closed on SQLite | 31 December 2026.** The owner wrote “Accept and close 175 on SQLite”. All 22 applicable checkpoints are accepted, including checkpoint 24. Checkpoints 19 and 21 are N/A for the reasons recorded below.

**Written approval, 31 December 2026.** The owner replied “Approve 175 as recommended”. The owner accepted inspection and all six recommended decisions, including the eight existing columns, the additive index, explicit review permissions and the registration rule.

## Dependency sign-off

Read-only inspection of the development SQLite schema found zero duplicate reviews and all three parents.

| Parent | Rows | Evidence |
|---|---:|---|
| clinics | 2 | [Owner sign-off, 5 December 2026](../../P05-module-review.md#L345) |
| patients | 6 | [Table 049 accepted on disposable SQLite, 7 December 2026](Dental-MIS-v5.1-CRUD-inspection.md#L1500) |
| users | 11 | [SQLite sign-off recorded in the dependency register](Dental-MIS-v5.1-CRUD-inspection.md#L745). Accounts are global and have no clinic_id. Verify reviewer membership and permissions at the branch. |

The recorded sign-offs support SQLite work. PostgreSQL verification is separate. No downstream table is listed.

## Legacy application

No matching table or equivalent review fields were found in the migrations or either local SQLite file under `D:\dental\dentalMIS\database`. No matching review service or route was found. The legacy registration test rejects a repeated patient number. It supplies no candidate pair, decision or notes.

The related `p03_dev.sqlite` table `patients` has the following fields. `id, clinic_id, patient_number, given_name, family_name, father_name, date_of_birth, sex_code, preferred_locale, is_active, created_by_user_id, registered_at, created_at, updated_at`. No review fields are available to import. External databases were outside this inspection.

## Application at inspection

- The [registry migration](../../database/migrations/patients/2026_12_21_170000_add_patient_history_and_registry.php#L41) and installed SQLite table have both composite patient foreign keys. They reject self-pairs and duplicate pending pairs in either order within a clinic. Only one transition from pending to decided is permitted. Triggers prevent deletion, replacement, changing either patient and overwriting a decision. A later new review can be opened after a decision.
- Existing indexes cover `(clinic_id, candidate_patient_id)`, `(clinic_id, matched_patient_id)` and unique pending pairs. The requested four-column index is absent.
- [Routes](../../routes/patients.php#L44) expose POST under a patient at `/duplicate-reviews` and PATCH at `/duplicate-reviews/{record}`. [PatientRegistryController](../../app/Http/Controllers/Clinic/Patients/PatientRegistryController.php) validates the other patient number, decision and optional safe notes up to 1,000 characters.
- [PatientRegistry](../../app/Services/Patients/PatientRegistry.php) checks clinic, branch visibility of both patients, patient view, sensitive-data access and `clinic.patient_duplicate_reviews.manage`. Manual open and decision use transactions and audit identifiers. The server assigns the reviewer and UTC time. A decision never merges patients. Notes are returned to authorized profile viewers. The exception configuration excludes notes from flashed input.
- [PatientService](../../app/Services/Patients/PatientService.php#L98) also opens and audits pending reviews inside registration for matching normalized first and last names in the registration branch. This path checks patient and sensitive access without requiring review permission. This is a separate write path to address. The current name comparison scans branch patients.
- The [patient list](../../resources/js/pages/clinic/patients/index.tsx) and [controller](../../app/Http/Controllers/Clinic/Patients/PatientController.php#L69) filter pending candidates and support patient search, sorting and 20-row pages. The [profile panel](../../resources/js/components/patients/patient-registry.tsx#L193) lists pairs, links the other patient, opens reviews and records decisions. It has empty, busy and error feedback and key labels in English, Dari and Pashto. The review rows themselves lack search, sorting, filtering and pagination.
- No dedicated review model, factory, seeder, policy, Form Request, standalone service or standalone page was found.

## Eight definitions for approval

| Column | Type | Required | Existing constraints |
|---|---|---|---|
| id | BIGINT identity | Yes | PK, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id |
| candidate_patient_id | BIGINT | Yes | (clinic_id, candidate_patient_id) references patients(clinic_id, id) |
| matched_patient_id | BIGINT | Yes | (clinic_id, matched_patient_id) references patients(clinic_id, id), different from candidate |
| result | VARCHAR(40) | No | NULL pending, then duplicate, distinct or inconclusive |
| reviewed_by | BIGINT | No | FK users.id, signed-in reviewer |
| reviewed_at | TIMESTAMPTZ | No | UTC server time, DATETIME in SQLite |
| notes | TEXT | No | Sensitive, permitted only with a decision |

Pending reviews have all four decision fields NULL. A decision requires result, reviewer and timestamp together. Notes remain optional.

## Decisions approved on 31 December 2026

1. Accept inspection and confirm all eight existing definitions on SQLite. Add only the index `(clinic_id, candidate_patient_id, matched_patient_id, reviewed_by)` in a new migration. Preserve all existing keys, indexes and guards.
2. Keep the single decision transition and retain completed reviews. No patient merge, status change, deletion, restore or export. Proposed N/A for 19 because the database retains review evidence and 21 because patient pairs and notes are sensitive.
3. Add a model with notes hidden by default, factory and idempotent local/testing seeder for synthetic demo pairs. Add a policy, Form Request and transactional service. Recheck membership and access to both patients. Audit every open and decision without notes. Keep notes out of logs, exceptions, search and exports.
4. Add separate default-deny `clinic.patient_duplicate_reviews.view`, `.create` and `.update` grants. Require patient view and sensitive access as well. Require review view for writes. Do not infer grants from legacy manage or wildcards. Update navigation and the pending queue accordingly. Existing managers will need explicit grants.
5. Keep registration available without review permissions. Preserve the existing same-name warning for staff already allowed to see sensitive patient data. Only open a pending pair when the actor also has review view and create. Otherwise registration succeeds without adding a queue entry. Never decide or merge automatically.
6. Extend the existing patient screen with review search by patient number, filtering by pending or result, sorting and pagination. Keep notes out of list summaries and show them only in authorized review detail. Verify validation, empty, loading and denied states, English, Dari, Pashto and RTL. Test direct tenant key violations on both patients, branch restrictions, cross-clinic reads and changes, reversed pairs, replayed decisions, registration permissions, audit redaction and rollback.

## Baseline evidence

- [PatientRegistryTest](../../tests/Feature/PatientRegistryTest.php#L152) passed on in-memory SQLite with 17 tests and 365 assertions across the registry. The review case covers self-pair refusal, manual open, pending filtering, repeat rejection, decision, repeat-decision refusal, unchanged patient status and automatic pending creation.
- [React registry tests](../../tests/frontend/patient-registry.test.tsx) passed all 4 baseline tests. The implementation evidence below includes the subsequent review isolation, audit and browser layout checks.

## Implementation and verification | 31 December 2026

**Owner accepted the SQLite implementation and verification evidence on 31 December 2026.** Decisions 1–6 were implemented. This section records work after the baseline above.

### Changes reviewed

- The [new migration](../../database/migrations/patients/2026_12_31_210300_index_patient_duplicate_reviews.php) adds `patient_reviews_pair_reviewer` in the approved order. Rollback removes only that index. All eight fields, the two composite patient foreign keys, unordered pending-pair uniqueness and evidence retention guards remain unchanged.
- The [model](../../app/Models/Patients/PatientDuplicateReview.php) hides notes during serialization. The [factory](../../database/factories/Patients/PatientDuplicateReviewFactory.php) requires two distinct existing patients from one clinic. The [local/testing seeder](../../database/seeders/Patients/DemoPatientDuplicateReviewSeeder.php) opens one audited pair for the first two numbered synthetic patients in each eligible demo clinic, skips existing pairs in either order and leaves completed decisions intact.
- The [policy](../../app/Policies/PatientDuplicateReviewPolicy.php) requires patient view, sensitive-data view and duplicate-review view in one branch. Separate create and update grants control opening and deciding. Neither the old manage permission nor wildcard expansion authorizes these operations. The sidebar, queue and patient profile follow the new view rule.
- The [Form Request](../../app/Http/Requests/Patients/PatientDuplicateReviewRequest.php) accepts only the other patient number for creation, or a supported result and optional safe notes up to 1,000 characters for decision. The [service](../../app/Services/Patients/PatientDuplicateReviewService.php) scopes both patients, locks pending decisions and records the signed-in reviewer and server UTC time. It atomically audits `patient_duplicate_review.opened` and `patient_duplicate_review.decided` with identifiers. No change merges patients or edits their status.
- [Registration](../../app/Services/Patients/PatientService.php) still warns staff with sensitive patient access when normalized first and last names match in the registration branch. It opens a pending pair only with review view and create. The original branch name scan remains.
- The [review panel](../../resources/js/components/patients/patient-duplicate-reviews.tsx) searches by the other patient’s number, filters by pending or decision, sorts by pending first or opening order and pages five rows at a time. These controls operate locally on the full authorized summary list for one patient. The existing candidate queue retains server pagination.
- Summaries omit notes. The [detail endpoint](../../app/Http/Controllers/Clinic/Patients/PatientController.php) returns notes only for a decided review with current access to both patients and a successful patient access journal entry. The response is private and marked no-store. Closing the detail discards the text. Notes are excluded from audit details, SQL exception messages passed to application logging, flashed input and exports.

### Evidence

| Check | Result |
|---|---|
| In-memory SQLite | 62 tests passed with 2,267 assertions across PatientRegistryTest, PatientServiceTest, PermissionCatalogTest, PatientAddressTest, PatientAccessHttpTest, PatientBranchAccessHttpTest and PatientAccessJournalTest |
| Review scenarios | Manual and registration openings, permission separation, retained registration warning, wildcard exclusion, reverse pairs, decision replay, validation, audit and rollback, unchanged patient records, private notes and failed journal writes, direct cross-clinic FK attempts on both patients, clinic and branch isolation, index order, factory, repeat seeding and retention |
| Vitest | 15 passed across patient-duplicate-reviews, patient-registry, patient-addresses and patient-clinical-modules. Includes empty, validation, busy and denied states, local search, sorting, filters, paging and on-demand note display |
| Chrome | Isolated registry component with app CSS, synthetic Inertia data and a simulated note response. English LTR, Dari RTL and Pashto RTL passed at 360 and 1280 pixels without horizontal overflow. Verified pagination, search, opening and closing detail, and pending filtering |
| Static and diff review | TypeScript project check passed. Targeted PHPStan passed on seven new PHP files, PatientService and RolePermissionMatrixSync. PHP syntax and Git whitespace checks passed. Both translation files contain all checked panel labels |

The in-memory tests did not migrate or seed a persistent database. Deployment still requires the migration, permission catalog sync and explicit `clinic.patient_duplicate_reviews.view`, `.create` and/or `.update` grants for the intended staff. No persistent grants were changed. PostgreSQL, authenticated end-to-end browser testing and native-language review were not performed. Stop at 175.

## Checkpoints

The owner accepted the SQLite scope on 31 December 2026. PostgreSQL verification, authenticated end-to-end browser testing, native-language review and deployment remain outside this sign-off.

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
- 19 Delete / restore is N/A by owner decision to retain review evidence.
- [x] 20 Localization
- 21 Exports is N/A by owner decision to protect patient pairs and notes.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close
