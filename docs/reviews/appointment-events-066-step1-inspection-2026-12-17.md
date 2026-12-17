# 066 appointment_events | Step 1 inspection | 17 December 2026

Sheet: R1.5, S02, size M, protected lifecycle (append-only). Needs appointments, clinics, users. Used later by no other table. Next table: 067 document_numbering_policies.

## Findings

**New app.** There is no migration, model, route, service, page, factory or seeder for `appointment_events`. The only mentions are my own: the 065 [AppointmentService](../../app/Services/Appointments/AppointmentService.php) comment ("the row waits for table 066") and its `DEPENDENTS` list, which blocks archiving an appointment that has any `appointment_events` row (see finding 3).

**Legacy app (`D:\dental\dentalMIS`).** No table, migration, model or page for appointment events, status history or appointment logs. It only has the permission codes `appointments.view`, `.create`, `.update`, `.cancel` in its RBAC seeder, already aligned by name at 065. There are no legacy fields to carry over, so nothing to import.

**Signed-off dependencies.**
- `appointments`: closed by the owner today (065, all 24 checkpoints). It has unique (`clinic_id`, `id`) and (`clinic_id`, `branch_id`, `id`) ready for composite keys, the eight states and the allowed moves, and it has never written an event.
- `clinics` and `users`: both exist and 065 already depends on them. Their sign-off records are from earlier tables that I cannot see in `docs/reviews`, so **please confirm they count as signed off**.

**Conflicts between the sheet and what is already built (need decisions).**
1. **`appointment_id` is optional in the sheet.** An event without an appointment has nothing to describe and cannot be limited to a branch. Proposed: required.
2. **`previous_status` is required in the sheet.** A booking has no previous status. Proposed: nullable, allowed to be empty only for the first event of an appointment.
3. **065 guard blocks archiving.** `AppointmentService::DEPENDENTS` refuses to archive an appointment that has an `appointment_events` row. Once every appointment has events, nothing could ever be archived, which contradicts 065 decision G. Events are the appointment's own history, not a later user of it. Proposed: remove `appointment_events` from the guard (the appointment is only soft-deleted, so the events stay and stay readable), and add a test.
4. **No branch column.** The sheet has `clinic_id` but no `branch_id`, while every appointment screen and permission is branch-scoped. Proposed: add `branch_id` so the timeline can be limited to the signed-in branch without a join, with a composite key to the appointment's branch.

## Proposal (the 8 sheet columns plus 1; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, key to `clinics` |
| `branch_id` | BIGINT | **added**, required |
| `appointment_id` | BIGINT | **required** (sheet: optional); composite key (`clinic_id`, `branch_id`, `appointment_id`) to `appointments` (`clinic_id`, `branch_id`, `id`), restrictive |
| `previous_status` | VARCHAR(40) | **nullable** (sheet: required); one of the eight states |
| `new_status` | VARCHAR(40) | required, one of the eight states |
| `actor_user_id` | BIGINT | required, key to `users`, restrictive |
| `occurred_at` | UTC text `Y-m-d H:i:s` | required, set by the server only (strftime check) |
| `note` | TEXT | optional, at most 500 characters, no control characters |

Keys, indexes and checks:
- Indexes: `clinic_id`; (`clinic_id`, `appointment_id`, `occurred_at`); `actor_user_id`; (`clinic_id`, `branch_id`, `occurred_at`).
- Checks: both statuses in the eight values; `previous_status` differs from `new_status`; `previous_status` empty only when the new status is a legal first state (pending, confirmed, or arrived).
- Triggers (this table only plus a read of `appointments`):
  - **No update and no delete**, ever (protected lifecycle; the keys are restrictive, and 065 already forbids deleting appointments).
  - **Chain accuracy:** an insert must have `previous_status` equal to the appointment's last event (empty for the first), `new_status` equal to the appointment's current status, and the move must be one the appointment allows. Because the service writes the event after the appointment change in the same transaction, the history can never disagree with the appointment.
  - Appointment and event must share clinic and branch (the composite key already enforces this).
