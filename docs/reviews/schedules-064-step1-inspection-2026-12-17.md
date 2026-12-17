# 064 dentist_schedules | S02 | 17 December 2026

## Step 1 inspection

**New app.** No migration, model, factory, seeder, route, service, policy, permission, language string, test or React page exists for `dentist_schedules` (searched `app`, `database`, `routes`, `resources`, `tests`, `docs`, `lang`). The words "schedule" and "slot" appear nowhere as a feature. Nothing was rebuilt or changed.

**Related tables that exist.**

| Table | What it offers 064 |
|---|---|
| `dentists` (migration `2026_12_01_000000`) | `clinic_id`, `employee_id`, `professional_status` (active, suspended, inactive), unique (`clinic_id`, `id`). **No** (`clinic_id`, `branch_id`, `id`) key: a dentist belongs to a clinic, not a branch. No `deleted_at`; dentists are never deleted. |
| `dentist_branch_assignments` | The only link between a dentist and a branch: `starts_on`, `ends_on`, status active, ended or cancelled. Overlap is blocked per dentist and branch. Not unique per (dentist, branch), so it cannot be a composite foreign key target; it must be checked by the service. |
| `clinic_branches` | Unique (`clinic_id`, `id`); statuses draft, active, suspended, closed. |
| `clinic_rooms` (062) | Unique (`clinic_id`, `id`) **and** (`clinic_id`, `branch_id`, `id`), so a room can be proven to be in the same clinic and branch. Migration `2026_12_16_080000` is **Pending** on the dev database (table missing there). |
| `branch_working_hours` | Branch opening shifts per weekday, `VARCHAR(5)` "HH:MM", weekday stored **0 = Monday to 6 = Sunday** (`App\Enums\Weekday`, `isoNumber()` converts). |
| `clinic_room_translations` (063) | A migration exists (`2026_12_16_090000`); not a dependency of 064. |
| `appointments` (065) | Does not exist; not a dependency ("used later by: no other table"). |

Existing code to follow: `Dentists` and `DentistAssignments` services, `DentistController` (platform, clinic-wide), `StaffSeeder` (creates the demo dentists), and the 062 room stack for the branch-scoped pattern. The 054 to 058 retire-by-status variant was not needed to draft this note, because the sheet gives its own `status` column and `deleted_at`.

**Legacy (`D:\dental\dentalMIS`).** No scheduling table or code. Its two SQLite files (`database.sqlite`, `p03_dev.sqlite`) hold no dentist, doctor, schedule, appointment or room table; its migrations and app code have none either. The only trace is `database/seeders/RbacSeeder.php`, which lists permission codes `appointments.view/create/update/cancel`, and a 20 October 2026 localization note saying the scheduling UI was never implemented. **There are no legacy fields to list and no data to import.** I did not try the legacy PostgreSQL endpoint (unreachable when 059 was inspected), so that remains unverified.

**Prerequisites asked to be signed off.**

- `clinics`: SQLite sign-off 5 December 2026; final activation review open (as noted for 062).
- `clinic_branches`: ready for SQLite acceptance (26 of 28) but not finally accepted (as noted for 062).
- `dentists`: **no final sign-off** (the table 40 note of 5 December 2026 says "Branches and Dentists lack final sign-off"). Its dentist test passes (5 tests), but no owner acceptance is recorded.
- Dev database: 2 clinics, 2 branches, 2 demo dentists (`DEMO-DENT-1`, `DEMO-DENT-2`, active), each with one active assignment at their clinic's branch from 2026-01-01, 12 branch working-hour rows. No `clinic_rooms` table yet.

## Findings

