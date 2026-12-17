# 065 appointments | S02 | 17 December 2026

## Step 1 inspection

**New app.** No migration, model, factory, seeder, route, service, policy, permission, language string, test or React page exists for `appointments` (searched `app`, `database`, `routes`, `resources`, `lang`, `tests`, `docs`). The only appointment words in the app are the clinic setting `appointment_buffer_minutes` (0 to 120, default 0; `branch_settings.booking_buffer_minutes` can override it per branch), the branch setting `room_conflict_checks`, and the room service's "later tables" guard that already expects `appointments.room_id`. No table 066 `appointment_events` exists either. Nothing was rebuilt or changed.

**Legacy (`D:\dental\dentalMIS`).** No appointment table or code: both SQLite files (`database.sqlite`, `p03_dev.sqlite`) hold no appointment, visit, booking, queue or schedule table, and the app, routes and migrations hold none. The only traces are the permission codes `appointments.view`, `.create`, `.update` and `.cancel` in `database/seeders/RbacSeeder.php`, navigation labels, and a 20 October 2026 localization note saying the scheduling UI was never implemented. **There are no legacy fields to list and no data to import.** The legacy PostgreSQL endpoint was not tried (unreachable when 059 was inspected).

**Prerequisites asked to be signed off.**

| Table | State | Keys 065 needs |
|---|---|---|
| `clinics` | SQLite sign-off 5 December 2026; final activation review open | `id` |
| `clinic_branches` | ready for SQLite acceptance (26 of 28), not finally accepted | unique (`clinic_id`, `id`) |
| `clinic_rooms` (062) | SQLite work accepted through Step 6, but the table is still **open** (PostgreSQL rule test outstanding); migration Pending on the dev DB | unique (`clinic_id`, `id`) and (`clinic_id`, `branch_id`, `id`) |
| `clinic_services` | accepted earlier (services block); no final sign-off record found | unique (`clinic_id`, `id`); `is_active`; `default_duration_minutes` (optional, 1 to 1440). **No branch availability column.** Dev DB has 0 rows and no seeder creates any |
| `dentists` | no final sign-off (5 December note) | unique (`clinic_id`, `id`); status active, suspended, inactive; branch link only through `dentist_branch_assignments` |
| `patients` | 054 to 058 patient tables accepted on SQLite; 049/052 approvals recorded | unique (`clinic_id`, `id`) and (`clinic_id`, `patient_no`); status active, inactive, deceased, merged; `registered_at_branch_id`; cross-branch access through `patient_branch_access` |
| `users` | accepted (user management note) | `id` only. **No `clinic_id` on users**, so no composite key to users is possible (as for `patients.created_by`) |
| `dentist_schedules` (064) | closed on SQLite evidence 17 December 2026 (PostgreSQL waived); not a listed prerequisite | active periods per dentist, branch, weekday, local times, slot length and room |

Dev database: 2 clinics, 2 branches, 2 demo dentists (assigned to their main branch), 6 demo patients (3 per clinic, registered at the main branch), 8 clinic users, **0 clinic services**, no `clinic_rooms` or `dentist_schedules` table yet (migrations Pending).

## Findings

