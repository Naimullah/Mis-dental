# 078 treatment_sessions | Step 1 inspection | 20 December 2026

Sheet: R1.6, S05 Treatment plans, sessions & procedures, size L (4 days, working days 122-125), **protected** lifecycle (no routine soft delete of signed, posted or evidentiary rows; correction through approved actions; draft deletion only if explicitly approved). Needs: appointments, clinic_branches, clinic_rooms, clinics, dentists, patients, treatment_plans. Used later by: session_procedures (79), treatment_material_usages, prescriptions, patient_documents. Next table after this one: 79 session_procedures (not opened without "Open 79").

Status: Closed on 20 December 2026. 01 to 24 done (19 and 21 N/A).

## Findings

**New app.** No migration, model, route, service, page, factory, seeder, permission or translation for `treatment_sessions` (searched app, database, routes, resources, config, tests, lang and docs). The only hits are two forward references that already expect this table and fail closed until it exists:
- [AppointmentService](../../app/Services/Appointments/AppointmentService.php) lists `treatment_sessions.appointment_id` as a dependent, so an appointment that has a session cannot be archived.
- [ClinicRoomService](../../app/Services/ClinicRooms/ClinicRoomService.php) lists `treatment_sessions.room_id`, so a room that has a session cannot be archived.

The new table must use exactly those two column names. Both forward references stay as they are.

**Legacy app (`D:\dental\dentalMIS`).** No treatment session, visit, procedure or encounter table, model, migration or page. Both SQLite files (`database.sqlite`, 11 tables; `p03_dev.sqlite`, 47 tables) hold only the framework `sessions` table (login sessions, unrelated). Nothing to carry over.

**v5 documentation** (`Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md`) lists the table with the sheet's 13 fields and two differences:

| Field | v5 documentation | Your sheet |
|---|---|---|
| `started_at` | TIMESTAMPTZ NOT NULL | **optional** (a planned session has not started) |
| `status` | VARCHAR(24) | VARCHAR(40) |

I follow your sheet (decision 2). v5 suggests only "scoped clinical workflow, create/read/correct with explicit grants, audit and retention safeguards, no unrestricted CRUD".

**Prerequisites asked to be signed off.**

| Table | State | Keys 078 needs |
|---|---|---|
| `clinics` | present, tested | `id` |
| `clinic_branches` | present; `UNIQUE (clinic_id, id)` | tenant key to the branch |
| `patients` | present; `UNIQUE (clinic_id, id)`; clinical access per branch, closed patients refused | tenant key to the patient |
| `dentists` | present; `UNIQUE (clinic_id, id)`; active status, dated branch assignments; an employee can be linked to a user | tenant key to the dentist; "the signing user is the session's dentist" can be checked |
| `appointments` (065) | closed; `UNIQUE (clinic_id, id)` and `(clinic_id, branch_id, id)`; states pending, confirmed, arrived, in_treatment, completed, cancelled, no_show, expired | a session can point at its appointment inside the same clinic and branch |
| `clinic_rooms` (062) | present; `UNIQUE (clinic_id, branch_id, id)`. **062 stays open on the PostgreSQL blocker**; nothing blocks use on SQLite | a session can point at a room of its own branch |
| `treatment_plans` (076) | closed 20 December; `UNIQUE (clinic_id, id)`, `(clinic_id, branch_id, id)` and `(clinic_id, patient_id, id)`; states draft, proposed, accepted, rejected, in_progress, completed, cancelled, superseded | a session can point at a plan of the same clinic, branch and patient |

I did not re-open the sign-off records of the tables before 064; the migrations, models and tests of all seven exist and pass in the full suite (1478 tests, only the 96 known old-path errors).

**Closest built analogues.** `examinations` (072: draft, signed, amended with signing only by the examining dentist, sensitive notes never audited) and `treatment_plans` (076: a status workflow with append-only history). I follow both, so the rules below are not new ground.