1. **The sheet's "ISO 1-7" weekday differs from the existing 0-6 weekday of `branch_working_hours`.** Two conventions would live in one app. I propose following the sheet (1 Monday to 7 Sunday) and converting with `Weekday::isoNumber()` wherever the two are compared.
2. **A dentist is not branch-bound in the database.** The composite keys the sheet asks for (`branch_id` with clinic, `dentist_id` with clinic) can each prove clinic membership, but not that this dentist works at this branch. That needs the assignment check, in the service (see decision C).
3. **`TIME` is not a native SQLite type.** The app stores times as `VARCHAR(5)` "HH:MM" with a pattern check (`branch_working_hours`), which sorts and compares correctly. The sheet says TIME.
4. **Branch-scoped access** is the model, as for rooms ("allowed branches", "a user without that branch is denied"): `clinics/{clinic}/branches/{branch}/dentist-schedules` with `branch.permission:` middleware. The existing dentist screens are platform-wide and are not changed.
5. **Overlap is across branches.** One dentist cannot be in two places, so the overlap rule must look at all of the dentist's schedules in the clinic, not only the current branch. A branch-scoped user then may be refused because of a period at another branch they cannot see; the error must not leak that row (say "overlaps another active period", no branch or time details).
6. **The sheet's `slot_minutes` has no bounds** and nothing says a slot must fit the period.
7. **Appointment conflict checks cannot be built yet.** Whether a change collides with booked appointments waits for 065 and is deferred (decision H), like overlap verification in 062.
8. **Closed or suspended branches** are not effective in the access layer, so they take no new, changed or restored schedules (as in 062, enforced in the service, not by a trigger that reads `clinic_branches`).
9. **PostgreSQL rule.** Step 6 requires a rule test on an approved disposable PostgreSQL database and the table stays open until it passes. None exists (same blocker as 060 and 062).

## Proposal (additive, for your approval)

**Columns** (the eleven proposed, `room_id` as review addition, plus + additive ones):

| Column | Definition |
|---|---|
| id | integer identity, PK |
| clinic_id | required, FK clinics.id, restrictive |
| branch_id | required; with clinic_id a composite FK to clinic_branches(clinic_id, id), restrictive |
| dentist_id | required; with clinic_id a composite FK to dentists(clinic_id, id), restrictive |
| weekday | SMALLINT required, CHECK 1 to 7 (ISO: 1 Monday to 7 Sunday) |
| starts_at_local | required "HH:MM", branch local time, pattern checked (decision A) |
| ends_at_local | required "HH:MM", CHECK starts < ends (no crossing midnight; a late shift is two rows, like working hours) |
| slot_minutes | SMALLINT required, CHECK 5 to 120 and a multiple of 5 |
| effective_from | DATE required, valid date |
| effective_to | DATE optional, valid date, CHECK effective_to >= effective_from |
| status | VARCHAR(40) required, CHECK in ('active', 'inactive'); PHP enum `DentistScheduleStatus` |
| room_id | BIGINT optional; with clinic_id and branch_id a composite FK to clinic_rooms(clinic_id, branch_id, id), restrictive. A null room_id skips the key (SQLite and PostgreSQL both treat a null part as unmatched) |
| + created_at, updated_at | timestamps |
| + deleted_at | archive marker (soft delete) |

**Keys, indexes and triggers.**

- Keys: composite FK (`clinic_id`, `branch_id`) to branches; composite FK (`clinic_id`, `dentist_id`) to dentists; composite FK (`clinic_id`, `branch_id`, `room_id`) to rooms. Unique (`clinic_id`, `id`) for later tables.
- Indexes: (`clinic_id`, `branch_id`, `dentist_id`) as the sheet says; plus (`dentist_id`, `weekday`, `status`) to serve the overlap lookup.
- Slot rule in the database: (`ends - starts` in minutes) is divisible by `slot_minutes` (decision D).
- Triggers reading only this table (safe against the 062 table-rebuild problem): no hard delete; `id`, `clinic_id`, `branch_id`, `dentist_id`, `weekday` and `created_at` fixed; an archived row must be inactive and restore only as inactive; **no two active, unarchived periods of one dentist with the same weekday, overlapping times and overlapping dates** (touching ends allowed, since 08:00-12:00 then 12:00-16:00 is legitimate), with an advisory lock on PostgreSQL as `dentist_branch_assignments` does. The service also checks first, to give a clear message.

**Decisions for you:**