1. **PostgreSQL is where the sheet's key protections live.** The sheet asks for exclusion constraints (dentist and room overlap) and a simultaneous-booking race test on PostgreSQL. This app runs on SQLite; the migrations for rooms and schedules refuse PostgreSQL. On SQLite the equivalent is triggers plus a service-level lock (as in 064). In-memory SQLite has one writer, so a true two-connection race cannot be shown there. This needs your decision (A below).
2. **Timestamps.** The sheet says TIMESTAMPTZ. SQLite has none; the app stores UTC text `Y-m-d H:i:s` with a strftime check (`patient_branch_access`). The dentist schedule is in branch-local time, so booking checks convert the start to the branch `time_zone` before matching weekday and time.
3. **`appointment_events` (066) does not exist yet,** but the sheet says every state change writes one. Until 066 exists, each change can only write the signed audit event. Writing `appointment_events` has to wait for 066 (decision H).
4. **No composite key to users.** `created_by` is a plain restrictive key to `users.id`.
5. **A dentist must be both assigned and scheduled.** The branch link comes from `dentist_branch_assignments`; the bookable hours come from 064 `dentist_schedules` (active, same branch, weekday ISO 1 to 7, period inside the schedule, dates in range, aligned to the slot length). `clinic_services` has no branch column, so a service is bookable wherever the clinic offers it.
6. **Patient access.** Patients are shown per branch by registration branch (`PatientService`); other branches need a `patient_branch_access` grant. A booking at a branch needs the same rule.
7. **Reason is sensitive.** It may hold clinical or personal text. It needs its own permission, must never appear in audit changes, logs, list responses without permission, or error messages.
8. **Pending holds.** A pending appointment holds the slot until `pending_expires_at`. A database trigger cannot read the clock reliably, so an expired hold blocks until the `expire` action runs; the booking service first expires lapsed holds for that dentist and room.
9. **Clinic services demo data is missing,** so a demo seeder for appointments has nothing to reference unless it creates two demo services (decision L).
10. **Large sheet.** The sheet is size L. The service, state machine and screen are the largest of any table so far; I will keep the same 7 steps and micro-checkpoints.

## Proposal (additive, for your approval)

**Columns** (the 17 proposed, plus + additive ones):

| Column | Definition |
|---|---|
| id | integer identity, PK |
| clinic_id | required, FK clinics.id, restrictive |
| branch_id | required; with clinic_id a composite FK to clinic_branches(clinic_id, id) |
| patient_id | required; composite FK (clinic_id, patient_id) to patients |
| dentist_id | required; composite FK (clinic_id, dentist_id) to dentists |
| room_id | optional; composite FK (clinic_id, branch_id, room_id) to clinic_rooms |
| clinic_service_id | required; composite FK (clinic_id, clinic_service_id) to clinic_services |
| appointment_no | VARCHAR(40) required, `AP-` plus six digits from a per-clinic sequence, like patient numbers |
| starts_at, ends_at | UTC text timestamps, required, CHECK starts before ends and length at most 24 hours |
| status | VARCHAR(40) required, CHECK in the eight states; PHP enum `AppointmentStatus` |
| source | VARCHAR(40) required, CHECK in ('staff', 'walk_in', 'online') (decision C); PHP enum |
| pending_expires_at | optional timestamp; required while pending, null otherwise, not after `starts_at` |
| reason | TEXT optional, at most 2000 characters, no NUL; sensitive |
| created_by | required, FK users.id, restrictive |
| created_at, updated_at | required timestamps |
| + deleted_at | archive marker (decision G) |
| + table `appointment_number_sequences` (clinic_id, last_value) | additive, like `patient_number_sequences` |

**Keys, indexes and triggers.** Unique (`clinic_id`, `appointment_no`) including archived rows; unique (`clinic_id`, `id`) and (`clinic_id`, `branch_id`, `id`) for the later tables (events, examinations, treatment sessions, booking tokens); indexes (`clinic_id`, `branch_id`, `starts_at`), (`dentist_id`, `starts_at`), (`room_id`, `starts_at`), (`clinic_id`, `patient_id`), (`clinic_id`, `clinic_service_id`) and (`status`, `pending_expires_at`) for expiry. Triggers (this table only): no hard delete; `id`, `clinic_id`, `branch_id`, `patient_id`, `appointment_no`, `source`, `created_by` and `created_at` fixed; a lawful state move only (the table below); a terminal state never leaves; **no overlap of blocking appointments of one dentist, and of one room when a room is set** (decision A, E).

**Decisions for you:**

