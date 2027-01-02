# 182 prescription_safety_reviews | Closed on SQLite | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · M · Working days 337–338 · Protected

**Approved for implementation on SQLite.** The owner wrote “Approve 182 as recommended” on 31 December 2026. This covers the conditional allergy link, decision reason, context fingerprint and actions below. The owner accepted the completed work in writing on 31 December 2026 with “Accept and close 182 on SQLite”.

## Existing work and gaps at inspection

- The new app has no dedicated safety-review migration, model, factory, seeder, policy, permissions, request, controller, route, persistence service, React list or editor. No downstream table is listed.
- [PrescriptionEvidence](../../app/Services/Prescriptions/PrescriptionEvidence.php) already reads ordered items. Its availability flag is false and its review method returns null. [PrescriptionSafety](../../app/Services/Prescriptions/PrescriptionSafety.php) checks the signing clinician, review time, blocker count and a fingerprint covering the draft revision, ordered items, allergies and medications. The revision includes the latest item mutation. The [signing service](../../app/Services/Prescriptions/PrescriptionService.php) verifies this evidence before recording a signature.
- Reuse the [prescription policy](../../app/Policies/PrescriptionPolicy.php), [branch routes](../../routes/prescriptions.php), [React prescription workflow](../../resources/js/pages/clinic/prescriptions/index.tsx) and [item workflow](../../resources/js/pages/clinic/prescriptions/items.tsx). The existing screen uses a general availability flag. It needs a per-prescription readiness decision backed by a fresh server check when signing.
- The [prescription tests](../../tests/Feature/PrescriptionTest.php) and [item tests](../../tests/Feature/PrescriptionItemTest.php) substitute synthetic decisions. They provide no persistent reviewer evidence. Keep issuance blocked unless the real workflow verifies a current decision.

## Legacy check

Searched application code, migrations, seeders, routes, React and reference source files under `D:\dental\dentalMIS`. Read-only table and column inspection covered `database\database.sqlite` (11 tables) and `database\p03_dev.sqlite` (47 tables). Neither contained a matching review table or equivalent. **No legacy fields were found to map.** The legacy `database\seeders\RbacSeeder.php` line 166 contains the permission `clinical.prescriptions.manage`. External databases were not inspected.