**Gaps the sheet leaves open (these need your decisions):**
1. **Signing needs more columns.** The sheet has only `created_at`. A signed record needs who created it, who signed it and when, and an update time.
2. **The sheet has no "amended" state.** Once a session is `signed` nothing may change, so a mistake in signed notes has no route. The sheet's protected lifecycle asks for "approved correction" (decision 6).
3. **The sheet gives no rule linking a session to its plan and appointment.** A session needs rules for which plan states and appointment states it may link to, and what a plan move does to its sessions (decisions 3 and 4).
4. **Who may do what.** Starting, completing and signing a session is clinical attribution: the session's dentist, not a manager.
5. **Start and end times.** Set by the server at the action (evidence) or typed by the user (decision 5).
6. **Draft deletion.** Allowed only if explicitly approved (decision 8).
7. **The sheet's "update" permission is not enough.** Each state change is a named action (decision 7).

## Proposal

### Columns (the 13 sheet columns plus 4 additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, FK clinics.id; fixed |
| `branch_id` | BIGINT | required, composite FK (clinic_id, branch_id) to clinic_branches; fixed |
| `patient_id` | BIGINT | required, composite FK (clinic_id, patient_id) to patients; fixed |
| `plan_id` | BIGINT | optional, composite FKs (clinic_id, branch_id, plan_id) and (clinic_id, patient_id, plan_id) to treatment_plans; fixed once started |
| `appointment_id` | BIGINT | optional, composite FK (clinic_id, branch_id, appointment_id) to appointments; fixed once started |
| `dentist_id` | BIGINT | required, composite FK (clinic_id, dentist_id) to dentists; fixed once started |
| `room_id` | BIGINT | optional, composite FK (clinic_id, branch_id, room_id) to clinic_rooms |
| `started_at` | UTC text `Y-m-d H:i:s` (TIMESTAMPTZ on PostgreSQL) | optional; set when the session starts |
| `completed_at` | UTC text | optional; set when the session is completed |
| `status` | VARCHAR(40) | required: `planned`, `in_progress`, `completed`, `signed`, `cancelled` (CHECK and PHP enum) |
| `clinical_notes` | TEXT | optional, up to 8000 characters, safe text; **sensitive** |
| `created_at` | UTC text | required, fixed |
| **added** `created_by` | BIGINT | required, FK users; fixed |
| **added** `updated_at` | UTC text | required |
| **added** `signed_at`, `signed_by` | UTC text, BIGINT FK users | both empty until signed, both set once signed |

No `deleted_at` (protected). Keys and indexes: primary key; unique (clinic_id, id), (clinic_id, branch_id, id) and (clinic_id, patient_id, id) so tables 79 onward, prescriptions and patient documents can reference a session with the same clinic, branch and patient; indexes on every foreign key and (clinic_id, branch_id, started_at). Checks tie the times to the state: planned has neither time; in_progress has a start and no end; completed and signed have both with start not after end; cancelled has no end; signed has its signature and nothing else has one. Triggers (SQLite; the migration refuses other databases, as for 064 to 077): starts only as `planned`; clinic, branch, patient, creator and creation time are fixed; every status move other than the table below is refused; a signed or cancelled row never changes; notes lock once signed; no delete. Runs on in-memory SQLite.

### Extra append-only table (not in the roadmap)

`treatment_session_events` (clinic, session, from status, to status, actor, time; first row NULL to planned): the history of each session, written in the same transaction as the move, never changed or deleted. Same pattern as `treatment_plan_events`. It holds no clinical text.

### States and allowed changes (all named actions; every other move is rejected)

| From | Action | To | Rule |
|---|---|---|---|
| (new) | create | planned | patient, dentist, optional plan, appointment and room valid |
| planned | update | planned | change plan, appointment, dentist, room, notes |
| planned | start | in_progress | by the session's dentist; sets `started_at` (server time) |
| in_progress | update | in_progress | notes only |
| in_progress | complete | completed | by the session's dentist; sets `completed_at` |
| completed | update | completed | notes only, until signed |
| completed | sign | signed | by the session's dentist; sets `signed_at` and `signed_by` |
| planned, in_progress | cancel | cancelled | needs the cancel permission; blocked later (table 79) while the session has recorded procedures |

Not allowed: signed or cancelled to anything, completed back to in_progress, planned straight to completed, signing twice, a different dentist signing, any change of clinic, branch, patient or creator, any delete.