- **A. Overlap protection and PostgreSQL.** SQLite triggers refuse overlapping blocking appointments per dentist and per room; the service also checks first and locks inside a transaction. The PostgreSQL exclusion constraints, the advisory locks and the simultaneous-booking race test are **not built** (the migration refuses PostgreSQL), the same position you accepted for 064; I propose to record the race test as a known gap, which needs your written confirmation. The sheet asks to keep the table open for that test; you can instead waive it as you did for 064.
- **B. States and allowed moves.** Blocking states (they hold the dentist and room): pending, confirmed, arrived, in_treatment, completed. Freeing states: cancelled, no_show, expired.

  | From | To (named action) |
  |---|---|
  | pending | confirmed (confirm), cancelled (cancel), expired (expire) |
  | confirmed | arrived (check in), cancelled (cancel), no_show (mark no-show) |
  | arrived | in_treatment (start), cancelled (cancel) |
  | in_treatment | completed (complete) |
  | completed, cancelled, no_show, expired | none (terminal) |

  A walk-in is created directly as **arrived**; a staff or online booking is created as **pending** (with a hold expiry) or directly as **confirmed** by staff; nothing else is allowed at creation. `expire` is run for lapsed holds when someone books or lists; there is no background job in this table.
- **C. Source values.** `staff` (front desk), `walk_in` and `online` (reserved for the later public booking table; this table does not accept `online` from the staff screen).
- **D. Booking rules enforced in the service.** The branch is not closed or suspended. The patient is active and visible at the branch (registered there, or an active `patient_branch_access` grant). The dentist is active, assigned at the branch on that date, and an **active schedule** of that dentist covers the whole period at that branch (weekday and local times converted with the branch time zone, start on the schedule's slot grid, length a whole number of slots). The clinic service is active; the default length is its `default_duration_minutes` rounded up to whole slots, or one slot when it has none. The room (if any) is active and of the branch. The branch buffer (`booking_buffer_minutes`, else the clinic's) is kept free after each appointment when checking dentist overlap, and rooms are checked only when the branch has `room_conflict_checks` on. A **walk-in** follows the same rules except that it may start now off the slot grid and need not fit a schedule, but still cannot overlap an appointment of the dentist or room.
- **E. What counts as an overlap.** A blocking appointment of the same dentist (or room) whose time range intersects; touching ends are allowed (buffer is checked in the service). Cancelled, no-show and expired appointments never block.
- **F. Fixed fields and edits.** Clinic, branch, patient, number, source and creator never change. While pending or confirmed, staff can change dentist, room, service, times and reason (reschedule), re-running every rule; once arrived, only room can change (and reason); terminal appointments change nothing.
- **G. Lifecycle (soft delete).** I propose to add `deleted_at`, but to allow **archive only for cancelled, expired or no-show appointments that no later table references** (events, examinations, sessions, tokens: fail closed on an unexpected shape), and restore only after the same checks, returning the same terminal state. Completed and in-treatment appointments are clinical history and are never archived. Alternative: no archive at all (state only), which needs a written N/A for checkpoint 19.
- **H. `appointment_events`.** Each state change records the signed audit event now; the `appointment_events` row is **deferred until table 066 exists** (written confirmation needed, like 062 decision F).
- **I. Access.** Branch-scoped permissions `clinic.appointments.view` (Low), `.create`, `.update` (reschedule, confirm, check in, start, complete, no-show), `.cancel`, `.archive`, `.restore` (High) and `.reason` (High; needed to read or write the reason; without it the column is never returned). Default deny, branch route middleware under `clinics/{clinic}/branches/{branch}/appointments`; every query limited to the clinic and branch; writes also need view. The legacy permission codes (`appointments.view/create/update/cancel`) are aligned in name only; no legacy grants are imported.
- **J. Audit.** Signed events: created, updated, confirmed, arrived, started, completed, cancelled, no_show, expired, archived, restored, with ids, status names and time fields only. **The reason, patient name and notes are never recorded**; a changed reason is logged as "changed".
- **K. PostgreSQL.** As decision A.
- **L. Demo data.** See the seed proposal; includes creating two demo clinic services.

