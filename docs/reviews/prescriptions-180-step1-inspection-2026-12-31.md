# 180 prescriptions | Closed on SQLite | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · L · Working days 331–334 · Protected

**Owner acceptance, 31 December 2026.** The owner wrote “Accept and close 180 on SQLite”. Table 180 is closed for the verified in-memory SQLite scope. Live signing and printing remain blocked pending prescription items and safety reviews.

**Written approval, 31 December 2026.** The owner wrote “Approve 180 as recommended”. All seven recommendations, including the 14 fields, dentist dependency decision and restricted SQLite scope, are accepted.

## Existing work at inspection, before implementation

- Searches of the new application's migrations, models, routes, controllers, services, policies, configuration, React pages and tests found no prescription record implementation. No `prescriptions`, `prescription_items` or `prescription_safety_reviews` table was present in the development SQLite schema.
- The [document type](../../app/Enums/TemplateDocumentType.php), [template service](../../app/Services/Documents/DocumentTemplates.php), demo template and [template test](../../tests/Feature/DocumentTemplateTest.php) support a prescription document category. They do not issue prescriptions or record clinical review.
- Reuse the [patient scope](../../app/Policies/PatientBranchAccessPolicy.php), [branch membership checks](../../app/Services/Access/BranchMembershipAccess.php), [patient journal](../../app/Services/Patients/PatientAccessJournal.php), [allergy](../../app/Services/Patients/PatientAllergyService.php) and [medication](../../app/Services/Patients/PatientMedicationService.php) workflows, [dentist identity check](../../app/Policies/ExaminationPolicy.php) and signed audit. There is no prescription-specific review decision or item list yet.

## Legacy check

No matching table or equivalent prescribing record was found in the accessible application and migration sources under `D:\dental\dentalMIS` or in either local SQLite schema, `database\database.sqlite` and `database\p03_dev.sqlite`. **Legacy fields to map: none found.** The legacy `database\seeders\RbacSeeder.php` line 166 defines `clinical.prescriptions.manage`, a permission. Private recovery and test storage directories were inaccessible. External databases were not inspected.