- The migration runs on in-memory SQLite and refuses other drivers, like 062 to 065. If appointments already exist when it runs, it writes one baseline event for each (empty previous status, current status, creator, last update time), so the chain starts complete. The development database has no appointment table yet, so this has nothing to do there.

## Decisions I recommend (A to J)

- **A. Columns:** as above, including the three deviations (appointment required, previous status nullable at the start, branch column added).
- **B. Who writes events:** only `AppointmentService`, in the same transaction as the change, for the eight states' moves, expiry (including the lazy expiry) and booking. **There is no HTTP create route**, since a route would let a user forge history. The sheet's "create" policy is met by the appointment actions that already need the create, update and cancel permissions. Events are written for: booking (empty to first state), confirm, check-in, start, complete, no-show, expire, cancel. Edits, archive and restore are not state changes and write none.
- **C. Note:** filled only when the actor supplies one while cancelling or marking no-show (up to 500 characters); empty otherwise. It is private like the appointment reason: shown only with the existing `clinic.appointments.reason` permission and never copied into the audit log. Without that permission the timeline hides it.
- **D. Permission:** one new code, `clinic.appointment_events.view` (Low), branch-scoped, default deny; the timeline also needs `clinic.appointments.view`. No create, update or delete permission exists.
- **E. Audit:** one signed `appointment_event.created` audit event for each event (ids, status names and time only, never the note), as the sheet asks, in addition to the appointment's own audit event. Writing an event and its audit happen in the same transaction; a failed audit rolls everything back.
- **F. Screen:** a read-only timeline page under the branch (`clinics/{clinic}/branches/{branch}/appointment-events`) with filters (appointment number or patient name, status, actor, date range), sorting, pagination, and a link from the appointments page for one appointment. Dari and Pashto strings are machine-drafted for native review. The page has empty, loading, validation and access-denied states and works right to left.
- **G. Responses:** JSON for the API and the Inertia page for the browser, as before. Actor names are shown; patient names come only from the joined appointment and are shown only to users who may view the appointment.
- **H. Lifecycle:** protected. No soft delete, no archive and no correction route; a wrong status change is corrected by a new, later event (for example a new move), never by editing history.
- **I. Seeder:** the demo appointment seeder writes the events that match each seeded history, so the sixteen demo appointments (eight per clinic) show a full timeline. Idempotent, local and testing only, signed console audit, rollback on a failed audit, as for 065.
- **J. PostgreSQL:** not built, as for 064 and 065 (SQLite triggers). The owner's earlier waiver covers the table only if you restate it; I will ask at close.

## Seed proposal
For each of the 16 demo appointments, one event per move along its path (for example booking, confirm, check in, start, complete), occurred times derived from the appointment's creation time, actor = the platform admin used by the seeder. No notes.

## Open questions for you
1. Approve making `appointment_id` required, `previous_status` nullable at the first event, and adding `branch_id`? (Decision A.)
2. Approve removing `appointment_events` from the 065 archive guard? (Finding 3.)
3. Approve no HTTP create route, with events written only by the appointment actions? (Decision B.)
4. Approve the optional note on cancel and no-show, hidden without the reason permission? (Decision C.)
5. Approve one signed audit event per event row? (Decision E.)
6. Confirm `clinics` and `users` count as signed off.

## Step 2 owner approval recorded on 17 December 2026

The owner replied **"Approve as recommended"** to decisions A to J and the six open questions: `appointment_id` required, `previous_status` empty only for a first event, `branch_id` added; `appointment_events` removed from the 065 archive guard; no HTTP create route; the optional private note on cancel and no-show; one signed audit event per event row; and `clinics` and `users` counted as signed off. The PostgreSQL waiver (decision J) was part of the recommendation; I will still confirm it at close.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 01 to 05, including the baseline-event refinement.

## Step 3 evidence | 17 December 2026