**Seed proposal (opt-in).** `DemoAppointmentSeeder`, local and testing only, for the main branch of each demo clinic, using the existing demo dentist, demo rooms `ROOM-01` and `ROOM-02`, the three demo patients (`PT-000001` to `PT-000003`) and the demo schedules from table 064. If the clinic has no clinic services it creates two fictional ones, `DEMO-CHECKUP` (30 minutes) and `DEMO-CLEANING` (60 minutes), idempotent by clinic and code. Eight appointments per clinic, on fixed dates in the week of Saturday 19 December 2026 (so every state is shown and reruns never duplicate): pending with a hold expiry, confirmed, arrived (walk-in), in_treatment, completed, cancelled, no_show and expired. All inside the demo schedules, no reason text (fictional placeholder only on one confirmed row), `created_by` the platform admin as the patient seeder does. Idempotent by clinic, dentist and start time including archived rows; numbers from the clinic sequence; a signed console audit per insert without free text; the batch rolls back if audit storage fails; refuses outside local and testing; does nothing when demo clinics, branches, dentists, schedules or patients are missing. Added to `DemoDataSeeder` after `DemoPatientSeeder` and `DemoDentistScheduleSeeder`. Tested on a database copy only; run on the dev database only after a backup, your word and the pending migrations (062, 063, 064, 065) and permission sync.

## Open questions

1. Confirm decisions A to L, in particular A and K (SQLite triggers instead of PostgreSQL exclusion constraints, and whether the PostgreSQL race test is waived as in 064), B (the state moves), D (schedule and slot rules for booking, walk-in exceptions) and G (archive scope).
2. The 17 [proposed] column definitions as written above, plus `deleted_at` and the sequence table.
3. May `online` be a valid source value now, although the booking tokens table comes later?
4. Is a patient registered at another branch of the same clinic bookable without a grant? I assume no, to match the patient rules.
5. May the seeder create the two demo clinic services?
6. Dari and Pashto labels and messages will be machine-drafted and flagged for a native reviewer.

## What exists and what is missing

- Exists, reusable: patients and their branch access, dentists and branch assignments, dentist schedules (064), rooms (062), clinic services, branch settings (buffer, room conflict checks), the audit trail, the number-sequence pattern, branch permission middleware, the 062 and 064 patterns.
- Missing: everything for `appointments` itself: migration, enums, model, factory, number allocator, seeder, permissions, routes, request, service, page, strings and tests; and the later `appointment_events`.
- Nothing is written to the dev database; no migration or code has been created.

## Step 2 owner approval recorded on 17 December 2026

The owner replied **"Approve as recommended"** to decisions A to L, the 17 proposed columns plus `deleted_at` and the number-sequence table, the states and allowed moves, and the seed proposal. This includes SQLite triggers in place of PostgreSQL exclusion constraints (decisions A and K, with the PostgreSQL race test left as a known gap, as for 064), deferring the `appointment_events` row until 066 (decision H), and creating the two demo clinic services (decision L).

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 01 to 05.

## Step 3 evidence | 17 December 2026

