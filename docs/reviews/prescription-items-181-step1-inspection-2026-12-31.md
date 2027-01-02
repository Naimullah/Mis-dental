# 181 prescription_items | Closed on SQLite | 31 December 2026

R3.1 · S06 Prescriptions, safety and patient documents · M · Working days 335–336 · Protected

**Owner acceptance, 31 December 2026.** The owner wrote “Accept and close 181 on SQLite”. Table 181 is closed for the verified in-memory SQLite scope. Live signing and printing remain blocked pending verified safety reviews.

**Written approval, 31 December 2026.** The owner wrote “Approve 181 as recommended”. All seven recommendations are accepted for in-memory SQLite, including the text correction and the separate quantity unit.

## Existing work at inspection, before implementation

- No dedicated item migration, model, factory, seeder, policy, permissions, route, request, controller, service, React list or editor was found in the new application. The [existing routes](../../routes/prescriptions.php) and [React workflow](../../resources/js/pages/clinic/prescriptions/index.tsx) handle the parent prescription.
- The [parent migration](../../database/migrations/prescriptions/2026_12_31_230000_create_prescriptions_table.php#L42) provides the unique key on clinic and ID required for the tenant foreign key. Its states are draft, signed and cancelled. Reuse the [patient and branch scope](../../app/Services/Prescriptions/PrescriptionService.php) and the [prescriber identity check](../../app/Policies/PrescriptionPolicy.php).
- [PrescriptionEvidence](../../app/Services/Prescriptions/PrescriptionEvidence.php) currently returns no live items or review. [PrescriptionSafety](../../app/Services/Prescriptions/PrescriptionSafety.php) fingerprints ordered items with the draft revision, allergies and medications. Its current minimum fixture fields are medicine name, dose and frequency. The [print renderer](../../resources/js/pages/clinic/prescriptions/print-prescription.ts) expects a textual name and renders item values as text. [Existing tests](../../tests/Feature/PrescriptionTest.php) use synthetic item data.
- The [inventory unit seeder](../../database/seeders/Reference/MeasurementUnitSeeder.php) covers several dimensions, including length and packaging. It supplies no prescriber-approved list of medication units. No new dependency on inventory or currency tables is assumed.

## Legacy check

Searched application code, migrations, seeders, routes, React and reference source files under `D:\dental\dentalMIS`. Checked table names and relevant column names in both local SQLite schemas using read-only connections. The 11 tables in `database\database.sqlite` and 47 in `database\p03_dev.sqlite` yielded no matching prescription item table or equivalent. **No legacy item fields were found to map.** The legacy `database\seeders\RbacSeeder.php` line 166 contains the permission `clinical.prescriptions.manage`. External databases were not inspected.

The separate design catalog `D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` at line 1353 contains all 11 sheet names. It defines a required `VARCHAR(220)` medicine name, required 150-character dose and frequency, optional strength (100), route (80), duration (100), quantity (80 characters) and instructions. It contains no monetary field. The current sheet is the proposed basis for lengths and required fields except for the explicit correction below.

## Parent sign-off and migration order

| Dependency | Written evidence | Development SQLite |
|---|---|---|
| [clinics](../../P05-module-review.md#L345) | Owner sign-off recorded 5 December 2026 | Present, two rows |
| [prescriptions](prescriptions-180-step1-inspection-2026-12-31.md#L5) | Table 180 accepted and closed for in-memory SQLite on 31 December 2026 | Migration exists in source. Table absent from the persistent development database. |

Both dependencies have SQLite acceptance. The development file also lacks `prescription_items` and `prescription_safety_reviews`. Run the migration chain with 180 before 181 on disposable in-memory SQLite. No persistent migration, permission sync, deployment or PostgreSQL acceptance is proposed.

## Eleven approved core definitions

All 11 columns are required. No deletion marker or timestamp columns are proposed.

| Column | Proposed type | Recommendation |
|---|---|---|
| id | BIGINT identity | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | FK clinics.id, derived from the authorized parent |
| prescription_id | BIGINT | Composite FK (clinic_id, prescription_id) to prescriptions(clinic_id, id) |
| medicine_name_snapshot | **VARCHAR(220)** | Correct the sheet's NUMERIC(19,4) money classification. Preserve the clinician's original name as sensitive text. |
| strength | VARCHAR(160) | Required, validate strength and unit format |
| dose | VARCHAR(160) | Required, validate amount and unit format |
| route | VARCHAR(160) | Required, explicit administration route |
| frequency | VARCHAR(40) | Required, validate the frequency expression |
| duration | VARCHAR(160) | Required, validate duration and time unit |
| quantity | NUMERIC(18,4) | Positive exact decimal, up to 14 integral digits and four fractional digits. Reject excess precision. Use integer ten-thousandths on SQLite to preserve precision without floats. |
| instructions | TEXT | Required, preserve authored clinical text |

**Approved addition.** Add a twelfth required column `quantity_unit VARCHAR(40)` to retain the dispensing unit with the quantity. A dose unit cannot reliably supply this information. Validate unit text separately, keep it in the reviewed item content and display quantity with its unit. This adds no new parent table.

## Recommendations approved on 31 December 2026

1. Accept inspection and proceed on disposable in-memory SQLite with the parent migration first. Approve the 11 core definitions above, specifically the textual medicine name, plus the required dispensing unit for 12 columns total. Treat currency rounding as N/A because no price or money is stored. Verify exact decimal round trips and rejection of invalid precision instead.
2. Add the migration, model, factory and local/testing synthetic seed data. Index `(clinic_id, prescription_id)`. Enforce fixed row identity and parent, restrictive foreign keys, draft-only insert and update, and rejection of delete and replacement in SQLite. Retain all rows when prescriptions are signed or cancelled. No routine draft deletion, restoration or export.
3. Require explicit item view, create and update grants, parent and sensitive-data access and effective branch membership. Scope all item requests through the visible parent and patient. Require the active assigned prescriber and parent draft-edit rights for writes. Lock and recheck the parent in a transaction, reject stale edits and audit changes by ID and action. Exclude clinical content from logs, audit values, URLs and exception reports.
4. Validate required text, lengths, quantities, units, dose, frequency and duration. Keep formatting checks separate from clinical review. Preserve authored text without automatic medication translations. Do not invent clinical dosing rules or treat inventory precision as clinical approval.
5. Connect persisted items in stable ID order to the existing evidence reader. Ensure edits invalidate stale review evidence, including changes to the quantity unit. Keep live signing and printing blocked until table 182 supplies verified safety reviews. This work does not implement 182.
6. Add the item list and form to the parent workflow. Include authorized search without clinical terms in URLs, sorting, filtering, pagination, English, Dari and Pashto interfaces, RTL and validation, loading, empty and denied states. Keep signed and cancelled history read-only.
7. Test successful audited creates and edits, rollback on audit failure, tenant and branch denial, wrong prescriber, mismatched parent, stale edits, SQL retention, precision boundaries, safe search, item ordering and continued issuance blocking. Review the diff, record results and obtain separate owner acceptance.

## Baseline before implementation

The existing [prescription suite](../../tests/Feature/PrescriptionTest.php) passed **10 tests with 219 assertions** on in-memory SQLite. This baseline covered the parent workflow only.

## Implementation accepted on SQLite, 31 December 2026

| Checkpoints | Evidence |
|---|---|
| 03–05 | The [migration](../../database/migrations/prescriptions/2026_12_31_231000_create_prescription_items_table.php) creates 12 required fields, the clinic and composite prescription FKs, and the clinic/prescription index. SQLite triggers prevent replacement, reparenting, deletion and writes outside draft status. Rollback refuses populated history. The [model](../../app/Models/Prescriptions/PrescriptionItem.php) hides all clinical fields by default and maps exact integer ten-thousandths to decimal strings. The [factory](../../database/factories/Prescriptions/PrescriptionItemFactory.php) and [demo seeder](../../database/seeders/Prescriptions/DemoPrescriptionItemSeeder.php) support synthetic drafts. The seeder skips missing grants and ineligible parents. |
| 06–10 | The [request](../../app/Http/Requests/Prescriptions/PrescriptionItemRequest.php) validates item fields and version. The [policy](../../app/Policies/PrescriptionItemPolicy.php) checks explicit item grants, patient visibility, branch access and parent rights. Only the assigned active prescriber with draft-edit rights can write. The [service](../../app/Services/Prescriptions/PrescriptionItemService.php) rechecks the locked parent and version, journals reads and signs ID-only change audits in the same transaction. The [controller](../../app/Http/Controllers/Clinic/Prescriptions/PrescriptionItemController.php) exposes GET, POST and PUT under the [parent routes](../../routes/prescriptions.php) with private, no-store responses. |
| 11–18, 20 | Open a prescription in the Clinical section and choose **Prescription items**. The [React panel](../../resources/js/pages/clinic/prescriptions/items.tsx) loads the authorized list for that prescription only. Search by medicine name, filter by route, sort by prescription order, name or newest and page five items at a time. These controls operate locally so clinical terms stay out of URLs. Draft creation and editing use field feedback. Signed and cancelled rows retain historical visibility. |
| 22–24 | [PHP feature tests](../../tests/Feature/PrescriptionItemTest.php) and [React tests](../../tests/frontend/prescription-items.test.tsx) cover synthetic acceptance scenarios. The owner accepted the documented evidence and closed the SQLite scope on 31 December 2026. |

### Integration and limits

- [PrescriptionEvidence](../../app/Services/Prescriptions/PrescriptionEvidence.php) reads persisted items in ID order, including their separate dispensing units. [PrescriptionSafety](../../app/Services/Prescriptions/PrescriptionSafety.php) includes the latest item mutation in the parent revision. Changing a unit and then restoring its original value still invalidates the previous review. Signing and printing require item-view permission in addition to the parent grants. The [print renderer](../../resources/js/pages/clinic/prescriptions/print-prescription.ts) includes the dispensing unit.
- **Live signing and printing remain blocked.** Only tests supply synthetic safety decisions. No table 182 workflow, migration or live review provider was added.
- Quantity is validated and transported as an exact decimal string. Local digits are supported. Currency rounding is N/A because no price or money is stored. Strength, dose and duration require a positive amount and unit. Frequency and unit validation checks format only. Clinical appropriateness and an approved unit vocabulary were not inferred. The sensitive name is stored as the approved text snapshot. Raw clinical values are excluded from audit records and are returned only through authorized item access.
- No persistent database migration, permission sync, role grants, production seed or deployment was performed. PostgreSQL, native-language review, authenticated end-to-end browser testing and physical printing are outside this evidence.

### Verification

- **105 PHP tests passed with 2,466 assertions** on in-memory SQLite across 14 PHP suites. Coverage includes schema replay, exact precision boundaries, local digits, unauthorized roles, cross-clinic and branch denial, incorrect item linkage, stale drafts, invalid review reuse, synthetic signing and cancellation, immutable history, explicit grants, demo idempotence and rollback after audit failure.
- **79 frontend tests passed** across eight Vitest files. Headless Chrome exercised the integrated panel with application CSS, synthetic responses and a stubbed router in English, Dari and Pashto at 360 and 1280 pixels. Dialog direction, control bounds, search, route filtering, pagination, editing, creating and returning to the parent passed. All 39 checked translation keys were present once in each translated catalog.
- TypeScript `--noEmit` and targeted PHPStan on 12 PHP files passed. Reviewed scoped changes, verified the edited files against the intended changes and checked tracked diffs for whitespace errors. Prior unrelated changes remain in the workspace.

## Checkpoint tracker

The owner accepted all 22 applicable checkpoints. The two N/A entries retain their reasons below.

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
- 19 Delete / restore is N/A because all evidence is retained.
- [x] 20 Localization
- 21 Exports is N/A because general export is excluded.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Work stopped before table 182, `prescription_safety_reviews`.