The separate design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` at line 1330 lists the same 13 core names. It uses 48 characters for the number and 24 for the status. Use the current sheet's 40 characters for each, plus optional language metadata. No automatic import is proposed.

## Dependencies

Read-only checks confirmed all eight parents in the new development SQLite database. Row counts describe that database only. Approval evidence comes from the linked records.

| Parent | Rows | SQLite evidence |
|---|---:|---|
| [clinic_branches](Dental-MIS-v5.1-CRUD-inspection.md#L1095) | 2 | Table 029 accepted 7 December. |
| [clinics](../../P05-module-review.md#L345) | 2 | Owner signed off 5 December. |
| [dentists](laboratory-cases-148-step1-inspection-2026-12-27.md#L143) | 2 | On 27 December the owner agreed to count dentists as signed off for table 148. [Table 177](appointment-holds-177-reinspection-2026-12-31.md#L40) cites that decision. No independent final table 039 acceptance located. The owner accepted reuse for 180 on 31 December. |
| [examinations](examinations-072-step1-inspection-2026-12-17.md#L163) | 0 | Table 072 closed on SQLite, 17 December. |
| [locales](currencies-locales-sqlite-acceptance-2026-12-07.md) | 3 | Accepted as they are for SQLite, 7 December. |
| [patients](Dental-MIS-v5.1-CRUD-inspection.md#L1500) | 6 | Table 049 accepted on disposable SQLite, 7 December. |
| [treatment_sessions](treatment-sessions-078-step1-inspection-2026-12-20.md#L236) | 0 | Table 078 closed on SQLite, 20 December. |
| [users](Dental-MIS-v5.1-CRUD-inspection.md#L745) | 11 | SQLite sign-off recorded. Users are global. Verify effective membership and clinician identity. |

The branch, patient and dentist tables have unique clinic and ID pairs. Both clinical sources also have unique clinic, branch and ID and clinic, patient and ID combinations. These permit direct compound foreign keys without changing any parent. Allergy and medication tables exist. Empty history must not be interpreted as a completed safety review.

## Approved definitions including authored language

| Column | Type | Required | Approved rule |
|---|---|---|---|
| id | BIGINT identity | Yes | PK, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id, from authorized context |
| branch_id | BIGINT | Yes | Composite FK with clinic_id to clinic_branches |
| patient_id | BIGINT | Yes | Composite FK with clinic_id to patients |
| dentist_id | BIGINT | Yes | Composite FK with clinic_id to dentists |
| examination_id | BIGINT | No | FK to examinations using clinic and ID, plus branch and patient matches |
| session_id | BIGINT | No | FK to treatment_sessions using clinic and ID, plus branch and patient matches |
| prescription_no | VARCHAR(40) | Yes | Nonblank, trim and uppercase, unique within clinic including cancelled records |
| status | VARCHAR(40) | Yes | CHECK and PHP enum, starts as draft |
| prescribed_at | TIMESTAMPTZ | Yes | Clinical time stored in UTC, SQLite DATETIME |
| signed_at | TIMESTAMPTZ | No | UTC server time set by Sign only, at or after prescribed_at |
| signed_by | BIGINT | No | FK users.id, derived from the authenticated prescriber |
| notes | TEXT | No | Sensitive internal notes, restricted detail access only |
| authored_locale_code | VARCHAR(20) | No | Include v5.1 FK to locales.code. Active selection or null. Preserve original language verbatim. |

## Recommendations approved on 31 December 2026

1. Accept inspection and proceed on in-memory SQLite, carrying forward the dentist dependency decision for table 180. Leave standalone dentist acceptance and PostgreSQL outside this decision.
2. Approve all 13 core fields and include nullable `authored_locale_code` for 14 columns total. Translate the interface only. Do not infer the prescriber's language from the viewer or automatically translate medicines, directions or authored text.
3. Add a migration, model, factory and local/testing synthetic draft seeder. Enforce unique keys on `(clinic_id, prescription_no)` and `(clinic_id, id)` for downstream tenant links. Index `(clinic_id, branch_id, patient_id, dentist_id, examination_id)`, branch status and time, and the remaining FK lookups. Keep clinic, branch, patient and number fixed. Either, both or neither clinical source may be supplied. Require each selected source to match the clinic, branch, patient and prescribing dentist, with source-view permission. Reject cancelled sessions. Revalidate source eligibility at signing.
4. Approve the actions below. Enforce transitions in the database and service. No generic status assignment, deletion, soft deletion, restoration or reopening. Keep cancelled and signed records visible. Corrections require a new number. Use a controlled cancellation reason code with actor and time in the signed audit. Never put clinical notes into that audit.
5. Require explicit branch grants for view, create and draft update, with separate sign, cancel and print grants. Default deny, including wildcard grants. Require patient access, sensitive-data permission for clinical detail, and the applicable source, allergy and medication permissions. Only the authenticated active dentist linked to the prescribing employee and assigned to that branch may sign or cancel an issued prescription. Lock and recheck the record in a transaction. Derive signer and time on the server. Audit every successful change and print, and roll back changes if auditing fails. Omit notes from lists, search, URLs, logs, exception details, audit values and printed output.
6. Implement signing and print checks with a closed default. Require at least one valid item, a documented review covering current allergies, medications and the current item set, and no unresolved blocking finding. Missing or stale evidence must block signing. The later item and safety-review tables are absent. For 180, allow draft creation, draft updates and cancellation. Exercise successful signing, cancellation after signing and printing with controlled test fixtures only. Do not create the later tables, accept a client review flag, or enable live issuance in 180. Permit printing only from a freshly authorized signed record with its issued content intact. Escape authored text, use private no-store responses, identify patient, prescriber, number and signing time, and block printing cancelled prescriptions. No bulk export.
7. Provide a branch-scoped React list with search, sort, filters, pagination, named actions, loading, empty, validation and denied states, and English, Dari and Pashto labels. Show why signing and printing are unavailable. Test RTL, audit rollback, tenant and branch isolation, source mismatch, number uniqueness, signer identity, signature retention, missing review evidence, stale edits, invalid transitions, immutability and print restrictions. Review the diff and request separate closure.

### State and action matrix

| Current state | Named action | Result | Conditions |
|---|---|---|---|
| New | Create draft | draft | Both signature fields null |
| draft | Save draft | draft | Authorized editable fields only. Invalidate outdated review evidence. |
| draft | Sign | signed | Verified prescriber and complete item and safety evidence. Set both signature fields atomically. |
| draft | Cancel draft | cancelled | Authorized cancellation, both signature fields remain null |
| signed | Print | signed | Read-only, authorized and audited, issued content only |
| signed | Cancel signed prescription | cancelled | Prescriber only. Preserve both signature fields and all issued content. |
| cancelled | View history | cancelled | Terminal. No edits, reissue or print. |

All other transitions are rejected. A signed prescription permits no content edits. Retain the original record and distinguish a cancelled draft from a cancelled signed prescription by its preserved signature pair.

## Baseline before implementation

**76 tests passed with 1,780 assertions** on in-memory SQLite before implementation. Ten existing suites covered Examination, TreatmentSession, PatientAllergy and PatientMedication schema and access, plus DentistTest and DocumentTemplateTest. These results establish the dependency baseline only.

## Implementation accepted on SQLite, 31 December 2026

| Checkpoints | Evidence |
|---|---|
| 03–05 | The [migration](../../database/migrations/prescriptions/2026_12_31_230000_create_prescriptions_table.php) creates 14 columns, tenant and clinical source FKs, per-clinic number uniqueness, indexes, signature checks and SQLite retention triggers. A populated rollback is refused. The [model](../../app/Models/Prescriptions/Prescription.php) hides and encrypts notes. The [factory](../../database/factories/Prescriptions/PrescriptionFactory.php) and [demo seeder](../../database/seeders/Prescriptions/DemoPrescriptionSeeder.php) produce drafts only. The local/testing seeder skips missing demo patients or authorized prescribers. |
| 06–10 | The [request](../../app/Http/Requests/Prescriptions/PrescriptionRequest.php) accepts only fields for the named action. The [policy](../../app/Policies/PrescriptionPolicy.php) checks patient access and explicit grants. Wildcards exclude all six prescription permissions. The [service](../../app/Services/Prescriptions/PrescriptionService.php) verifies branch, patient, source links, assignment and version in a transaction. The [controller](../../app/Http/Controllers/Clinic/Prescriptions/PrescriptionController.php) journals detail reads. Changes and authorized print requests produce signed audit records without notes or item text. |
| 11–18, 20 | The Clinical sidebar opens the [React workflow](../../resources/js/pages/clinic/prescriptions/index.tsx) via [branch routes](../../routes/prescriptions.php). Search by patient or prescription number, filter by state, sort by time or number, and page ten rows at a time. Authorized users can open details, create, edit and cancel drafts. Internal notes load only on demand. The interface preserves authored language and supports English, Dari and Pashto. |
| 22–24 | The [feature suite](../../tests/Feature/PrescriptionTest.php) and [frontend tests](../../tests/frontend/prescriptions.test.tsx) cover synthetic acceptance scenarios. The owner accepted the documented evidence and closed the SQLite scope on 31 December 2026. |

### Signing and printing

The [evidence provider](../../app/Services/Prescriptions/PrescriptionEvidence.php) returns unavailable in the application. No request parameter, permission or seed data enables live signing or printing. Only the test suite injects synthetic evidence. The [safety checks](../../app/Services/Prescriptions/PrescriptionSafety.php) compare the review against the draft revision, ordered items, allergies and medication history. They reject missing items, blockers, stale evidence and the wrong prescriber. A signed audit entry binds the issued items to the prescription. A [separate print document](../../resources/js/pages/clinic/prescriptions/print-prescription.ts) renders whitelisted data as text after authorization and signature verification. Cancellation retains issued content and the original signature.

Implementation choices include UTC entry and display, a 5,000-character limit on internal notes, an active branch assignment for the prescriber and a review by that same signer in the test contract. The cancellation codes are `duplicate`, `entered_in_error`, `replaced` and `no_longer_needed`. A later integration must supply reliable scoped items and review evidence before enabling issuance. No downstream tables were created.

### Verification

- **97 PHP tests passed with 2,220 assertions** on in-memory SQLite across 13 PHP suites. Coverage includes migration replay, retained rows, normalization and uniqueness, signed audit and rollback, stale drafts, invalid actions, clinic and branch denial, source mismatch, changed safety inputs, signature preservation and print integrity.
- **72 frontend tests passed** across seven Vitest files. Headless Chrome exercised the page with application styles, synthetic data and mocked HTTP and Inertia calls. English, Dari and Pashto passed at 360 and 1280 pixels for page width, direction, dialog bounds, detail, blocked signing, draft edits, creation and pagination. A stubbed print call verified text-only rendering, exclusion of internal notes and frame cleanup in all three languages. All 71 checked translation keys occurred once in both translated catalogs.
- TypeScript `--noEmit` and targeted PHPStan on 13 PHP files passed. Reviewed scoped changes and checked tracked diffs for whitespace errors. Prior unrelated workspace edits were preserved.

### Scope limits

No persistent database migration, permission sync, role grants, deployment or production seed was performed. PostgreSQL, live clinical issuance, physical printer output, an authenticated end-to-end browser session and native-language review are outside this evidence. Stop before table 181.

## Checkpoint tracker

The owner accepted all 22 applicable checkpoints. Two are N/A for the reasons recorded below.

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
- 19 Delete / restore is N/A because every state, including draft, is retained.
- [x] 20 Localization
- 21 Exports is N/A because general export is excluded.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Work stopped before table 181, `prescription_items`.