- [Migration](../../database/migrations/2026_12_17_100000_create_appointments_table.php) (SQLite only; it refuses other drivers): the 17 sheet columns plus `deleted_at`, and the table `appointment_number_sequences` (increment-only counter per clinic, no replace, no delete). Composite keys (`clinic_id`, `branch_id`), (`clinic_id`, `patient_id`), (`clinic_id`, `dentist_id`), (`clinic_id`, `clinic_service_id`) and (`clinic_id`, `branch_id`, `room_id`), all restrictive, a restrictive key to clinics and to the creator user; unique (`clinic_id`, `appointment_no`) including archived rows, unique (`clinic_id`, `id`) and (`clinic_id`, `branch_id`, `id`); indexes (`clinic_id`, `branch_id`, `starts_at`), (`dentist_id`, `starts_at`), (`room_id`, `starts_at`), (`clinic_id`, `patient_id`), (`clinic_id`, `clinic_service_id`) and (`status`, `pending_expires_at`). Checks: number `AP-` plus digits; UTC `Y-m-d H:i:s` text times, start before end and at most 24 hours; the eight states; the three sources; a pending appointment needs an expiry not after its start and every other state has none; reason at most 2000 characters without NUL; only cancelled, no-show and expired appointments may be archived. Triggers (this table only): an appointment starts pending or confirmed (staff, online) or arrived (walk-in); no overlap of blocking appointments of one dentist, and of one room, on insert and update; identity (clinic, branch, patient, number, source, creator, creation time) fixed; only the allowed state moves; final states cannot change except for archiving; an arrived or in-treatment appointment cannot change its dentist, service or times; no delete.
- **Left to the service at Step 4**, as approved: booking rules that read other tables (branch open, patient visible, dentist assigned and scheduled, slot grid, buffer, room usable, room conflict setting), the expiry action, the signed audit and the permissions. **Not built:** PostgreSQL exclusion constraints, locks and the simultaneous-booking race test (known gap, as for 064); the `appointment_events` row (waits for 066).
- [Enums](../../app/Enums/AppointmentStatus.php) with the allowed moves, final and blocking states, and [AppointmentSource](../../app/Enums/AppointmentSource.php); [model](../../app/Models/Appointments/Appointment.php) with SoftDeletes, editable dentist, room, service, times and reason only, status and identity guarded, and **the reason hidden from serialization**; [factory](../../database/factories/Appointments/AppointmentFactory.php); [number allocator](../../app/Services/Appointments/AppointmentNumberAllocator.php) (`AP-000001`, inside a transaction, per clinic).
- [Seeder](../../database/seeders/Appointments/DemoAppointmentSeeder.php): local and testing only; eight fictional appointments per demo clinic at the main branch for the demo dentist, on 19 and 20 December 2026 in branch local time (UTC+4:30 stored as UTC), one per state: completed, in treatment, walk-in arrived, confirmed, pending (with a past expiry), cancelled, no-show and expired, reaching each state along the allowed path. Uses the demo patients, demo rooms and demo schedules; creates `DEMO-CHECKUP` (30 minutes) and `DEMO-CLEANING` (60 minutes) for a clinic when it lacks them (by code, so it also adds them next to other services); the creator is the platform admin as in the patient seeder; no reason text at all (the one placeholder reason in the proposal was left out). Idempotent by clinic, dentist and start time including archived rows; signed console audit per insert without free text; rolls back if audit storage fails; refuses outside local and testing; does nothing when dentists, active schedules, rooms tables or three active branch patients are missing. Added to [DemoDataSeeder](../../database/seeders/DemoDataSeeder.php) after `DemoPatientSeeder`. Only the creation is audited in the seed; later state moves are not.
- **Seeder on a copy of the development database** (pending migrations applied to the copy only, rooms and schedules seeded first): 8 appointments per demo clinic with all eight states, 16 signed audits, 4 demo clinic services, and a second run added nothing. The copy was deleted. The development database itself is unchanged and the migrations are Pending there.
- [Schema and seeder tests](../../tests/Feature/AppointmentSchemaTest.php) 10 tests, 311 assertions on isolated in-memory SQLite: replay, indexes, enums, factory, hidden reason and rollback refusal; tenant-safe and restrictive keys (another clinic's patient, dentist, service, room, a sibling branch's room); field bounds, number uniqueness per clinic; lawful first states; every state-to-state move checked against the allowed table; frozen final and arrived appointments and fixed identity; overlap by dentist and room including touching ends and freed time; archive only of final states and restore keeping the state; number allocation per clinic and increment-only counter; seeder idempotence, audit, skipped data, rollback on failed audit and production refusal. Pint and PHPStan pass on my files.
- **Not run:** the full PHP suite (other work is in progress in the repo); no PostgreSQL test; the transaction requirement of the allocator is not tested because the test harness already runs inside a transaction.

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 12. Sorting, filtering and pagination (13 to 15) are built but get their test evidence with Step 6.