- [Migration](../../database/migrations/2026_12_17_110000_create_appointment_events_table.php) (SQLite only): `appointment_events` with `id`, `clinic_id`, `branch_id`, `appointment_id` (required), `previous_status` (empty only for a first event), `new_status`, `actor_user_id`, `occurred_at` (UTC text with a strftime check) and `note` (1 to 500 characters, no NUL). Composite restrictive key (`clinic_id`, `branch_id`, `appointment_id`) to appointments; restrictive keys to clinics and users. Indexes: `clinic_id`; (`clinic_id`, `appointment_id`, `occurred_at`); `actor_user_id`; (`clinic_id`, `branch_id`, `occurred_at`). Checks: both statuses are one of the eight; previous differs from new; a first event starts at pending, confirmed or arrived.
- **Triggers:** no update and no delete ever; an insert must continue the appointment's chain (previous status equals the last event's new status, or empty for the first); the new status must equal the appointment's current status; and the move must be an allowed one. **Baseline:** appointments that exist when the table is created each get one event with the empty previous status, their current status, their creator, their last update time and the marker note "Baseline before event recording" (the only case where a first event may start at a later state). This is a small refinement of the approved wording: without it the first-state check would reject baselines of appointments already past booking. The development database has no appointments yet, so nothing is backfilled there.
- [Model](../../app/Models/Appointments/AppointmentEvent.php): no mass assignment, no timestamps, statuses cast to the enum, **the note hidden from serialization**, and the model itself refuses update and delete; appointment (including archived) and actor relations; `forBranch` scope. [Factory](../../database/factories/Appointments/AppointmentEventFactory.php) with `forAppointment` and `move`.
- [Seeder](../../database/seeders/Appointments/DemoAppointmentSeeder.php) now writes, when the table exists, the booking event and one event for each move of every demo appointment (16 per demo clinic), with actor = the platform admin, no notes, and a signed console `appointment_event.created` audit per event; everything rolls back if audit storage fails. Rerunning adds nothing because existing appointments are skipped.
- **Seeder on a copy of the development database** (pending migrations 062 to 066 applied to the copy only): 32 events (16 per demo clinic), 32 event audits, 16 appointments, and a second run added nothing. The copy was deleted; the development database is unchanged.
- [AppointmentEventSchemaTest](../../tests/Feature/AppointmentEventSchemaTest.php) 8 tests, 138 assertions on isolated in-memory SQLite: replay, indexes, factory, hidden note and rollback refusal; tenant-safe restrictive keys (another clinic, another branch, another clinic's appointment, missing records, deleting appointments or users); field bounds; first-event rule, chain order and current-status match; no update or delete in the database and in the model; baseline events on creation; seeder chain per appointment, event audits, no notes, rollback on a failed audit. With the 065 tests: 29 tests, 715 assertions pass. Pint and PHPStan pass on my files.
- **Not built yet** (Step 4): the service that writes events, removing `appointment_events` from the archive guard, the permission, routes, timeline listing and the screen. Until then appointments written by the service have no events (the seeded demo ones do).

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 12. Sorting, filtering and pagination (13 to 15) are built and tested at the API level and get their screen evidence at Step 5.

## Step 4 evidence | 17 December 2026

- **Events written by the service** ([AppointmentService](../../app/Services/Appointments/AppointmentService.php)): every booking (empty previous status, first state) and every state move (confirm, check in, start, complete, no-show, expire, cancel, and the lazy expiry of lapsed holds) appends one event right after the change, in the same transaction, with the signed audit event `appointment_event.created` (ids, status names and branch only). If the event or its audit fails, the whole change rolls back (tested). Edits, archive and restore write no event. **There is no HTTP route that creates, updates or deletes an event** (tested: POST, PUT, PATCH and DELETE are refused).
- **Archive guard fixed:** `appointment_events` was removed from the 065 archive dependency list. A cancelled appointment with events can be archived and restored, its history stays and stays readable (tested).
- **Note on cancel and no-show:** an optional note of up to 500 characters, stored on the event only. It needs the `clinic.appointments.reason` permission (403 otherwise, and nothing changes), is refused on any other action (422) and for control characters or length, and never appears in the audit log (tested with a marker word).
- **Permission:** `clinic.appointment_events.view` (Low) in `config/permissions.php` and `Permission`, plus the sidebar flag `appointmentEventsView` (in `HandleInertiaRequests` and `global.d.ts`; the link itself comes with the screen at Step 5). The timeline needs this permission **and** `clinic.appointments.view` at the exact branch; missing either gives 403 (tested both ways).
- **Timeline** ([AppointmentEventService](../../app/Services/AppointmentEvents/AppointmentEventService.php), [AppointmentEventController](../../app/Http/Controllers/Clinic/AppointmentEvents/AppointmentEventController.php), [routes/appointment-events.php](../../routes/appointment-events.php)): `GET clinics/{clinic}/branches/{branch}/appointment-events` only. JSON for the API, the Inertia page `clinic/appointment-events/index` for the browser (**the page is built at Step 5**). Filters: search (appointment number, patient name or number), new status, actor, one appointment, date range in branch time; sorting by time, appointment number, status or actor (newest first by default); page size 10, 25, 50, 100. Times come back in UTC and branch-local; the actor filter lists the people who recorded events at this branch; the note is returned only with the reason permission. Responses are `private, no-store`. Other branches, other clinics and guests get nothing (tested).
- **Tests** [AppointmentEventAccessTest](../../tests/Feature/AppointmentEventAccessTest.php), 6 tests: events and audit for the whole lifecycle; lazy expiry, walk-in and note rules; archive with history and audit-failure rollback; timeline listing, filters, sorting, paging, validation and hidden note; permission pairs and branch, clinic and guest isolation; no route can change history. With the schema and 065 tests and the room tests: 168 tests, 166 pass; the two failures are known patient `$permissions` ones. Pint and PHPStan pass on my files. The full suite was not rerun.
- **Not done:** the Inertia page, the timeline screen, a link from the appointments page, the sidebar link, and their Dari and Pashto strings (Step 5). The new page props and sidebar flag are asserted with the screen.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 13 to 20. 17 Create, 18 Update and 19 Delete / restore are accepted as the append-only rules: events are created only by the appointment actions, and update, delete and restore do not exist by design (tested at the database, the model and the HTTP level). The Dari and Pashto strings remain machine-drafted and need native-speaker review.

## Step 5 evidence | 17 December 2026

- **Page** [clinic/appointment-events/index.tsx](../../resources/js/pages/clinic/appointment-events/index.tsx): a read-only timeline in branch time (zone shown), newest first, right to left in Dari and Pashto with times, numbers and codes in left-to-right islands. Each row shows the patient, the appointment number, "Booked as X" or "From, to", the time, who recorded it, and the private note only with the reason permission. It states that the history cannot be changed, and it has **no edit, delete, archive, save or text-entry control** (tested). Filters: search, status, recorded by, from and to dates, sort, order, page size, reset, previous and next. One appointment's history can be opened and cleared ("Show all"). States: empty list, loading with a busy state, errors from the server, and a plain "no access" message on a 403.
- **Links:** an "Appointment history" sidebar link (shown with `clinic.appointment_events.view`) and a "History" link on each appointment of the appointments page, shown only when the user may view the history. The appointments page now also asks for the optional private note when cancelling or marking a no-show, only for users with the reason permission, and sends nothing otherwise.
- **Localization:** 18 new strings machine-drafted in Dari and Pashto; `lang/en.json` stays `{}`. **They need native-speaker review**, like the earlier ones. The file format was checked to round-trip before editing.
- **Tests:** [appointment-events.test.tsx](../../tests/frontend/appointment-events.test.tsx) 6 tests (direction and left-to-right islands, read-only with no change controls, hidden note, search, filter options, reset and paging, appointment filter, empty and denied states) and 2 new tests in the appointments page tests (History link, note prompt). Whole frontend suite: 69 files, 277 tests pass; `tsc --noEmit` clean; `npm run build` succeeds. PHP: the timeline test now asserts the Inertia page props, the sidebar flag, the appointment filter and the history link on the appointments page; appointment and event access tests 17 pass. Pint and PHPStan pass on my files. No ESLint config exists in the repo.
- **Not done:** no browser walkthrough on the real dev server (development database migrations are still Pending).

## Step 6 owner confirmation and acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 21 (Exports) is not applicable, for the reason given below, and the test evidence and its mapping to the sheet are accepted (checkpoints 22 and 23), including the stated gaps.

## Step 6 evidence | 17 December 2026

### Full PHP suite (run after all 066 code and tests)
1294 tests, 1280 passed, 14 failed: exactly the 14 known patient failures (`$permissions` in `PatientController::show`: PatientContactHttpTest 4, PatientCommunicationMethodHttpTest 3, PatientBranchAccessHttpTest 3, PatientServiceTest 2, PatientAllergyAccessTest 1, PatientAccessHttpTest 1). No failure comes from appointments, appointment events, rooms, schedules or permissions. Frontend: 69 files, 277 tests pass; `tsc` clean; `npm run build` succeeds (run at Step 5, no frontend change since).

### Sheet requirements mapped to tests
| Sheet requirement | Evidence |
|---|---|
| Columns, types, primary key, indexes, runs on in-memory SQLite | AppointmentEventSchemaTest: replay, indexes, factory, populated rollback refusal |
| Composite tenant key on `appointment_id`; linking another clinic's record is rejected | Schema keys test (another clinic, another branch, another clinic's appointment, missing records, restrictive deletes) |
| Required fields, status values, time format, note bounds | Schema field-bounds test |
| Append-only; update and delete fail | Schema test (every column update and delete refused in the database, model refuses too); Access test (POST, PUT, PATCH and DELETE on the timeline are refused) |
| Event accuracy: chain, current status, allowed moves | Schema chain test; Access lifecycle test (events match every booking and move, including lazy expiry and walk-ins) |
| Valid create succeeds and is audited | Access lifecycle test: one signed `appointment_event.created` audit per event, no note or names in the audit; audit failure rolls the change back |
| Another clinic cannot read or change rows | Access isolation test (other branch, other clinic, guest, both view permissions required) |
| View-only policy, no update or delete route | Access test: no route exists beyond GET; permission pairs |
| Listing, search, sorting, filtering, pagination | Access timeline test; frontend timeline tests |
| Read-only screen, Dari and Pashto, right to left, empty, loading, access-denied | appointment-events.test.tsx (6 tests) and the PHP page-props test |
| Demo seeder | Schema seeder tests (full chain per appointment, audits, no notes, rollback) and the run on a copy of the development database (32 events) |
| 065 archive fix | Access test: an appointment with events can be archived and restored, history stays readable |