- **A. Time storage.** `VARCHAR(5)` "HH:MM" with a pattern check on both databases, like `branch_working_hours`, instead of a native TIME (which SQLite lacks). Columns keep the sheet's names.
- **B. Weekday.** ISO 1-7 as the sheet says; conversion to the 0-6 working-hours number in one helper.
- **C. Who may be scheduled, enforced in the service.** The dentist is active (`professional_status`), belongs to the same clinic, and has an **active** `dentist_branch_assignment` at this branch that covers the whole effective period (from, and to if given; an open-ended schedule needs an open-ended assignment). The branch is not closed or suspended. A room, if given, is in the same clinic **and** branch, is active and not archived (the 062 "usable" check). Dentist suspended or inactive later: existing schedules stay but are reported unusable; activating or creating is refused.
- **D. Slot rule.** 5 to 120 minutes, a multiple of 5, and the period length must be an exact multiple of the slot (e.g. 08:00-12:00 with 30). Alternative: bounds only, with a final short slot allowed. I recommend exact.
- **E. Working hours.** The period must lie inside one shift of `branch_working_hours` for that weekday, **if** the branch has hours configured for that weekday (none means no restriction, with the screen warning). Branch closures and public holidays are not checked here (they are exceptions, handled when appointments exist). Alternative: do not check hours. I recommend checking.
- **F. Fixed fields and edits.** Clinic, branch, dentist and weekday never change (a different day is a new row, so history stays truthful). Editable: start and end time, slot, room, `effective_to`, and `effective_from` only while the period has not yet started. Every edit re-runs the overlap, assignment and room checks. A period that has started cannot be moved earlier.
- **G. Lifecycle.** Named actions **activate** (inactive to active, re-validated) and **deactivate** (active to inactive); anything else is refused. Only an inactive schedule can be archived (soft delete); restore returns it inactive and re-validates the dentist, branch and room, and checks the overlap again when it is later activated. No hard delete route. A dependency guard for later `appointments` that carries a `schedule_id` column, failing closed on an unexpected shape, is **not needed now** (the sheet says no table uses this one) and I propose to leave it out.
- **H. Deferred.** Conflict checks against booked appointments (before deactivating or shortening a schedule) wait for 065; this needs your written confirmation, like 062 decision F.
- **I. Access.** Branch-scoped permissions `clinic.dentist_schedules.view` (Low), `.create`, `.update` (High), plus `.archive` and `.restore` (High), default deny, branch route middleware under `clinics/{clinic}/branches/{branch}/dentist-schedules`; activate and deactivate need `.update`. Writes also need view. A user sees and changes only schedules of branches where their active membership grants the permission. The dentist and room pickers show only dentists assigned to that branch and rooms of that branch.
- **J. Audit.** A signed event per create, update (only when something changed), activate, deactivate, archive and restore, with ids and field names only (no times as free text beyond ids; codes and weekday number are acceptable).
- **K. PostgreSQL.** Keep the table open at Step 7 until a disposable PostgreSQL database is supplied.
- **L. Dentist sign-off.** `dentists` has no final sign-off. I propose to continue on the SQLite evidence and record that gap, unless you want it closed first.

**Seed proposal (opt-in).** `DemoDentistScheduleSeeder`, local and testing only, for the demo dentist of each demo clinic at the main branch of that clinic, using the existing demo dentist (`DEMO-DENT-<clinic id>`) and, when present, the demo rooms:

| Weekdays (ISO) | Time | Slot | Room | Status |
|---|---|---|---|---|
| 6 Sat, 7 Sun, 1 Mon, 2 Tue, 3 Wed, 4 Thu | 08:00-12:00 | 30 | `ROOM-01` | active |
| 6, 7, 1, 2, 3 | 13:00-16:00 | 30 | `ROOM-02` | active |
| 4 Thu | 13:00-16:00 | 30 | none | inactive (shows the inactive state) |