The separate design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` at line 1374 lists the same nine field names. It permits a null allergy reference, uses 50 characters for warning type and 24 for review status. Keep the current sheet's 40-character lengths. Adopt the catalog's nullable allergy link with a conditional requirement.

## Dependencies and physical schema

| Parent | Written SQLite evidence | Development SQLite at inspection |
|---|---|---|
| [clinics](../../P05-module-review.md#L345) | Owner sign-off on 5 December 2026 | Present, 2 rows |
| [patient_allergies](patients-057-step1-inspection-2026-12-16.md#L120) | Table 057 closed on 16 December | Present, 0 rows |
| [prescriptions](prescriptions-180-step1-inspection-2026-12-31.md#L5) | Table 180 accepted on in-memory SQLite on 31 December | Migration in source, table absent |
| [users](Dental-MIS-v5.1-CRUD-inspection.md#L745) | SQLite sign-off recorded | Present, 11 rows |

All four declared parents have SQLite acceptance. The existing safety calculation also reads [prescription_items](prescription-items-181-step1-inspection-2026-12-31.md#L5), closed on 31 December, and [patient_medications](patients-058-step1-inspection-2026-12-16.md#L139), closed on 16 December. Items are absent and medications are present with zero rows in the persistent development file. The proposed review table is absent. Replay 180, 181 and 182 in order on in-memory SQLite. No persistent database migration or grant is proposed.

The [prescription migration](../../database/migrations/prescriptions/2026_12_31_230000_create_prescriptions_table.php#L42) and [allergy migration](../../database/migrations/patients/2026_12_16_030000_create_patient_allergies_table.php#L50) both supply unique clinic and ID pairs. These foreign keys alone allow two different patients from the same clinic. Enforce matching patient IDs in both the service and a database guard.

## Nine approved definitions

| Column | Type | Required | Proposed rule |
|---|---|---|---|
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id, derived from the authorized prescription |
| prescription_id | BIGINT | Yes | Composite FK (clinic_id, prescription_id) to prescriptions(clinic_id, id) |
| patient_allergy_id | BIGINT | Conditional change | Composite FK (clinic_id, patient_allergy_id) to patient_allergies(clinic_id, id). Required for allergy warnings only. Null for medication, other and overall review entries. Never fabricate an allergy. |
| warning_type | VARCHAR(40) | Yes | Controlled values allergy, medication, other, overall |
| finding_text | TEXT | Yes | Original warning or explicit overall review summary. Restricted clinical text. |
| review_status | VARCHAR(40) | Yes | Controlled values pending, resolved, overridden, completed |
| reviewed_by | BIGINT | Conditional | FK users.id. Null while pending, otherwise authenticated prescriber. |
| reviewed_at | TIMESTAMPTZ | Conditional | Null while pending, otherwise server UTC decision time. SQLite DATETIME. |

### Two approved additions for 11 columns total

| Column | Type | Purpose |
|---|---|---|
| decision_reason | TEXT nullable | Require a nonblank reason for resolution or override. Keep the original finding intact. Leave null on pending warnings and overall completion. |
| context_fingerprint | CHAR(64) required | Store the server-computed fingerprint for the reviewed context. Compare against freshly computed evidence. Never recreate the stored decision from current data at signing. |

## Approved recommendations

1. Accept inspection and proceed on disposable SQLite. Approve the nine definitions above with the conditional allergy link and the two additions. Add the requested index on `(clinic_id, prescription_id, patient_allergy_id, reviewed_by)`, lookup indexes for allergy and reviewer, and a prescription/status lookup. Use a migration, model, factory and local/testing synthetic data. Never seed a decision that enables issuance.
2. Use named actions and enforce valid state and field combinations with PHP enums, SQLite checks and retention triggers. Only draft prescriptions permit new warnings or decisions. A pending warning can be resolved or overridden once. Require a separate override grant and reason. Keep findings, source links and completed decisions immutable. Record corrections as new evidence. No deletion, replacement, restoration or general export.
3. Require explicit view, create and update grants, effective clinic and branch access through the parent, patient and sensitive-data access, and applicable item, allergy and medication permissions. Authorized staff may document pending warnings. Only the active assigned prescriber may decide warnings or complete the review. The reviewer must match the signer. Derive identity and timestamps on the server. Keep the allergy ID, findings, reasons and fingerprints out of logs, audit values, URLs and exception reports. Audit each successful action by ID and action in the same transaction.
4. Require the clinician to inspect the ordered items, allergy history and medication history and explicitly complete an overall review, even when no warnings are recorded. Empty histories alone cannot clear a prescription. A pending warning blocks completion. A changed context requires fresh assessment, including any earlier unresolved warnings. Keep previous evidence visible. Refuse stale submissions. A new warning after completion invalidates the earlier completion even when the item and history fingerprint is unchanged. Require a new completion after decisions.
5. Connect verified decisions to the existing signing service. Recheck the authorized parent, clinician, nonempty valid items, latest overall completion, matching fingerprint, warning decisions and absence of blockers within the signing transaction. Missing, stale, incomplete or conflicting evidence must block signing. A reasoned override addresses only the specific warning. Keep existing print restrictions for signed, intact prescriptions and block cancelled prescriptions. Do not automatically sign, print, infer safety, generate clinical advice or claim automated interaction detection. No production rollout is included.
6. Extend the existing prescription screen with the review list, form, named decisions, search, sorting, filtering, pagination and localized English, Dari and Pashto states. Keep clinical searches local to the authorized prescription. Preserve original clinical text. Test RTL, field validation, loading, empty and denied states.
7. Test the SQLite migration, same-patient constraints, cross-clinic and unauthorized branch denial, creation and decisions, override reasons and grants, stale evidence, no-warning completion, invalid transitions, audit rollback and redaction, signed history retention, and signing/printing integration. Review changes and record results before seeking final acceptance.

### Approved actions

| Action | Entry and outcome | Effect on signing |
|---|---|---|
| Record warning | New allergy, medication or other entry starts pending | Blocks signing and invalidates earlier completion |
| Resolve | Pending to resolved, with clinician, UTC time and reason | Requires a fresh overall completion |
| Override | Pending to overridden, with extra grant, clinician, UTC time and reason | Requires a fresh overall completion |
| Complete review | Append an overall completed entry with explicit summary, reviewer, UTC time and current fingerprint | Eligible only while all checks continue to pass |
| View history | Any retained state, including signed and cancelled parents | No state change |

## Baseline

**49 tests passed with 1,110 assertions** on in-memory SQLite before implementation. Six existing feature suites covered prescriptions, prescription items, allergy schema and access, and medication schema and access. These results establish the dependency baseline only.

## Implementation and verification · 31 December 2026

**Accepted and closed on in-memory SQLite.** No persistent schema, role grant or patient record was changed.

- **03–05** · The [migration](../../database/migrations/prescriptions/2026_12_31_232000_create_prescription_safety_reviews_table.php) creates 11 columns and four indexes. Composite references and a same-patient guard reject mismatched allergy links. SQLite rejects replacement, deletion, invalid origins and repeat decisions. The [model](../../app/Models/Prescriptions/PrescriptionSafetyReview.php) encrypts findings and reasons and hides sensitive fields from default serialization. The [factory](../../database/factories/Prescriptions/PrescriptionSafetyReviewFactory.php) and [demo seeder](../../database/seeders/Prescriptions/DemoPrescriptionSafetyReviewSeeder.php) produce pending warnings only.
- **06–10, 17–18** · [Routes](../../routes/prescriptions.php), [request](../../app/Http/Requests/Prescriptions/PrescriptionSafetyReviewRequest.php), [policy](../../app/Policies/PrescriptionSafetyReviewPolicy.php) and [service](../../app/Services/Prescriptions/PrescriptionSafetyReviewService.php) scope reads and writes to the authorized parent. Four explicit grants exclude wildcard assignment. Completion requires create and update. Overrides require update and override. Only the assigned prescriber may decide or complete. Reads use the patient access journal. Action audits contain no clinical values. Failed audit writes roll back changes.
- **Signing** · [Evidence](../../app/Services/Prescriptions/PrescriptionEvidence.php) checks signed audit events and requires the last entry to be an overall completion. [Safety checks](../../app/Services/Prescriptions/PrescriptionSafety.php) reuse item validation, verify signer and time, and compare the stored fingerprint against the draft, ordered items, allergies and medications inside the signing transaction. The review form version additionally covers warning and decision changes. Deciding an older pending warning records the newly assessed context while retaining the original finding. New warnings always require another completion. Review is manual and provides no automated interaction detection.
- **11–16, 20** · The [review screen](../../resources/js/pages/clinic/prescriptions/safety-reviews.tsx) shows current evidence and retained decisions. Search, status filter, order and five-row pagination run locally. The parent refreshes readiness after returning. All 55 checked review and validation keys were present once in each Dari and Pashto catalog. Clinician-authored text stays in its original language.
- **22–23** · [Nine new SQLite feature tests](../../tests/Feature/PrescriptionSafetyReviewTest.php) passed with 306 assertions. The broader run including those tests passed **114 tests with 2,772 assertions across 15 suites**. It covered authorization and isolation, conditional allergy references, stale evidence, signatures, printing, retention, invalid transitions, rollback, redaction and synthetic seeding. [Seven new UI tests](../../tests/frontend/prescription-safety-reviews.test.tsx) were included in **86 passing tests across nine Vitest suites**. TypeScript, targeted PHPStan, syntax checks on 26 PHP files and scoped Git whitespace checks passed. Reviewed tracked edits and untracked sources against the intended changes.
- **Browser checks** · Headless Chrome exercised the React prescription dialog with application CSS and fixture responses at 360 and 1280 pixels in English, Dari and Pashto. All six cases passed direction and bounds checks, pagination, search, resolution, allergy warning creation, completion and return to an enabled sign action. Live end-to-end testing, native-language review, PostgreSQL and deployment remain outside this verification.
- **24** · Owner accepted the recorded evidence and closed 182 on SQLite on 31 December 2026. No work on 183.

## Tracker

All 22 applicable checkpoints were accepted. Two exclusions are documented below.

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
- N/A 19 Delete / restore — protected evidence is retained.
- [x] 20 Localization
- N/A 21 Exports — no general clinical export is authorized.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Signed off by the project owner on 31 December 2026. Stopped before table 183.