## Step 4 evidence | 17 December 2026

- **Permissions** (`config/permissions.php`, `Permission` constants): `clinic.appointments.view` (Low); `.create`, `.update`, `.cancel`, `.archive`, `.restore` and `.reason` (High). All are branch-scoped through the `branch.permission:` middleware and again inside the service (`BranchMembershipAccess`); every write also needs view; reading or writing the reason needs `.reason`.
- **Routes** ([routes/appointments.php](../../routes/appointments.php), registered in `bootstrap/app.php`) under `clinics/{clinic}/branches/{branch}/appointments`: list, options, book (POST), reschedule (PUT), and PATCH actions confirm, arrive, start, complete, no-show, expire (update permission), cancel (cancel permission), archive, restore. There is no delete route and no status field in any body. Responses are `private, no-store`.
- **Request** ([AppointmentRequest](../../app/Http/Requests/Appointments/AppointmentRequest.php)): create takes patient, source (staff or walk-in), status (pending or confirmed), optional hold of 5 to 1440 minutes, dentist, service, optional room, branch-local start `Y-m-d H:i`, optional length (5 to 480 in steps of 5) and reason (at most 2000, no control characters). A walk-in sends no start and no status. Update refuses patient, source and status. Unknown fields are refused.
- **Service** ([AppointmentService](../../app/Services/Appointments/AppointmentService.php)), one transaction with row lock per action, audit failure rolls back: branch time zone to UTC; future start; patient active and registered at the branch or holding an active, unexpired access grant; dentist active and assigned on that date; active schedule covering the start, slot grid and end inside the schedule; service active (length is the service default rounded up to whole slots, or one slot); room active and of the branch; dentist overlap with the branch buffer (branch setting, else clinic setting); room overlap when `room_conflict_checks` is on; walk-in starts now, needs no schedule but still cannot overlap; lapsed holds are expired (and audited) before a booking and by the list; confirming a lapsed hold expires it and says so; expire only after the hold lapsed; no-show only after the start; after arrival only room and reason change; archive only from cancelled, no-show and expired, and only when later tables (events, examinations, sessions, tokens) have no reference or do not yet exist (a table with an unexpected shape blocks); restore keeps the state. The trigger overlap errors are turned into 422 messages as a second line of defence.
- **Audit**: `appointment.created`, `updated`, `confirmed`, `arrived`, `started`, `completed`, `cancelled`, `no_show`, `expired`, `archived`, `restored`, signed; ids, status names, number and UTC times only; the reason, patient and dentist names never appear (a reason change is the word "changed"). The `appointment_events` row is still deferred to 066.
- **Controller** ([AppointmentController](../../app/Http/Controllers/Clinic/Appointments/AppointmentController.php)): list as JSON, with the Inertia page `clinic/appointments/index` for the browser (**the page is built at Step 5**). Filters: search (patient name or number, dentist name, appointment number), status incl. archived, dentist, branch-local date; sorting; page size. Times come back in UTC and branch-local; `lapsed` flags a hold past its expiry; the reason is returned only to actors with `.reason`. Options (patients visible at the branch, dentists assigned, active services, usable rooms) need create or update.
- **Tests** [AppointmentAccessTest](../../tests/Feature/AppointmentAccessTest.php), 9 tests: lifecycle and audit without the reason; booking rules (past, grid, schedule, other-clinic and other-branch people and resources, inactive records, overlaps, buffer, bad fields); walk-in; lazy expiry; reschedule, cancel, archive, restore; list with branch time, filters and hidden reason; reason and per-action permission matrix; branch, clinic and guest isolation; options and audit-failure rollback. With the schema tests: 19 tests, 531 assertions pass. Related suites (appointments, schedules, rooms, permissions): 174 tests, 171 pass, the 3 failures are the known patient `$permissions` ones. All patient tests together: the same 14 known failures, none new. Pint and PHPStan pass on my files.
- **Not done / not run:** React page and sidebar link (Step 5); full PHP suite; PostgreSQL race test (open question); development database untouched.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 13 to 20. The Dari and Pashto strings remain machine-drafted and still need native-speaker review.

