# 191 patient_branch_request_events | SQLite implementation review | 31 December 2026

R3.2 · S12 Inter-branch referral and transfer · M · Working days 354–355

**Accepted and closed on SQLite · 31 December 2026.** The owner approved implementation with “Approve 191 as recommended” and signed off with “Accept and close 191 on SQLite”. The separate table 190 review still records unfinished verification and an open closure checkpoint.

## Inspection before implementation

No dedicated migration, model, route, service, policy, form request, React page, factory, seed or test for request events was found. The development SQLite schema contains 208 application tables and views. Neither patient_branch_requests nor patient_branch_request_events is installed there.

| Parent | Finding |
|---|---|
| clinics | [Owner sign-off on 5 December](../../P05-module-review.md#L345). Development SQLite has two clinics. |
| users | [Recorded as accepted](appointments-065-step1-inspection-2026-12-17.md#L19) and [confirmed in the appointment events approval](appointment-events-066-step1-inspection-2026-12-17.md#L70). Development SQLite has 11 users. Users are global. A user FK alone cannot establish branch authority. |
| patient_branch_requests | The [190 review](patient-branch-requests-190-step1-inspection-2026-12-31.md) still says approval is pending. Source now includes a [migration with unique (clinic_id, id)](../../database/migrations/patients/2026_12_31_236000_create_patient_branch_requests_table.php#L46), model, policy, [workflow service](../../app/Services/Patients/PatientBranchRequestService.php), [routes](../../routes/patients.php#L130), [screen](../../resources/js/pages/clinic/patients/branch-requests.tsx) and tests. No written closure was located. Confirm acceptance separately. |

The [parent audit hook](../../app/Services/Patients/PatientBranchRequestService.php#L331) already records status changes and draft edits in transactions. The [visibility query](../../app/Services/Patients/PatientBranchRequestService.php#L56) limits rows by clinic and participating branch. Incoming requests become visible after submission. The [expiry sweep](../../app/Services/Patients/PatientBranchRequestService.php#L183) can process several branches when a user opens the request list or takes an action.

## Legacy comparison

Searched migrations, application sources, SQL, frontend and documentation in `D:\dental\dentalMIS`. Read-only metadata inspection covered database/database.sqlite (10 application tables and views), p03_dev.sqlite (46) and four adjacent backups (46 each). No matching event table or transition fields were found. External databases were outside this inspection.

The related patient_branch_access table records grants. Its fields are id, clinic_id, patient_id, branch_id, status, grant_basis, purpose, granted_by_user_id, granted_at, expires_at, revoked_at, revoked_by_user_id, created_at and updated_at. The v4_patient_branch_access stub contains id, created_at and updated_at. Neither establishes historical request decisions. Do not infer events from grants or invent missing actors or timestamps.

## Implemented additive schema

| Column | Type | Rule |
|---|---|---|
| id | BIGINT | Generated primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Required FK clinics.id |
| request_id | BIGINT | Required tenant FK (clinic_id, request_id) to patient_branch_requests(clinic_id, id) |
| actor_user_id | BIGINT | Required FK users.id, derived from the authenticated actor |
| from_status | VARCHAR(24) | Null only on creation |
| to_status | VARCHAR(24) | Required |
| event_type | VARCHAR(40) | Required, validated against the transition |
| reason_code | VARCHAR(80) | Optional sensitive code, never copy the parent free-text reason |
| occurred_at | TIMESTAMPTZ | Required server UTC time, SQLite DATETIME |

Restrict parent deletion. Index clinic_id, request_id and actor_user_id and add (clinic_id, request_id, occurred_at, id) for deterministic pagination. No updated_at or deleted_at. Reject updates, deletion and replacement in SQLite. Validate the status pair, parent status and event order. Use the existing status enum. Add a model, factory and synthetic demo history through the parent workflow.

## Approved decisions

1. Append one event for creation and each actual transition inside the existing parent transaction. Retain the parent audit for draft edits. Roll back the request, event, related grants and audit together on failure. No separate HTTP writer or client-supplied actor, clinic, timestamp or status. Do not fabricate a creation row for pre-existing requests. Mark earlier history unavailable when the first observed event is a later transition.
2. Keep the existing action names and allowed transitions below. For automatic expiry, record the authenticated user who triggered processing and label it automatic. This is system processing under the parent workflow, never a manual decision or an additional grant. Do not change the clinic-wide expiry rule or expand the triggering user's visibility.
3. Require explicit event view permission plus parent request visibility and effective branch membership. Authorize creation internally only through a permitted parent action or its automatic expiry processing. No independent event grants patient access. Reuse parent form validation and validate timeline filters. Deny by default.
4. Keep reason_code null until a controlled vocabulary is approved. Exclude it from normal queries, serialization, logs, audit payloads, exports and search. Record event ID, request ID, actor, time and state change without patient identifiers or narrative text in the event audit.
5. Provide a read-only timeline from the request screen with event, status and date filters, newest-first order, pagination, English, Dari and Pashto labels, RTL and validation, loading, empty and denied states. Test migration replay on disposable SQLite, audit rollback, status integrity, expiry provenance, clinic and branch isolation, sensitive data exclusion, and rejected update, replacement and deletion. No persistent migration or grants.

| Event | From | To |
|---|---|---|
| created | null | draft |
| submitted | draft | submitted |
| accepted | submitted | accepted |
| rejected | submitted | rejected |
| started | accepted | in_progress |
| completed | in_progress | completed |
| cancelled | draft, submitted, accepted or in_progress | cancelled |
| expired | submitted, accepted or in_progress | expired |

## Implementation and verification

- The [migration](../../database/migrations/patients/2026_12_31_236100_create_patient_branch_request_events_table.php) adds the nine columns and four indexes. It checks allowed transitions, the current tenant-scoped parent status, chronological continuity, decision actors and immutable history. The [factory](../../database/factories/Patients/PatientBranchRequestEventFactory.php) supports isolated drafts. The existing [demo seeder](../../database/seeders/Patients/DemoPatientBranchRequestSeeder.php) now generates a creation event through the parent workflow without a second seed pass.
- The [writer](../../app/Services/Patients/PatientBranchRequestEvents.php) runs within the parent transaction. It records the triggering user for automatic expiry. The [policy](../../app/Policies/PatientBranchRequestEventPolicy.php) checks parent action permissions for internal creation. Reading requires the explicit clinic.patient_branch_request_events.view permission and access to the parent request in that branch. Wildcards exclude this permission.
- The [read-only endpoint](../../app/Http/Controllers/Clinic/Patients/PatientBranchRequestEventController.php) exposes actor ID, UTC time and transition metadata. The [timeline](../../resources/js/pages/clinic/patients/request-timeline.tsx) filters by event, resulting status and inclusive UTC dates, newest first with four entries per page. It identifies incomplete history. No reason codes, patient names or free-text reasons are included in event responses.

| Verification | Result |
|---|---|
| In-memory SQLite | 83 tests passed with 1,717 assertions across 12 targeted suites. Includes [20 request and event tests](../../tests/Feature/PatientBranchRequestTest.php), patient access, cross-border approvals, permission catalog and appointment event regressions. |
| Frontend | 123 tests passed across 16 Vitest files including [four timeline cases](../../tests/frontend/patient-branch-request-events.test.tsx). |
| Chrome | English, Dari and Pashto at 360 and 1280 px passed direction, control bounds, filtering and pagination checks using the timeline component, application CSS and simulated HTTP responses. All 35 labels were present exactly once in both translation catalogs. |
| Source review | TypeScript, targeted PHPStan, syntax checks on 14 PHP files and scoped Git whitespace checks passed. Verified tracked and untracked edits including the parent integration. |

An initial route-loading failure occurred before the controller was added. The completed suite passed with the route registered. Tests verified rollback of the grant and request on event audit failure, automatic expiry attribution, absence of duplicate events on draft edits, tenant isolation, and rejection of forged writes and deletion. No persistent database migration, seed, role assignment or backfill was performed. No deployed browser or PostgreSQL verification was performed.

## Tracker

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
- N/A 12 Search. Structured filters only.
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- N/A 18 Update. Events are immutable.
- N/A 19 Delete / restore. Events are retained permanently by this workflow.
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Owner sign-off recorded on 31 December 2026 for SQLite. All 20 applicable checkpoints are complete. Four are N/A for the reasons above. This review ends at table 191.