## Decisions I recommend (nine questions)

1. **Columns.** The 13 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by` and the append-only `treatment_session_events`. No session number is added (the sheet has none; a session is identified by patient, plan and time).
2. **Follow the sheet over v5.** `started_at` optional, status VARCHAR(40).
3. **Plan link.** A session may link to a plan of the same patient and branch while the plan is `accepted` or `in_progress`; it may **start** only while the plan is `in_progress` (the plan's own start action stays separate and is not triggered by a session). Small additive changes to the closed 076 service and tests, as for 077: cancelling a plan cancels its `planned` sessions in the same transaction and is refused while a session is in progress or completed but not signed; a plan cannot be completed while one of its sessions is planned, in progress or completed but not signed. A session without a plan is allowed (an emergency or unplanned visit).
4. **Appointment link.** Optional; the appointment must be of the same clinic, branch and patient and `arrived` or `in_treatment` to start the session (a `planned` session may link to an earlier state). One open session per appointment (a partial unique index that ignores cancelled sessions). **A session does not change its appointment**; reception or the dentist keeps using the appointment's own actions.
5. **Times.** `started_at` and `completed_at` are set by the server at the action and cannot be typed or edited, so they are evidence. A `planned` session has no scheduled time of its own; the linked appointment holds it.
6. **Signed sessions are final.** No amend state (the sheet has none). A correction is made by a later, separately approved addendum (for example through patient documents or a session addendum table), which I will not build unless you ask. If you want amending now, I would add `amended` and a `treatment_session_note_versions` table as in 072.
7. **Permissions** (all High, branch-scoped, default deny): `clinic.treatment_sessions.view`, `.create`, `.update`, `.progress` (start and complete), `.sign`, `.cancel`. Every action also needs patient view and plan view at the branch when a plan is linked. **Start, complete and sign are only for the session's own dentist** (the user linked to that dentist's employee record); create and update by the permission holders (reception can schedule); cancel by the cancel permission. A manager cannot sign for a dentist. Closed (deceased or merged) patients: everything refused except cancelling a planned session.
8. **Drafts are never deleted.** No row of this table can be deleted; a `planned` session that is no longer wanted is cancelled. (Tell me if you want a planned-only delete.)
9. **Visibility, sensitive notes, screens, seed and folder.**
   - A session is visible and editable only at its own branch, to users with that branch's membership, role and permission.
   - `clinical_notes` is never audited, never in an error message or URL, never in a list row, and every response that carries it is `no-store`; the audit records ids, status and field names only. The dentist and clinical roles with view see it in the detail.
   - A branch workflow page `clinics/{clinic}/branches/{branch}/treatment-sessions` with a sidebar link under Clinical: filters (patient search, dentist, plan, status, date range), sorting, paging, a detail panel and form with one named button per action (Save, Start, Complete, Sign, Cancel), history, Dari and Pashto strings, right to left with text direction `auto` for notes, and validation, empty, loading and access-denied states.
   - A **demo-only** seeder (local and testing): per demo clinic one planned, one in progress and one signed session for the demo patients, dentist, appointments and the in-progress demo plan, with plainly synthetic notes ("Demo ..."), written through the service so audit and history exist.
   - Migration in `database/migrations/treatment/`.
   - PostgreSQL is not built; the waiver is asked at close.

**Sheet tests (Step 6), to be written:** valid create and update succeeds and is audited; linking another clinic's record is rejected (patient, plan, appointment, dentist, room and branch of another clinic); an invalid state change is rejected; another clinic cannot read or change rows; a user without that branch is denied. I add: notes never appear in the audit log, only the session's dentist can start, complete or sign, signed sessions cannot change, and the plan-link rules.

## Open questions for you
1. Approve the 13 sheet columns and the 4 additive ones (`created_by`, `updated_at`, `signed_at`, `signed_by`) and the extra append-only `treatment_session_events`? (1)
2. Follow the sheet over v5 (`started_at` optional, status VARCHAR(40))? (2)
3. Approve the plan-link rules, including the small additive changes to the closed 076 service and its tests? (3)
4. Approve the appointment-link rules, one open session per appointment, and a session not changing its appointment? (4)
5. Approve server-set start and end times? (5)
6. Signed sessions final with no amend state (my recommendation), or add `amended` and a note-versions table now? (6)
7. Approve the six permissions and start, complete and sign only by the session's own dentist? (7)
8. Drafts: no deletion at all (my recommendation), or a planned-only delete? (8)
9. Approve the visibility and sensitive-notes rules, the branch workflow page with sidebar link, the demo-only seeder and the folder `database/migrations/treatment/`? (9)

Nothing has been built, no database was touched and no role was changed. Table 79 was not opened.

## Step 2 approval recorded on 20 December 2026

The owner replied **"Approve as recommended"**. All nine recommendations are approved as written: (1) the 13 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by` and the append-only `treatment_session_events`, no session number; (2) the sheet over v5 (`started_at` optional, status VARCHAR(40)); (3) the plan-link rules, including small additive changes to the closed 076 service and its tests; (4) the appointment-link rules, one open session per appointment, a session never changing its appointment; (5) server-set start and end times; (6) signed sessions final with no amend state; (7) the six permissions, with start, complete and sign only by the session's own dentist; (8) no deletion of any session, a planned session is cancelled; (9) branch-only visibility, notes never audited or listed, the branch workflow page with a Clinical sidebar link, the demo-only seeder and the folder `database/migrations/treatment/`. PostgreSQL is confirmed at close. Checkpoints 01 and 02 are ticked. Step 3 has not started.