### Not covered, stated plainly
- PostgreSQL: not built or run (SQLite triggers only), as for 064 and 065. The owner's waiver for this table is still to be stated at close.
- No test of two truly simultaneous requests on SQLite.
- The page has not been opened in a live browser against the development database (migrations 062 to 066 are still Pending there).
- Dari and Pashto strings are machine-drafted and need native-speaker review.

### 21 Exports: proposed N/A
The sheet lists no export, print or download for the history, and none was built. The history holds patient names and a private note and is an evidence trail; exporting it needs its own design, permission and audit, which belong to later reporting or audit-export work. **Needs the owner's "Confirm N/A".**

## Step 7 close | 17 December 2026

The owner replied **"Approve and close"**. Table 066 `appointment_events` is closed on SQLite evidence, with these owner decisions recorded:

- **PostgreSQL waived for this table:** not built or run; SQLite triggers (append-only, chain accuracy, current-status match, allowed moves) are the protection. Tables 060 and 062 stay open on the same PostgreSQL blocker.
- Exports (21) is N/A. 17 Create, 18 Update and 19 Delete / restore are accepted as the append-only rules.
- The 065 archive guard no longer counts `appointment_events`; archived appointments keep and show their history.
- The development database was not changed: migrations 062 to 066, the permission sync and the demo seeders are still Pending there and need a backup and the owner's word first. The Dari and Pashto strings remain machine-drafted and need native-speaker review.
- Full PHP suite after all code: 1294 tests, only the 14 known patient failures.
- Next table: 067 document_numbering_policies (not opened).

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Step 2 approved and Step 3 accepted (01 to 05) on 17 December 2026. Step 4 accepted (06 to 12). Step 5 accepted (13 to 20). Step 6 accepted (21 N/A, 22, 23). Closed on 17 December 2026 (24).
