# 177 appointment_holds | Step 1 re-inspection | 31 December 2026

**Result: the table is already built. Nothing was rebuilt or changed. This file is the only addition.** The full history and the owner's recorded approvals are in the [30 December record](appointment-holds-177-step1-inspection-2026-12-30.md).

## What exists

| Part | File |
|---|---|
| Migration (12 columns, keys, indexes, triggers) | [2026_12_31_180000_create_appointment_holds_table.php](../../database/migrations/appointments/2026_12_31_180000_create_appointment_holds_table.php) |
| Model, enum, factory, demo seeder | [AppointmentHold](../../app/Models/Appointments/AppointmentHold.php), [AppointmentHoldStatus](../../app/Enums/AppointmentHoldStatus.php), [factory](../../database/factories/Appointments/AppointmentHoldFactory.php), [seeder](../../database/seeders/Appointments/DemoAppointmentHoldSeeder.php) |
| Request, service, session proof, audit, policy | [request](../../app/Http/Requests/Appointments/AppointmentHoldRequest.php), [service](../../app/Services/Appointments/AppointmentHoldService.php), [proof](../../app/Services/Appointments/AppointmentHoldProof.php), [audit](../../app/Services/Appointments/RecordsAppointmentHolds.php), [policy](../../app/Policies/AppointmentHoldPolicy.php) |
| Routes, controller, React page | [routes](../../routes/appointment-holds.php), [controller](../../app/Http/Controllers/Clinic/Appointments/AppointmentHoldController.php), [page](../../resources/js/pages/clinic/appointment-holds/index.tsx) |
| Tests | [schema](../../tests/Feature/AppointmentHoldSchemaTest.php), [access](../../tests/Feature/AppointmentHoldAccessTest.php), [frontend](../../tests/frontend/appointment-holds.test.tsx), [browser, opt-in](../../tests/Browser/AppointmentHoldBrowserTest.php) |

**Run today:** the two PHP hold test files on in-memory SQLite, 18 passed (469 assertions). The hold frontend file, 14 passed. The browser test, the wider suites (106 PHP and 52 frontend tests in the earlier record), the build and static analysis were not rerun.

**Commit state:** part of the work is in commit `fc791c8` ("test"). Later changes, the page, the frontend test and the browser test are uncommitted, in a folder that also holds other tables' uncommitted work.

**Another builder:** no linked session is working on 177 now. The table 173 session's transcript says at one point that 177 was being built. I found no linked session that shows doing that build.

## What is missing

1. Owner acceptance of checkpoints 22 (automated tests) and 23 (acceptance tests), then 24 (close).
2. The development database has 209 tables and no `appointment_holds`; the migration is not recorded there. The demo seeder has therefore not run there.
3. The three `clinic.appointment_holds.*` permissions are not in the development database. In the role matrix only `clinic_admin` (wildcard `clinic.*`) would receive them on a sync. Receptionist and dentist are not listed for them.
4. PostgreSQL: the migration refuses any driver other than SQLite.
5. Native-language review of Dari and Pashto.

## Legacy table

No match in `D:\dental\dentalMIS`, so there are **no legacy fields to list** and nothing to import. Checked: source, SQL and PHP files for hold names and `hold_token`, and the schemas of 127 SQLite files. Some legacy `storage` folders refused access to the text search. PostgreSQL was not queried.

## Dependencies (development database, read-only)

| Table | Exists | Rows | Written sign-off |
|---|---|---|---|
| clinics | yes | 2 | Yes, [5 December](../../P05-module-review.md), SQLite |
| clinic_branches | yes | 2 | Yes, [Table 29, 7 December](Dental-MIS-v5.1-CRUD-inspection.md), SQLite |
| patients | yes | 6 | Yes, [Table 49, 7 December](Dental-MIS-v5.1-CRUD-inspection.md), SQLite |
| dentists | yes | 2 | Counted as signed off by the owner on [27 December](laboratory-cases-148-step1-inspection-2026-12-27.md) |
| clinic_rooms | yes | 0 | **No final sign-off.** [Table 062](rooms-062-step1-inspection-2026-12-16.md) is accepted through Step 5; 22 to 24 are open |

## Columns, states and allowed changes as built

**Columns:** `id`, `clinic_id`, `branch_id`, `dentist_id`, `patient_id`, `room_id` (optional), `starts_at`, `ends_at`, `expires_at`, `hold_token_hash`, `status`, plus `deleted_at` (approved on 30 December). SQLite stores the times as validated UTC text and the keys as integers.

**States:** `held`, `converted`, `released`, `expired`, enforced by a CHECK and a PHP enum.

**Changes:** create as `held`; `held` to `converted` (before expiry, books a confirmed appointment), `released` (before expiry) or `expired` (at or after expiry). The other three states are final. No field editing and no hard delete. Archive and restore only for released or expired holds; restore keeps the status.

**Difference from the sheet:** the sheet lists indexes on `clinic_id`, `branch_id`, `dentist_id`, `patient_id`, `room_id`. The build has one index over those five together, plus dentist, room and expiry indexes. `patient_id` therefore has no index of its own beyond its place in the five-column one.

## Proposed additive changes

None is needed to finish 177 on SQLite. Each item below happens only if you approve it.

## Questions

1. Accept checkpoints 22 and 23 on the recorded evidence plus today's rerun, and close 177? **Recommendation:** yes, for SQLite only, with items 2 to 5 above recorded as open. Say "rerun first" if you want the wider suites and browser test run again before deciding.
2. `clinic_rooms` has no final sign-off. Keep it as a recorded gap for 177? **Recommendation:** yes. This was already approved on 30 December; table 062 stays open.
3. Add a separate `patient_id` index in a new migration? **Recommendation:** no. The five-column index was approved, and the hold screen does not look holds up by patient alone.
4. Should receptionist and dentist get the three hold permissions? **Recommendation:** receptionist yes, dentist not yet. Converting also needs appointment view and create, which neither role has in the matrix, so a receptionist could hold and release but not convert unless you approve those too.
5. Apply the migration to the development database? **Recommendation:** yes, when you want to try the screen: back up `database/database.sqlite` first and run only this migration's path. It needs your word.
6. Commit the 177 files? **Recommendation:** yes, after closure, staging only 177 changes, since shared files hold other tables' work. It needs your word.