## Step 5 evidence | 17 December 2026

- **Page** [clinic/appointments/index.tsx](../../resources/js/pages/clinic/appointments/index.tsx): list in branch time (shown with the zone name), the whole page right to left in Dari and Pashto with numbers, times, codes and the room in left-to-right islands. **One named button per action, chosen by state and permission:** pending: Edit, Confirm, Expire (only when the hold has lapsed), Cancel appointment; confirmed: Edit, Check in, Mark no-show, Cancel appointment; arrived: Edit, Start treatment, Cancel appointment; in treatment: Edit, Complete; completed: none; cancelled, no-show and expired: Archive; archived: Restore. Cancel and Archive ask for confirmation. No form has a status picker beyond the booking choice of Confirmed or Pending hold.
- **Booking form:** patient search (calls the options endpoint) and pick, scheduled or walk-in (a walk-in sends no start time and no status), start as confirmed or pending hold with hold minutes, dentist, service, optional room, branch-time start, optional length, and the private reason only when the user holds the reason permission. **Edit form:** patient, source and status are never sent; after check-in dentist, service, time and length are disabled and only room and reason change. Server messages show under each field.
- **States:** empty list, loading ("Loading..." and busy state), server and 403 errors, a note for view-only users, and no action buttons or reason text without permission. Filters: search, date, dentist, status including archived, sort, order, page size, reset, previous and next.
- **Sidebar and sharing:** `appointmentsView` flag in `HandleInertiaRequests`, `global.d.ts` and an "Appointments" sidebar link under the branch.
- **Localization:** 36 new strings machine-drafted in Dari ([fa-AF.json](../../lang/fa-AF.json)) and Pashto ([ps-AF.json](../../lang/ps-AF.json)); `lang/en.json` stays `{}`. **Needs native-speaker review**, as before. The file format was checked to round-trip before editing.
- **Tests:** [appointments.test.tsx](../../tests/frontend/appointments.test.tsx) 10 tests (direction, branch time and left-to-right islands, buttons per state, endpoint per action, declined confirmation, no actions or reason without permission, booking and walk-in payload, edit payload, locked fields after check-in, search, reset and paging, empty state), plus one PHP test for the Inertia page props, abilities and sidebar flag. Whole frontend suite: 68 files, 269 tests pass; `tsc --noEmit` clean; `npm run build` succeeds. PHP appointment tests: 20 pass (585 assertions). No ESLint config exists in the repo, so ESLint was not run.
- **Not done:** no browser walkthrough on the real dev server (dev database migrations are still Pending, so the page could not be opened against real data); Exports and the 066 events row are later steps.

## Step 6 owner confirmation recorded on 17 December 2026

The owner replied **"Confirm N/A"** to the proposal that checkpoint 21 (Exports) is not applicable, for the reason given below. Checkpoints 22 and 23 wait for the owner's acceptance of the test and acceptance evidence.

## Step 6 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 6"**, accepting the test evidence and the mapping to the sheet (checkpoints 22 and 23), including the stated gaps: no PostgreSQL race test and no `appointment_events` row yet.

## Step 6 evidence | 17 December 2026

### Full PHP suite (run once, before the fix below)
1279 tests, 1264 passed, 15 failed: the 14 known patient failures (`$permissions` in `PatientController::show`: PatientContactHttpTest 4, PatientCommunicationMethodHttpTest 3, PatientBranchAccessHttpTest 3, PatientServiceTest 2, PatientAllergyAccessTest 1, PatientAccessHttpTest 1) and **one new failure caused by this table**: `ClinicRoomAccessTest::test_archiving_checks_later_tables_and_fails_closed_on_unknown_shapes` created a stand-in `appointments (room_id)` table, which now exists for real (the same kind of collision as 054 versus 056). **Fixed:** the stand-in is now `treatment_sessions` (still a later table, still not built), and a new appointment test proves a room used by a real appointment cannot be archived. After the fix the room, appointment and schema tests pass (34 tests, 829 assertions); **the full suite was not run a second time**, so the expected result is the 14 known patient failures only.