## Step 3 evidence | 20 December 2026

Built (additive; shared files touched: the demo seeder list and one 062 test, see below):
- [Migration](../../database/migrations/treatment/2026_12_20_120000_create_treatment_sessions_table.php) with two tables, refusing PostgreSQL; `down()` refuses when either has rows.
  - **`treatment_sessions`**: the 13 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by`; no `deleted_at`, no session number. Composite tenant keys to branch, patient, plan (same clinic and branch, and same clinic and patient), appointment (clinic and branch together), dentist and room (clinic and branch together); unique (clinic, id), (clinic, branch, id) and (clinic, patient, id) for tables 79 onward, prescriptions and patient documents; one non-cancelled session per appointment (partial unique index); indexes on every foreign key, (clinic, branch, started_at) and (clinic, branch, status).
  - **Checks:** status in the five states; notes optional, non-blank, no control characters, at most 8000 characters; UTC time format; the times match the state (planned none, in progress a start only, completed and signed both with start not after end, cancelled no end); a signature (time and user) exists only on a signed session.
  - **Triggers:** starts only as planned; clinic, branch, patient, creator and creation time are fixed; plan, appointment, dentist and room change only while planned; start and end times are set once; only the allowed moves (planned to in progress or cancelled, in progress to completed or cancelled, completed to signed); signed and cancelled rows never change (notes included); no delete.
  - **`treatment_session_events`** (approved extra table): clinic, session, from and to status, actor, time; first row NULL to planned; each row must follow the last one and be an allowed move; no update, no delete; no clinical text.
- [TreatmentSessionStatus](../../app/Enums/TreatmentSessionStatus.php) enum with the allowed moves; [TreatmentSession](../../app/Models/TreatmentPlans/TreatmentSession.php) and [TreatmentSessionEvent](../../app/Models/TreatmentPlans/TreatmentSessionEvent.php) models (notes hidden from serialization; no soft delete; only plan, appointment, dentist, room and notes are mass-assignable); [factory](../../database/factories/TreatmentPlans/TreatmentSessionFactory.php) with plainly synthetic notes and `moved([...], $userId)` that sets the times and signature each state needs and records each event, as the service will.
- [DemoTreatmentSessionSeeder](../../database/seeders/TreatmentPlans/DemoTreatmentSessionSeeder.php): demo-only (local and testing); per demo clinic main branch one planned, one in progress and one signed session for the demo dentist and patient PT-000001, linked to the demo plan TP-DEMO-I2 only when that plan is in progress; no appointment or room; notes are "Demo session note ..." only; idempotent; signed console audit per step without any clinical text; history events written; the batch rolls back if audit fails; listed in `DemoDataSeeder`.

Evidence:
- [TreatmentSessionSchemaTest](../../tests/Feature/TreatmentSessionSchemaTest.php): 7 tests, 198 assertions pass: replay with the exact column list, the unique and partial indexes, factory and populated-rollback refusal; about 40 invalid inserts rejected (non-planned start, times or signature on a planned session, bad notes, bad timestamps, plan, appointment, room, dentist, patient and branch of another clinic, branch or patient, missing keys); times matching each state; every allowed move accepted and every forbidden one rejected; links frozen after planned; start and end times set once; notes open until signing and frozen after; signed and cancelled unchangeable; one open session per appointment (cancelled frees it, signed keeps it); history events ordered, chained, tied to their clinic and append-only; factory and enum rules.
- [TreatmentSessionDemoSeederTest](../../tests/Feature/TreatmentSessionDemoSeederTest.php): 4 tests pass: nothing without demo clinics; idempotent three sessions per clinic with the right history and audit counts and no note text in any audit table; linked to the plan only when it is in progress; rollback on audit failure and presence in the demo list.
- Run on a **copy** of the development database: the new migration applied to the copy only (clean) and the full demo seed created 6 sessions with their history; the foreign-key check found no violation; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 078, permission sync, role sync and the seeders are still pending there).
- Full PHP suite: 1489 tests, 1393 passed, 27976 assertions, **96 errors, all the known old-path failures**, none in 076, 077 or 078. PHPStan and Pint pass on my files; Pint re-ordered an import in the shared `DemoDataSeeder.php`.
- **One existing test changed:** `ClinicRoomAccessTest::test_archiving_checks_later_tables_and_fails_closed_on_unknown_shapes` (062) used a fictional `treatment_sessions` table that now collides with the real one. It now drops the real (empty) tables inside its own test database first and keeps its original checks; no 062 code changed. The real tables get their archive checks in Step 4 (a session blocks archiving its appointment and room).
- Not yet built: validation, permissions, policy, service (including the dentist-only start, complete and sign rules and the plan-link changes to the 076 service), routes, screen (Steps 4 and 5). No role was granted anything; table 79 was not opened.

## Step 3 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, including the one changed 062 test. Step 4 has not started and waits for "Start Step 4".

## Step 4 evidence | 20 December 2026

Built (validation, permissions, policy, service, audit, HTTP and listing, and the approved plan-link changes to the closed 076 service; the screen is Step 5):
- **Permissions** (High, default deny, branch-scoped): `clinic.treatment_sessions.view`, `.create`, `.update`, `.progress` (start and complete), `.sign`, `.cancel`, added to [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). The dentist role's entry in `config/role-permission-matrix.php` gets **view only**, as for plans and items; no role sync was run and nothing else is granted.
- [TreatmentSessionPolicy](../../app/Policies/TreatmentSessionPolicy.php): every action needs patient view, session view and its own permission at the branch. Start, complete and sign are also only for the session's own dentist (the user linked to that dentist's employee record, checked by the service). Linking a plan also needs plan view.
- [Request](../../app/Http/Requests/TreatmentPlans/TreatmentSessionRequest.php): create takes patient, dentist and optionally plan, appointment, room and notes (up to 8000 characters, no control characters; blank space only means no notes); edit takes any of dentist, plan, appointment, room, notes; start, complete, sign and cancel take nothing; any other field or query string is refused, so a typed status, clinic, branch, creator, time or signature is refused.
- [TreatmentSessionService](../../app/Services/TreatmentPlans/TreatmentSessionService.php): one transaction per action with the patient row locked.
  - **Create:** dentist active and assigned to the branch today; plan of the same patient and branch and accepted or in progress; appointment of the same patient and branch, not archived, confirmed, arrived, in treatment or completed, and without another open session; room active at the branch.
  - **Edit:** while planned any of those fields and the notes; once started or completed the notes only; signed and cancelled are refused; an edit that changes nothing is refused.
  - **Start** (session's dentist): dentist still assigned, plan in progress, appointment arrived or in treatment; sets `started_at` by the server. **Complete** (session's dentist): sets `completed_at`. **Sign** (session's dentist): sets `signed_at` and `signed_by`. **Cancel** (cancel permission): planned or in progress; refused later (table 79) while the session has recorded procedures, and refused if `session_procedures` exists with an unknown shape.
  - A deceased or merged patient: everything refused except cancelling. One open session per appointment also holds in the database. SQL errors are replaced by a generic error so no notes leak. Nothing is deleted.
- **Plan-link changes to the closed 076 service** (approved decision 3), in [TreatmentPlanService](../../app/Services/TreatmentPlans/TreatmentPlanService.php) and [its controller](../../app/Http/Controllers/Clinic/TreatmentPlans/TreatmentPlanController.php): cancelling or rejecting a plan cancels its planned sessions in the same transaction and is refused while a session is in progress or completed but not signed; a plan cannot be completed while a session is planned, in progress or completed but not signed. The plan detail also reports `session_counts`, and its cancel, reject and complete abilities follow these rules.
- **Audit:** signed events `treatment_session.created|updated|started|completed|signed|cancelled` with ids, status and field names only; **never the clinical notes**. An audit failure rolls back the write and its history event.
- [Routes](../../routes/treatment-sessions.php) (registered in `bootstrap/app.php`, which also adds the access-denied page for `clinic.treatment_sessions.*`) and [controller](../../app/Http/Controllers/Clinic/TreatmentPlans/TreatmentSessionController.php), under `clinics/{clinic}/branches/{branch}/treatment-sessions`: list, options, detail, create, edit (PUT), start, complete, sign and cancel (PATCH); no delete route. The list searches by patient number; filters patient, dentist, plan, status and date range; sorts by created, started, status or dentist; pages by 10, 25, 50 or 100; and **never contains the notes**. The options give patients by number and, for one patient, the usable plans (with plan view), unused appointments, the branch's dentists and rooms. The detail (`no-store`) shows the notes, history and exactly what the user may do. The list route returns JSON now; the page comes in Step 5.

Evidence:
- [TreatmentSessionAccessTest](../../tests/Feature/TreatmentSessionAccessTest.php): 7 tests, 292 assertions pass (two consecutive runs). They cover: the full lifecycle (reception plans, the dentist starts, edits notes, completes and signs; audited with history and no notes in any audit or history table); plan moves (cancel carries planned sessions, running or completed sessions block cancel, open sessions block completing); bad input and links (about 30 invalid creates, plan, appointment, room and dentist rules, start rules, one open session per appointment and a cancelled one freeing it); listing, search, filters, sort, paging and options; other clinic and branch denial and each permission opening only its own action, and plan view needed to link a plan; only the session's dentist starting, completing and signing while a manager may cancel; closed patients, audit-failure rollback and the table-79 fail-closed cancel.
- Full PHP suite: 1496 tests, 1400 passed, 28307 assertions, **96 errors, all the known old-path failures**, none in 076, 077 or 078. PHPStan and Pint pass on my files (Pint tidied only my own files).
- Decision to note: editing the notes of a started or completed session is allowed to every holder of the **update** permission, as approved ("create and update by the permission holders"); only start, complete and sign are dentist-only. Say so if you want notes edits after the start limited to the session's dentist.
- Not done: the React screen and the list page route (Step 5), Dari and Pashto text, frontend tests. No role beyond dentist view was touched and the development database was not touched. Table 79 was not opened.
- Shared files touched: `Permission.php`, `config/permissions.php`, `config/role-permission-matrix.php`, `bootstrap/app.php`, and the closed 076 service and controller (approved decision 3).

## Step 4 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing and 12 Search are accepted on the evidence above, including the approved plan-link changes to the closed 076 service and the literal reading that every holder of the update permission may edit notes of a started or completed session. Sorting, filtering and paging are built and tested but stay unticked until Step 6. Step 5 (React screen) has not started and waits for "Start Step 5".

## Step 5 evidence | 20 December 2026

Built (the branch workflow screen; checkpoints 16 and 20 wait for the owner):
- **Page** [treatment-sessions/index.tsx](../../resources/js/pages/clinic/treatment-sessions/index.tsx) at `clinics/{clinic}/branches/{branch}/treatment-sessions`, sidebar link **Treatment sessions** under Clinical (shown only when the server offers it: patient view and session view at the branch; `treatmentSessionsUrl` in `HandleInertiaRequests`, `global.d.ts` and `app-sidebar.tsx`). The list route answers the page for browsers and JSON for API calls; the page props carry no notes.
- **List:** patient number, dentist, start (UTC) and status; search by patient number; filters dentist, status, from and to; sort, order and rows per page; reset; previous and next; states for loading, empty and access denied; right-to-left; numbers and times wrapped in `bdi`.
- **Detail panel:** dentist, plan, start and completion times, clinical notes (`dir=auto`, wrapped), history. **One named button per action**, shown only when the server says it is allowed: Edit session, Start, Complete, Sign, Cancel session. Sign and Cancel session ask for confirmation first. New treatment session needs the create permission.
- **Form:** search a patient by number, then pick dentist, plan, appointment and room from that patient's usable choices, and the notes (up to 8000). Once started, only the notes show. Edit sends only the changed fields; "Nothing to change." when none. Server errors show in an alert and the form stays.
- **Text:** 13 new keys in Dari (`fa-AF`) and Pashto (`ps-AF`), machine-drafted and **needing native review**; English is the key.
- **Tests:** [treatment-sessions.test.tsx](../../tests/frontend/treatment-sessions.test.tsx) 9 tests (list, right-to-left, no notes, empty, search/reset/paging, allowed buttons only, start with one PATCH, sign confirmation declined, validation error, access denied, create sending only filled fields), a sidebar test, and a PHP page test in `TreatmentSessionAccessTest` (renders for permitted staff without notes in props or HTML; read-only user gets `canCreate=false`; no session permission or another clinic gets the forbidden page; JSON still works).
- **Results:** `tsc` clean; `npm run build` passes; session, plan, sidebar and Inertia PHP tests: 61 passed, 2020 assertions; Pint and PHPStan clean on my files; Vitest 355 tests, all pass on a re-run (one unrelated test failed once while the PHP suite ran in parallel and passed on the next run).
- **Full PHP suite (last run):** 1497 tests, 1397 passed, 96 old-path errors as before, and **4 failures in `AdministratorBaselineTest`** (43 role permissions found, 42 expected). They come from another process: `app/Services/RolePermissions/AdministratorBaseline.php` and `Permission.php` (a new clinic membership roles permission) were edited at 12:46 while I worked, and an earlier run during that edit showed transient "undefined constant" errors. Nothing in 076, 077 or 078 touches them; the owner or whoever owns that change must update the test or baseline.
- **Not verified:** the screen in a real browser (as for 075 to 077); Dari and Pashto wording.

## Step 5 acceptance recorded on 20 December 2026

The owner replied **"Accept Step 5"**: checkpoints 16 React UI and 20 Localization are accepted on the evidence above. Dari and Pashto text still needs native review, the screen has not been seen in a real browser, and the four `AdministratorBaselineTest` failures from another process's concurrent edit remain open. Step 6 has not started and waits for "Start Step 6".

## Step 6 evidence | 20 December 2026

**Sheet tests mapped to passing tests** (all in `tests/Feature`):
| Sheet test | Passing test |
|---|---|
| Valid create and update succeeds and is audited | `TreatmentSessionAccessTest::test_full_lifecycle_is_audited_with_history_and_without_notes` |
| Linking another clinic's record is rejected (patient, plan, appointment, dentist, room, branch) | `TreatmentSessionSchemaTest::test_invalid_values_and_foreign_links_are_rejected` (database) and `TreatmentSessionAccessTest::test_rejects_bad_input_unusable_links_and_unexpected_fields` (service) |
| An invalid state change is rejected | `TreatmentSessionSchemaTest::test_status_moves_only_along_the_allowed_path_and_fields_freeze_as_it_goes`, `..._times_follow_the_state_...`, and the lifecycle and dentist-only tests |
| Another clinic cannot read or change rows; a user without that branch is denied | `TreatmentSessionAccessTest::test_other_clinics_branches_and_permissions_are_refused` and `..._screen_renders_...denies_everyone_else` |
| Notes never in audit; only the session's dentist starts, completes, signs; signed sessions final; plan-link rules | lifecycle test, `test_only_the_sessions_dentist_starts_completes_and_signs_and_a_manager_may_cancel`, `test_plan_moves_carry_sessions`, schema `..._fields_freeze...` |
| Listing, search, filters, sort, paging | `test_listing_search_filters_sort_paging_and_options_without_notes` |
| One open session per appointment; append-only history; seeder | schema `test_one_open_session_per_appointment`, `..._history_events_are_ordered_chained...`, `TreatmentSessionDemoSeederTest` (4 tests) |
| Closed patients, audit rollback, table 79 fail-closed | `test_closed_patients_audit_failures_and_recorded_procedures` |

**Added in Step 6** (the check planned in Step 4): `test_a_session_keeps_its_room_from_being_archived` (room archive refused with a real session, also after it is cancelled; 7 assertions). Appointments already list `treatment_sessions.appointment_id` as a dependent in the same way.

**Runs:**
- 078 tests: schema 7, seeder 4, access 9 (including the screen test and the room test), page Vitest 9, sidebar test 1; all pass.
- Full PHP suite (before the room test was added): 1501 tests, 1400 passed, 28424 assertions; 96 old-path errors as before; **4 `AdministratorBaselineTest` failures** (43 role permissions, 42 expected) from another process's edit of `AdministratorBaseline.php` and `Permission.php`; and **1 `ClinicScopedUserManagementTest` failure** that passes alone (3 tests, 76 assertions) and followed another process's edit of `routes/clinics.php` at 12:47. None involve 076, 077 or 078.
- Vitest 78 files, 355 tests pass; `tsc` clean; build passed in Step 5; Pint and PHPStan clean on my files.

**Checkpoint proposals, by evidence:**
- **13 Sorting, 14 Filtering, 15 Pagination:** list sort (created, started, dentist, status; asc or desc), filters (patient, dentist, plan, status, dates) and paging (10, 25, 50, 100) built and tested in the listing test and the page test.
- **17 Create, 18 Update:** create and update (planned: plan, appointment, dentist, room, notes; later: notes only) built, audited and tested in service, HTTP and screen.
- **19 Delete / restore: N/A (needs your "Confirm N/A").** Reason: approved decision 8: sessions are never deleted or archived (a planned session is cancelled); the database refuses deletes and there is no delete or restore route, button or permission. Cancel is the only way out and is covered by 17/18-style tests.
- **21 Exports: N/A (needs your "Confirm N/A").** Reason: the sheet lists no export and Step 2 approved none; clinical notes must not leave the screen in bulk. A later session report belongs to a reporting module.
- **22 Automated tests:** the list above.
- **23 Acceptance tests:** the sheet tests above all pass (the Step 1 sheet list is mapped one by one).
- **24 Close:** Step 7.

Not verified: the screen in a real browser; Dari and Pashto wording; PostgreSQL (waiver at close).

## Step 6 acceptance recorded on 20 December 2026

The owner replied **"Confirm N/A and accept"**: 19 Delete / restore and 21 Exports are N/A for the reasons written above, and 13, 14, 15, 17, 18, 22 and 23 are accepted on the evidence above. Open and carried to close: PostgreSQL waiver, native review of Dari and Pashto, no real-browser check, and failures in other processes' areas (AdministratorBaseline, one ClinicScopedUserManagement flake). Step 7 (close, 24) has not started and waits for "Approve and close".

## Close recorded on 20 December 2026

The owner replied **"Approve and close"**. Table 078 `treatment_sessions` is closed: checkpoints 01 to 24 are done (19 and 21 N/A). **PostgreSQL waiver:** the migrations and triggers are SQLite only and refuse other databases; a PostgreSQL port was not built or run, recorded as the owner's decision (as for 064 to 077). **Carried forward, not closed by this table:** the real development database still lacks migrations 062 to 078, the permission sync, the role sync and the demo seeders (backup and the owner's word first); native review of Dari and Pashto text; no real-browser check of the 075 to 078 screens; the 96 old-path test errors; the `AdministratorBaselineTest` failures and one `ClinicScopedUserManagementTest` flake caused by other processes' edits; tables 060 and 062 stay open on PostgreSQL. Table 79 `session_procedures` is not opened and waits for "Open 79".

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close