All from 2026-01-01, no end date, Friday off. The seeder checks each period against the branch working hours (decision E) and skips a period that does not fit rather than forcing it; it skips when the dentist, assignment, or branch is missing or closed, and uses no room when the room table or room is missing. Idempotent by dentist, weekday, start time and effective-from including archived rows; a signed console audit per insert, the batch rolls back if audit storage fails; refuses to run outside local or testing. Added to `DemoDataSeeder` **after `StaffSeeder`** (the dentists are created there; the rooms seeder already runs before it). It would be tested on a database copy only, and run on the dev database only after a backup and your word, after the pending migrations (including 062's) and permission sync.

## Open questions

1. Confirm decisions A to L, in particular D (exact slot fit), E (check branch hours) and F (fixed fields).
2. Should a dentist be allowed one schedule at **two branches on the same day** at different, non-overlapping times? I assume yes (overlap is by time, not branch).
3. Should `effective_to` be required for an inactive-then-archived schedule? I assume not.
4. The 11 [proposed] column definitions and `room_id` as written above.
5. Dari and Pashto weekday names already exist for working hours (`Weekday::label()`); new strings will be machine-drafted and flagged for a native reviewer.

## What exists and what is missing

- Exists, reusable: dentists, assignments, branches, rooms (pending migration), working hours, weekday enum, the 062 pattern, the audit trail, branch permission middleware.
- Missing: everything for `dentist_schedules` itself: migration, enum, model, factory, seeder, permissions, routes, request, service, page, strings, tests.
- Nothing is written to the dev database; no migration or code has been created.

## Step 2 owner approval recorded on 17 December 2026

The owner replied **"Approve as recommended"** to decisions A to L, the 11 proposed columns plus `room_id`, the states and allowed changes, and the seed proposal. This includes deferring checks against booked appointments (decision H) until 065 exists, keeping the table open for the PostgreSQL test (decision K), and continuing without a `dentists` sign-off (decision L).

## Step 7 close | 17 December 2026

The owner replied **"make complete using sqlite"**. I read this as the owner's decision to close table 064 on the SQLite evidence and to waive, for this table, the PostgreSQL rule test and the disposable PostgreSQL database that the sheet asked for. Please correct me if that is not what you meant.

- **What this closes:** checkpoints 22 Automated tests, 23 Acceptance tests and 24 Close, on SQLite only. The Step 6 evidence stands: 16 PHP schedule tests (459 assertions) and 10 frontend tests pass; full PHP suite 1259 tests with only the 14 known patient failures; TypeScript, build, Pint and PHPStan pass.
- **What stays outstanding, recorded openly:**
  - **PostgreSQL:** not tested and not written. The migration refuses PostgreSQL; the PostgreSQL triggers, the overlap lock and the rule test are a known gap for the move to PostgreSQL, the same gap as tables 060 and 062 (which remain open).
  - **Appointment conflicts (decision H):** checks of a change against booked appointments wait for table 065.
  - **Dentists sign-off (decision L):** `dentists` has no final owner sign-off.
  - **Dari and Pashto strings:** machine-drafted, need a native reviewer.
  - **Browser check:** the page has not been looked at in a browser.
  - **Development database:** the 062, 063 and 064 migrations are Pending, permissions are unsynced, no role holds the schedule permissions and the demo schedules are not seeded; each needs a backup and your word.
- **Files changed or added for 064** (git is unusable here, so listed by hand): migration `2026_12_17_090000_create_dentist_schedules_table.php`; `app/Enums/DentistScheduleStatus.php`; `app/Models/DentistSchedules/DentistSchedule.php`; `database/factories/DentistSchedules/DentistScheduleFactory.php`; `database/seeders/DentistSchedules/DemoDentistScheduleSeeder.php` and its line in `DemoDataSeeder.php`; `app/Services/DentistSchedules/DentistScheduleService.php`; `app/Http/Controllers/Clinic/DentistSchedules/DentistScheduleController.php`; `app/Http/Requests/DentistSchedules/DentistScheduleRequest.php`; `routes/dentist-schedules.php` and its line in `bootstrap/app.php`; permission constants in `app/Models/Permissions/Permission.php` and entries in `config/permissions.php`; `dentistSchedulesView` in `HandleInertiaRequests.php`, `global.d.ts` and `app-sidebar.tsx`; page `resources/js/pages/clinic/dentist-schedules/index.tsx`; 44 strings each in `lang/fa-AF.json` and `lang/ps-AF.json`; tests `DentistScheduleSchemaTest.php`, `DentistScheduleAccessTest.php` and `tests/frontend/dentist-schedules.test.tsx`; this note.
- **Next table:** 065 appointments (not opened).

## Step 6 evidence | 17 December 2026

Each Step 6 requirement of the sheet, and the test that covers it (all on isolated in-memory SQLite):

| Sheet requirement | Evidence |
|---|---|
| Valid create and update succeed and are audited | `test_lifecycle_is_audited_and_signed_and_states_move_only_by_named_actions`: create, update, activate, deactivate, archive and restore each write a signed audit event with the actor and the changed fields; `test_failed_audit_rolls_back_every_write` shows an audit failure undoes create, activate, update and archive. |
| Linking another clinic's record is rejected | `test_dentist_room_hours_and_overlap_rules`: a dentist of another clinic, a room of another clinic and a room of a sibling branch are all refused (validation error, and the composite keys refuse them in `test_keys_are_restrictive_and_tenant_safe_including_the_room_in_the_same_branch`). |
| Invalid state change rejected | Activate of an active schedule, deactivate of an inactive one, archive of an active one, any action on an archived one, and a started period's start date are refused (lifecycle and started-period tests); the database also refuses status values other than active and inactive. |
| Overlapping period rejected | Overlap at the same branch and at another branch of the dentist, on activate and on update, is refused; touching ends, inactive and archived rows are allowed; the error never names the other row (overlap test; trigger test in the schema suite). |
| Another clinic cannot read or change rows | `test_permission_matrix_and_tenant_isolation`: a user of another clinic gets 403 on the list and on activate, and the row is unchanged; the sibling-branch user sees an empty list and gets 404 for the row through their own branch URL. |
| A user without that branch is denied | Same test: a user of the same clinic without membership of the branch gets 403; none, write-only and single-write permission sets are refused everywhere except the one action each grants; signed-out requests get 401. |
| PostgreSQL rule test on an approved disposable database | **Not run.** No approved disposable PostgreSQL database exists (same blocker as 060 and 062), and the migration refuses PostgreSQL until the PostgreSQL triggers and overlap lock are written. |

- **Counts:** 8 schema and seeder tests, 8 access and page tests (16 PHP, 459 assertions) and 10 frontend tests pass. Whole frontend suite: 67 files, 259 tests pass. TypeScript, build, Pint and PHPStan pass.
- **Full PHP suite:** 1259 tests, 1245 passed. All 14 failures are in the known patient tests (`PatientContactHttpTest` 4, `PatientCommunicationMethodHttpTest` 3, `PatientBranchAccessHttpTest` 3, `PatientServiceTest` 2, `PatientAllergyAccessTest` 1, `PatientAccessHttpTest` 1), the `Undefined variable $permissions` problem in `PatientController::show` from other work in progress. No schedule, room or dentist test fails.
- **21 Exports: N/A, confirmed by the owner ("Confirm N/A", 17 December 2026).** The sheet asks for no export of dentist schedules.
- **22 Automated tests:** the PHP and frontend tests pass, but the sheet also requires the PostgreSQL rule test, so this stays unticked.
- **23 Acceptance tests and 24 Close:** held back for the same reason, and because checks against booked appointments (decision H) wait for table 065. Dari and Pashto strings still need a native reviewer.
- **Table 064 stays open**, like 060 and 062, until a disposable PostgreSQL database is supplied, the PostgreSQL version of the migration is written, and the rule test passes.
- **Not done on the development database:** migrations (062, 063 and 064) Pending, permissions unsynced, no role grants, demo schedules not seeded. These need a backup and your word.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 11 to 20 (listing, search, sorting, filtering, paging, screen, create, update, archive and restore, localization). The Dari and Pashto strings still need a native reviewer.

## Step 5 evidence | 17 December 2026

- **Screen:** [schedules page](../../resources/js/pages/clinic/dentist-schedules/index.tsx) at `clinics/{clinic}/branches/{branch}/dentist-schedules`, served by the same controller (JSON for API calls, plus the `options` route). It lists dentist, weekday, times, slot length, dates, room code and state, with search by dentist name or registration number, filters for status (all unarchived, active, inactive, archived) and weekday, sort (weekday, start time, start date, status, dentist) and order, rows per page (10 to 100), previous and next with page count, and reset. Create and edit share one form; dentist and weekday are chosen only on create and are never sent on update; the dentist and room pickers show only dentists assigned to the branch and its usable rooms. **One named button per action:** Add schedule, Edit, Activate (inactive rows), Deactivate (active rows), Archive (inactive rows, with confirmation) and Restore (archived rows, which return inactive). Each button appears only if the user holds the permission.
- **States:** validation errors under each field and a general line for overlap or state errors; empty state; loading state (busy list, "Loading..." status, disabled buttons); a read-only note when the user can view but not change; and an access-denied message when an action is refused with 403 (for example after a permission is withdrawn).
- **Direction and language:** the page follows the interface direction; in right-to-left languages the weekday lists start on Saturday; times, dates, numbers and room codes are always left to right and dentist names use automatic direction. 44 new strings in Dari and Pashto (screen labels and the server messages of the form request and service), **machine-drafted and needing a native reviewer**. Weekday names reuse the existing ones.
- **Sidebar:** a "Dentist schedules" link for the user's current branch, shown only with `clinic.dentist_schedules.view`.
- **Tests:** [page tests](../../tests/frontend/dentist-schedules.test.tsx) 10: direction and list content, Saturday-first weekday list, empty state, one button per allowed action, hidden actions and read-only note, search, paging and reset, create versus edit (dentist and weekday never sent on update), validation errors, action routes with archive confirmation, server error and access-denied message. One more PHP test checks the page props, filters, options and abilities per permission set, the sidebar flag and the JSON form. Now 16 PHP schedule tests pass (459 assertions). Whole frontend suite: 67 files, 259 tests pass. TypeScript has no errors; the production build succeeds; PHPStan and Pint pass on my files.
- **Not verified:** I have not looked at the page in a browser, because I do not sign in for you. The Dari and Pashto right-to-left layout is checked only through attribute and order tests. Full PHP suite not run. The development database is unchanged: migrations Pending, permissions unsynced, no role holds the schedule permissions, so the link is hidden for everyone until you approve those steps.

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 10, including the audit detail (old and new weekday, times, dates and slot length recorded with ids and field names).

## Step 4 evidence | 17 December 2026

- **Permissions (default deny):** `clinic.dentist_schedules.view` (Low), `.create`, `.update`, `.archive` and `.restore` (High), added to the permission catalog (preview shows them as additions; no sync run, no role grants made). Activate and deactivate need `.update`. Every route also needs view, so a write permission alone gets nothing.
- **Routes** in [dentist-schedules.php](../../routes/dentist-schedules.php) under `clinics/{clinic}/branches/{branch}/dentist-schedules`, each guarded by the branch-permission middleware: GET (list, JSON until Step 5; search by dentist name or registration number, status, weekday, dentist, sort, 10 to 100 per page), GET `options` (dentists actively assigned to the branch and usable rooms of the branch; needs create or update), POST, PUT `{schedule}`, PATCH `{schedule}/activate`, `/deactivate`, `/archive`, `/restore`. No delete route.
- **Validation:** the [request](../../app/Http/Requests/DentistSchedules/DentistScheduleRequest.php) takes dentist and weekday (1 to 7) on create only (rejected on update), `HH:MM` times with end after start, slot 5 to 120 in steps of 5 that divides the period exactly, real `Y-m-d` dates with the end not before the start, and an optional room id. Status, clinic, branch and id fields are rejected.
- **Service:** [DentistScheduleService](../../app/Services/DentistSchedules/DentistScheduleService.php) checks the actor against the exact branch, scopes every query to that clinic and branch, locks the row inside a transaction and records a signed audit event for create, update (only when something changed), activate, deactivate, archive and restore. A schedule is created inactive. On every write it checks: the branch is not closed; the dentist is active, of this clinic and has an active assignment at this branch covering the whole period; the room is active, not archived and of this branch; the period lies inside one branch shift when the branch has hours for that weekday; and, whenever the result is active, no overlap with another active period of the dentist at any branch (the error never names the other row). Activate and deactivate are refused if the schedule is already in that state; archive needs an inactive schedule; restore returns it inactive after re-checking dentist, room and hours; the start date of a period that has started cannot change; an archived schedule cannot be edited or activated. The database triggers remain as the second line of defence and an overlap trigger error is translated to the same message.
- **Closed or suspended branches:** memberships of such branches are not effective, so they take no new or changed schedules (403, tested).
- **Audit:** field names, ids, weekday, times, dates and slot length only; nothing about the dentist beyond the id. A failed audit rolls back every write (tested for create, activate, update and archive).
- **Decision for your attention (audit detail):** decision J said "ids and field names"; I also record the old and new weekday, times and dates, since they are the substance of the change and carry no personal data.
- **Tests:** [access tests](../../tests/Feature/DentistScheduleAccessTest.php) 7 tests: lifecycle with signed audits and invalid state changes; validation and forbidden fields; dentist, room, branch-hours and overlap rules including a period at another branch and touching ends; started period, closed and suspended branches; a permission matrix (none, write without view, view plus one write permission each, signed out), a user of a sibling branch, another clinic and a schedule through the wrong branch URL; listing, search with wildcard escaping, filters, sort and paging, options; failed-audit rollback. With the schema tests, 15 pass (418 assertions); with the room tests, 35 pass (807). Pint and PHPStan pass on my files.
- **Full PHP suite:** not run. A filtered run of 158 tests (including the permission catalog tests) shows only the known `Undefined variable $permissions` failures in `PatientController::show` (patient tests).
- **Not done:** no screen yet; development database unchanged (migrations Pending, permissions unsynced); PostgreSQL test and PostgreSQL migration still open.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 01 to 05, including the inactive Thursday seed example moving to 09:00-11:00.

## Step 3 evidence | 17 December 2026

- [Migration](../../database/migrations/2026_12_17_090000_create_dentist_schedules_table.php): the eleven sheet columns plus `room_id`, `created_at`, `updated_at`, `deleted_at`. Composite keys (`clinic_id`, `branch_id`) to branches, (`clinic_id`, `dentist_id`) to dentists, (`clinic_id`, `branch_id`, `room_id`) to rooms, all restrictive, and restrictive key to clinics; unique (`clinic_id`, `id`); indexes (`clinic_id`, `branch_id`, `dentist_id`) and (`dentist_id`, `weekday`, `status`). Checks: weekday 1 to 7; times `HH:MM` and start before end; slot 5 to 120, a multiple of 5 and dividing the period exactly; valid dates and `effective_to` not before `effective_from`; status active or inactive; an archived row is inactive. Triggers (this table only): no hard delete; clinic, branch, dentist, weekday, id and creation time fixed; restore only as inactive; no overlap of active, unarchived periods of one dentist (same weekday, overlapping times and dates, any branch; touching ends allowed). SQLite only, like 062; it refuses other drivers.
- **Left to the service at Step 4**, as approved: dentist active and assigned at the branch over the whole period, period inside one branch shift, room usable, closed or suspended branch refused, the named actions and `effective_from` editable only before the period starts. **The PostgreSQL version of the overlap lock is not written** (the migration refuses PostgreSQL), so that stays with the PostgreSQL blocker.
- [Enum](../../app/Enums/DentistScheduleStatus.php), [model](../../app/Models/DentistSchedules/DentistSchedule.php) with SoftDeletes (editable: times, slot, dates and room only; status and identity are guarded), [factory](../../database/factories/DentistSchedules/DentistScheduleFactory.php).
- [Seeder](../../database/seeders/DentistSchedules/DemoDentistScheduleSeeder.php): local and testing only; for the demo dentist of each demo clinic at the main branch, ISO weekdays 6, 7, 1 to 4 08:00-12:00 in `ROOM-01` and 6, 7, 1 to 3 13:00-16:00 in `ROOM-02`, all active, slot 30. **Change from the approved plan, for your attention:** the plan had an inactive Thursday 13:00-16:00 row, but the demo branches close at 12:00 on Thursday and decision E says such a period is skipped, so the inactive example is Thursday 09:00-11:00 with no room. Skips periods outside branch hours, missing dentists or assignments and closed branches; no room when none exists; idempotent including archived rows; signed console audit per insert; rolls back on audit failure; refuses outside local and testing. Added to [DemoDataSeeder](../../database/seeders/DemoDataSeeder.php) after `StaffSeeder`.
- **Seeder on a copy of the development database** (pending migrations applied to the copy only, rooms seeded first): 12 schedules per demo clinic (11 active, 1 inactive), 24 signed audits, and a second run added nothing. The copy was deleted. The development database is unchanged.
- [Schema and seeder tests](../../tests/Feature/DentistScheduleSchemaTest.php) 8 tests, 179 assertions: replay, indexes and rollback refusal; tenant-safe keys including a room of a sibling branch or another clinic; field bounds; overlap across branches with touching, inactive and archived allowed; fixed identity, no delete; archive and restore; seeder idempotence, audit without text, skipped or misfit data; rollback on failed audit, no-room run and production refusal. With the room and dentist tests, 20 pass (420 assertions). Pint and PHPStan pass on my files.
- **Not run:** the full PHP suite (other work is in progress in the repo); no PostgreSQL test.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A, confirmed by the owner on 17 December 2026: the sheet asks for no export of dentist schedules) | [x] 22 Automated tests (SQLite only; PostgreSQL waived by the owner) | [x] 23 Acceptance tests | [x] 24 Close

Owner approved Step 2 and accepted Step 3 (checkpoints 01 to 05) on 17 December 2026. Owner accepted Step 4 (06 to 10). Owner approved Step 2 and accepted Steps 3 to 5, confirmed 21 N/A and closed the table on SQLite evidence on 17 December 2026 (PostgreSQL waived). Next table after this one: 065 appointments (not opened).