### Sheet requirements mapped to tests
| Sheet requirement | Evidence |
|---|---|
| 17 columns, types, unique number per clinic | AppointmentSchemaTest: replay, indexes, number format and per-clinic uniqueness |
| Composite tenant keys (branch, patient, dentist, room, service) | AppointmentSchemaTest keys test (another clinic, sibling-branch room, restrictive deletes) |
| 8 states and allowed moves | AppointmentSchemaTest: every state-to-state move checked; AppointmentAccessTest lifecycle |
| Pending needs an expiry; others none | Schema bounds test; lazy-expiry test |
| Dentist and room overlap refused | Schema overlap test (triggers); Access booking-rules test (service rules and buffer) |
| Walk-in path | Access walk-in test (starts now, arrived, cannot overlap); schema first-state guard |
| Reason sensitive, never logged | Access lifecycle (audit dump has no reason or names), reason-permission test, list hides the reason without permission, model hides it from serialization |
| Audit on every change | Access lifecycle and archive tests (events, signature check), audit-failure rollback |
| Branch-scoped permissions, default deny | Access permission matrix, branch, clinic and guest isolation, options test |
| Archive and restore rules | Schema archive test; Access archive/restore and room-archive tests |
| Demo seeder | Schema seeder tests (idempotent, audited, rollback, production refusal) and the run on a copy of the development database |
| UI and Dari/Pashto, RTL | appointments.test.tsx (10 tests); whole frontend suite 68 files, 269 tests; `tsc` and build pass |

### Not covered, stated plainly
- **PostgreSQL exclusion constraints and the simultaneous-booking race test: not built, not run.** SQLite triggers plus the service's transaction lock are the only overlap protection tested. This follows decision A/K and the 064 waiver, but the owner has not yet waived it for 065 in words.
- **`appointment_events` row on every state change: not written** (table 066 does not exist). Every change writes the signed audit event instead.
- No test of two truly simultaneous requests on SQLite.
- The page has not been opened in a live browser against the development database (its migrations are Pending).

### 21 Exports: proposed N/A
Appointments have no export, print or download in this table's scope: the sheet lists none, no route or screen was built, and the list holds patient names and the private reason, which should not leave the system without their own design and permission. Appointment reports and calendar views belong to later reporting work. **Needs the owner's "Confirm N/A".**

## Step 7 close | 17 December 2026

The owner replied **"Approve and close"**. Table 065 `appointments` is closed on SQLite evidence, with these owner decisions recorded:

- **PostgreSQL waived for this table:** the exclusion constraints and the simultaneous-booking race test are not built or run. SQLite triggers plus the service transaction lock are the overlap protection. Tables 060 and 062 stay open on the same PostgreSQL blocker.
- **`appointment_events` deferred to 066:** the row on each state change is not written because that table does not exist; the signed audit event is written instead. Table 066 must add the events and backfill expectations.
- Exports (21) is N/A. The Dari and Pashto strings remain machine-drafted and need native-speaker review.
- The development database was not changed: migrations 062 to 065, the permission sync and the demo seeders are still Pending there and need a backup and the owner's word first.
- The full PHP suite was run once; after the fix to the 062 room test it was not rerun, so the expected result is the 14 known patient failures only.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Owner approved Step 2 and accepted Step 3 (01 to 05) on 17 December 2026. Step 4 accepted (06 to 12). Step 5 accepted (13 to 20). Step 6: Exports confirmed N/A (21); 22 and 23 accepted. Closed on 17 December 2026 (24). Next table after this one: 066 appointment_events (not opened).
