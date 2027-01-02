# 178 patient_tooth_events | Closed on SQLite | 31 December 2026

R3.1 · S04 Examinations, findings and diagnoses · M · Working days 328–329 · Protected

**Owner acceptance, 31 December 2026.** The owner wrote “Accept and close 178 on SQLite”. Table 178 is closed for the in-memory SQLite scope documented below.

**Written approval, 31 December 2026.** The owner replied “Approve 178 as recommended”. Decisions 1–7 and all 11 definitions below are accepted for SQLite. The missing final sign-off for teeth remains separate.

## Existing work at inspection, before implementation

- The [tooth status catalog](../../app/Services/ToothStatusCodes/ToothStatusCodeCatalog.php#L99) checks whether an event uses a code before allowing archival. The [status migration](../../database/migrations/findings/2026_12_17_160000_create_tooth_status_codes_table.php) makes the code unique and limits it to 40 characters. The [existing seeder](../../database/seeders/ToothStatusCodes/ToothStatusCodeSeeder.php) supplies inactive candidates. No code and label pairs are currently approved in [reviewed_labels](../../config/tooth-status-codes.php).
- The [catalog test](../../tests/Feature/ToothStatusCodeAccessTest.php#L174) creates and drops a two-column stand-in called `patient_tooth_events` and also exercises a malformed schema. It will collide with a real migration. Preserve both guard tests using the actual table for normal coverage and an isolated fixture for malformed schema coverage.
- The app already has a 52-tooth catalog, numbering and translation support, examinations and findings, treatment sessions, session procedures and procedure-tooth links. [Examinations](../../app/Enums/ExaminationStatus.php) can be draft, signed or amended. A [signed procedure](../../app/Enums/SessionProcedureStatus.php) can subsequently be marked entered in error.
- The development schema provides examination keys for clinic plus patient and clinic plus branch. A procedure has a clinic and session ID. Its patient and branch come through `treatment_sessions`. A clinic-only procedure FK cannot enforce these two matches.
- No production migration, model, event route, controller, policy, permissions, Form Request, event service, factory, event seeder, React timeline, current odontogram calculation or event-specific suite was found. No downstream table is listed. Keep all existing source and catalog implementations.

## Legacy check

No matching table or equivalent patient tooth history was found in the migrations, application code or either local SQLite schema at `D:\dental\dentalMIS\database\database.sqlite` and `p03_dev.sqlite`. There are no matching legacy fields to import. The legacy RBAC seeder mentions `clinical.dental_chart.manage`. This is a permission only. External databases were not inspected.

The separate design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` lists the same 11 names at line 1457. It requires tooth_id, allows a nullable 50-character status and allows a nullable recorder. Use the current sheet’s optional tooth, required 40-character status and required recorder.

## Dependencies

Read-only inspection of the new application's SQLite schema confirmed all seven parents. No `patient_tooth_events` table exists there.

| Parent | Rows | Recorded scope |
|---|---:|---|
| [clinic_branches](Dental-MIS-v5.1-CRUD-inspection.md#L1095) | 2 | Table 029 accepted on SQLite, 7 December. PostgreSQL deferred. |
| [clinics](../../P05-module-review.md#L345) | 2 | Owner signed off 5 December. PostgreSQL excluded. |
| [examinations](examinations-072-step1-inspection-2026-12-17.md#L163) | 0 | Table 072 closed on SQLite, 17 December. The closure entry supersedes the earlier pending review. |
| [patients](Dental-MIS-v5.1-CRUD-inspection.md#L1500) | 6 | Table 049 accepted on disposable SQLite, 7 December. |
| [session_procedures](session-procedures-079-step1-inspection-2026-12-20.md#L207) | 0 | Table 079 closed on SQLite, 20 December. |
| [teeth](laboratory-case-teeth-152-step1-inspection-2026-12-29.md#L11) | 52 | No final owner sign-off found. [Table 085](invoice-item-teeth-085-step1-inspection-2026-12-21.md#L47) had explicit approval to proceed with that gap. Request the same limited decision here. |
| [users](Dental-MIS-v5.1-CRUD-inspection.md#L745) | 11 | SQLite sign-off recorded. Users are global. Validate current branch membership. |

Additional references proposed for integrity are [tooth_status_codes](tooth-status-codes-071-step1-inspection-2026-12-17.md#L140), closed on SQLite but empty in development, and [procedure_teeth](procedure-teeth-080-step1-inspection-2026-12-20.md), also empty. No clinical labels will be approved or activated by this work.

## Eleven approved definitions

| Column | Type | Required | Proposed rule |
|---|---|---|---|
| id | BIGINT identity | Yes | PK, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id, from authorized clinic |
| patient_id | BIGINT | Yes | (clinic_id, patient_id) references patients(clinic_id, id) |
| tooth_id | BIGINT | No | FK teeth.id. NULL is patient-level history only. |
| event_type | VARCHAR(40) | Yes | Controlled event type, derived from source |
| tooth_status_code | VARCHAR(40) | Yes | Proposed additional FK to tooth_status_codes.code |
| examination_id | BIGINT | No | Composite links to examinations by clinic, patient and ID, and by clinic, branch and ID |
| procedure_id | BIGINT | No | (clinic_id, procedure_id) references session_procedures(clinic_id, id). Validate the session’s patient and branch. |
| branch_id | BIGINT | Yes | (clinic_id, branch_id) references clinic_branches(clinic_id, id) |
| recorded_by | BIGINT | Yes | FK users.id, set from the authenticated actor |
| occurred_at | TIMESTAMPTZ | Yes | UTC clinical occurrence, SQLite DATETIME. Tie-break by ID. |

## Recommendations approved on 31 December 2026

1. Accept inspection and proceed on in-memory SQLite despite the missing final `teeth` sign-off. This decision applies to 178 only. It does not close the catalog or grant PostgreSQL acceptance.
2. Confirm all 11 definitions above. Add one migration with the sheet’s combined index on clinic, patient, tooth, examination and procedure, an index for branch and patient chronology, and lookup indexes for source IDs, tooth, status and recorder. Add SQLite guards against update, deletion and replacement. Preserve the existing catalog archive protection using a database guard against archiving a referenced code. Keep platform catalog operations from reading patient event rows across clinics.
3. Proposed event types are `examination` and `procedure`. Require exactly one source per event, although both columns are individually nullable. Accept signed or amended examinations and signed procedures only. Match clinic, patient and branch in service and database checks. Require a procedure-tooth link when a tooth is specified for a procedure. Derive time from examined_at or performed_at. No automatic mapping from findings or procedures to tooth statuses.
4. Only an authorized clinician explicitly submitting an approved status may append an event. Require an active, unarchived status whose code and label match the existing clinical approval configuration. Keep production writes unavailable until such codes exist. Use synthetic reviewed fixtures in tests. A local/testing demo seeder must skip missing approved codes or eligible sources.
5. Keep all events in the timeline. Compute the current odontogram for the authorized patient and branch from the latest eligible event per tooth, ordered by occurred_at then ID. Exclude toothless entries and procedures subsequently entered in error. Keep the recorded status code and event visible when a code becomes inactive. The 11 columns do not snapshot previous catalog labels. For corrections, append a new authorized observation against the corrected signed source. Never edit or remove the original. No draft deletion, standalone reversal or void action is proposed.
6. Add the event model, factory, seeder, default-deny view/create permissions and policy, validated POST, transactional service, signed audit and read-only timeline. Require patient and sensitive-data access and current branch authorization. Reuse the patient screen and existing catalogs. Include patient-scoped search by tooth or status, source/date filters, chronological sorting, pagination, English, Dari and Pashto, RTL and validation, empty, loading and forbidden states. No update, delete, restore or export routes.
7. Test successful creation and audit rollback, direct database protections, source mismatch, unapproved statuses, tenant and branch denial, chronological ties, corrections, voided sources, historical visibility and the catalog guard. Verify the migration on in-memory SQLite, test the UI and review the diff before requesting final acceptance.

## Baseline before implementation

Eight existing PHP suites passed on in-memory SQLite, **61 tests and 1,456 assertions**. These were the schema and access suites for ToothStatusCode, Examination, SessionProcedure and ProcedureTooth.

## Implementation and evidence for owner acceptance, 31 December 2026

| Checkpoints | Evidence |
|---|---|
| 03–05 | The [SQLite migration](../../database/migrations/findings/2026_12_31_211000_create_patient_tooth_events_table.php) adds all 11 fields, composite keys, lookup and chronology indexes and retention triggers. A populated table cannot be rolled back through this migration. The [model](../../app/Models/Patients/PatientToothEvent.php), [factory](../../database/factories/Patients/PatientToothEventFactory.php) and [demo seeder](../../database/seeders/Patients/DemoPatientToothEventSeeder.php) reuse the signed source. The catalog guard now uses a trigger so the platform does not query patient histories. |
| 06–10, 17 | [Routes](../../routes/patients.php) expose GET and POST at `/clinics/{clinic}/branches/{branch}/patients/{patient}/tooth-events`. The [policy](../../app/Policies/PatientToothEventPolicy.php) requires patient, sensitive-data and explicit event view access. A write also requires an explicit create grant and the active dentist responsible for the source. The [request](../../app/Http/Requests/Patients/PatientToothEventRequest.php) accepts one source ID, an optional tooth ID and the status code. The [service](../../app/Services/Patients/PatientToothEventService.php) verifies ownership, clinical review and timing, then appends and audits within one transaction. The [controller](../../app/Http/Controllers/Clinic/Patients/PatientToothEventController.php) journals patient reads. The existing refusal middleware records denials attributable to the clinic. |
| 11–16, 20 | The patient profile links to a [read-only timeline](../../resources/js/pages/clinic/patients/tooth-events.tsx). The [history query](../../app/Services/Patients/PatientToothHistory.php) uses clinic numbering, filters by tooth or status, source and UTC date range, and sorts by clinical time and ID in either direction, ten per page. The current chart is independent of timeline filters. It excludes patient-level events, procedures entered in error and codes whose current label no longer matches the review list. Previously recorded inactive codes with matching reviewed labels remain eligible. The timeline retains all events and shows current catalog names alongside recorded codes. |
| 22–24 | The owner accepted the automated scenarios and browser checks using synthetic records and closed the SQLite scope on 31 December 2026. |

### Verification

- **106 PHP tests passed with 2,424 assertions** on in-memory SQLite across 12 feature suites. The [event tests](../../tests/Feature/PatientToothEventTest.php) cover source checks, approval withdrawal, access grants, clinic and branch isolation, the translated forbidden page, chronology and ties, audit rollback, SQL immutability, absent mutation routes, pagination and demo idempotence. The [procedure tests](../../tests/Feature/ProcedureToothAccessTest.php) cover signing, tooth linkage, voiding and retention. The [catalog tests](../../tests/Feature/ToothStatusCodeAccessTest.php) use real events and a separate malformed schema fixture. The remaining suites cover the related schemas, examinations, session procedures, patient registry, access journal HTTP behavior and permission catalog.
- **29 frontend tests passed** across six Vitest files including [the timeline tests](../../tests/frontend/patient-tooth-events.test.tsx). Coverage includes historical errors, no editing controls, loading, filter validation, reset, empty results and pagination.
- Headless Chrome rendered the page with application CSS, synthetic records and a stubbed Inertia router. English, Dari and Pashto passed at 360 and 1280 pixels. Checks included control bounds, page width, text direction, fixed dental orientation, 52 tooth labels, search, source selection and pagination. All 30 page keys were present once in each translated catalog. These were component checks. Live signed-in browser acceptance and native-language review remain unverified.
- TypeScript `--noEmit` and targeted PHPStan on 12 implementation and integration files passed. Reviewed scoped changes and checked tracked diffs for whitespace errors. Prior unrelated workspace changes were left in place.

### Limits and disposition

No persistent database was migrated or seeded. No permissions were granted. The clinical review configuration remains empty, so clinical creation stays unavailable until a reviewed code and label pair is configured and activated. Synthetic codes were used only in tests. No PostgreSQL, deployment, independent teeth-catalog sign-off or approval of clinical labels is claimed.

## Checkpoint tracker

The owner accepted all 21 applicable checkpoints. Three are N/A for the reasons recorded below.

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
- 18 Update is N/A because corrections append a new event.
- 19 Delete / restore is N/A because evidence is retained.
- [x] 20 Localization
- 21 Exports is N/A because the approved timeline excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Work stopped before table 179, `treatment_plan_item_teeth`.
