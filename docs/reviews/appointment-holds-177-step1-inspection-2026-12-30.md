# 177 appointment_holds | Inspection and approval request | 30 December 2026

R3.1 · S02 Room/dentist scheduling & appointments · M · Working days 326–327

**Owner approval received on 30 December 2026.** The owner replied **“Approve as recommended”** for Steps 1–2 and authorized Step 3. This covers the 11 columns and nullable `deleted_at`, the transitions and safeguards below, proceeding on the documented SQLite evidence with the parent and legacy gaps open, and no exports.

## Inspection

- **New app.** No migration, model, route, service, React page, policy, factory, seed, permission or test for appointment holds was found in the worktree. The development SQLite schema has 209 tables and no `appointment_holds`. [ClinicRoomService](../../app/Services/ClinicRooms/ClinicRoomService.php#L29) already checks for this table. Any row referencing the room, including a historical or soft-deleted hold, would prevent room archival. Preserve that safeguard. The sheet lists no downstream table.
- **Legacy app at `D:\dental\dentalMIS`.** No matching source definition, SQL or migration was found. The legacy RBAC seeder has appointment permissions. A read-only schema search of 77 SQLite files including `database.sqlite`, `p03_dev.sqlite`, backups and test fixtures found no matching table or `hold_token_hash` column. **No legacy fields identified.** The configured local PostgreSQL endpoint refused the read-only schema connection. Its fields remain unverified. No import is proposed.
- **Existing scheduling.** [AppointmentService](../../app/Services/Appointments/AppointmentService.php#L153) already reserves pending appointments until `pending_expires_at` and checks appointments on booking and rescheduling. The [appointments migration](../../database/migrations/appointments/2026_12_17_100000_create_appointments_table.php) has SQLite overlap triggers for appointments only. Independent hold checks would allow a booking and a hold to claim the same slot. Conversion also needs a clinic service, which is absent from the 11 columns.

## Parent evidence

All five tables exist in the development database. The four tenant parents have unique keys on `(clinic_id, id)`. Rooms also have a unique key on `(clinic_id, branch_id, id)`.

| Parent | Written evidence and limits |
|---|---|
| clinics | [Owner sign-off, 5 December](../../P05-module-review.md#L345), SQLite scope. |
| clinic_branches | [Table 29 accepted, 7 December](Dental-MIS-v5.1-CRUD-inspection.md#L1095), SQLite only. |
| patients | [Table 49 accepted, 7 December](Dental-MIS-v5.1-CRUD-inspection.md#L1500), disposable SQLite. |
| clinic_rooms | [Table 062](rooms-062-step1-inspection-2026-12-16.md#L55) records SQLite evidence. Checkpoints 22–24 remain open pending PostgreSQL verification. |
| dentists | [Table 148](laboratory-cases-148-step1-inspection-2026-12-27.md#L137) records owner agreement on 27 December to count dentists as signed off for that work. No separate final Table 39 acceptance located. |

**Decision approved** — Use the available SQLite room evidence and the dentist precedent for 177 while keeping the parent gaps on record. Proceed without legacy import. Earlier sign-offs remain unchanged.

## Proposed schema

All 11 requested definitions are retained. All are required except `room_id`. Foreign keys restrict deletion.

| Column | Type | Rule |
|---|---|---|
| id | BIGINT identity | Primary key |
| clinic_id | BIGINT | References clinics.id, derived from signed-in context |
| branch_id | BIGINT | With clinic_id references clinic_branches(clinic_id, id) |
| dentist_id | BIGINT | With clinic_id references dentists(clinic_id, id) |
| patient_id | BIGINT | With clinic_id references patients(clinic_id, id) |
| room_id | BIGINT nullable | With clinic_id and branch_id references clinic_rooms(clinic_id, branch_id, id) |
| starts_at | TIMESTAMPTZ | Future at creation |
| ends_at | TIMESTAMPTZ | Strictly after starts_at |
| expires_at | TIMESTAMPTZ | Future at creation, no later than starts_at |
| hold_token_hash | CHAR(64) | Unique server-generated token digest, 64 lowercase hex characters |
| status | VARCHAR(40) | CHECK and PHP enum, held, converted, released, expired |

- **One extra column proposed** — nullable `deleted_at` (TIMESTAMPTZ) for SoftDeletes. No appointment FK or extra lifecycle timestamps. Record the resulting appointment ID in the conversion audit.
- Use SQLite integer identity and foreign keys and validated UTC timestamp text as in appointments. Retain the requested PostgreSQL types in the design. The existing appointments migration rejects PostgreSQL. SQLite testing cannot certify PostgreSQL concurrency.
- Add the requested index on `(clinic_id, branch_id, dentist_id, patient_id, room_id)` and indexes for dentist and room overlap and branch expiry lookups. Preserve all earlier migrations.
- Default to 30 minutes with a requested range of 5–1440 minutes, capped at slot start, matching pending appointments. Generate a random secret and retain only its hash on the hold. Bind token proof for conversion to the creating session. Exclude both values from logs, errors, audits, page data, URLs and exports.

## Proposed workflow and additive changes

| Action | From | Result and guard |
|---|---|---|
| Hold | New | Create held after scope, availability, schedule and time checks. |
| Convert | held | Before expiry, verify token and appointment-create permission, select an active clinic service and create a confirmed appointment for the exact slot and parties in one transaction. Mark converted only if booking succeeds. |
| Release | held | Before expiry, free the slot and mark released. |
| Expire | held | At or after expiry, mark expired. Also expire due rows automatically on scheduling writes within scope. |

Reject all other moves. Converted, released and expired are terminal. No direct field editing or reopening. To change a slot, release and create a new hold.

- Add shared conflict checks to hold creation, conversion, appointment booking, walk-ins and rescheduling. Keep the existing pending appointment workflow. Serialize competing writes before checking occupancy and recheck expiry inside the transaction. Add database guards in both directions. Use half-open intervals, dentist buffers and room rules. Lapsed holds immediately stop blocking, even before cleanup. A failed conversion rolls back atomically. A stale token cannot consume a replacement hold.
- Restrict all reads and writes to the authenticated clinic and authorized branches. Enforce clinic-wide dentist conflicts at the database boundary without exposing another branch’s records. Verify dentist assignment and schedule, patient visibility and room eligibility. Use default-deny policies and branch permissions for Staff and Clinical users, Form Requests, named actions and an audit record for each change.
- **Archive and Restore** only for released or expired history, after authorization, dependency, retention and protected-code checks. Restore revalidates scope, links and conflicts and preserves the terminal status. Keep converted history protected. No hard delete.
- Add a factory, fictional demo data, scoped routes and a React list with search, sorting, filters, pagination, named actions, loading, empty, validation and denied states. Test English and right-to-left Dari and Pashto. Propose exports as N/A because no export workflow was requested and token material is sensitive.

## Verification planned after approval

Run in-memory SQLite migrations and integrity tests, then use independent connections on a disposable SQLite file to race holds against holds and bookings, including replacement at expiry and stale conversion. Verify successful and rejected transitions, rollback, audits, token redaction, tenant and branch denials, archive and restore, booking regressions and localized UI states. Record the diff review and test results before requesting closure.

## Step 3 evidence | 30 December 2026

**Owner accepted Step 3 on 30 December 2026.** The owner replied “Accept Step 3”, accepting checkpoints 03–05 on the SQLite evidence below.

- [Migration](../../database/migrations/appointments/2026_12_31_180000_create_appointment_holds_table.php) adds the approved 12 columns, restrictive tenant and branch keys, the five-column index, a unique digest and dentist, room and expiry indexes. Triggers reject invalid changes, replacement, hard deletion, early expiry, stale release or conversion, and conflicting writes to either scheduling table. Empty rollback removes the two triggers on appointments. Rollback with retained holds is refused.
- [Model](../../app/Models/Appointments/AppointmentHold.php) and [enum](../../app/Enums/AppointmentHoldStatus.php) provide branch scoping, guarded fields, UTC date casts, soft deletion and terminal states. The model hides the digest and uses the transaction’s PDO connection for inserts so Laravel query events do not carry the digest.
- [Factory](../../database/factories/Appointments/AppointmentHoldFactory.php) and [demo seeder](../../database/seeders/Appointments/DemoAppointmentHoldSeeder.php) use random token digests. The local/testing seeder creates and immediately releases one fictional hold per eligible demo branch, leaving no occupied time or reusable token. Both actions are audited in one transaction. It skips branches with existing hold history. The only edits in [DemoDataSeeder](../../database/seeders/DemoDataSeeder.php) for 177 are one import and one call after appointments.
- [Schema tests](../../tests/Feature/AppointmentHoldSchemaTest.php) cover replay in memory, restrictive keys, date and digest checks, immutable fields, transitions, retention, half-open intervals, independent room and dentist conflicts, booking and rescheduling, pending-expiry extension, audit rollback and token redaction. A separate disposable SQLite file tests two connections with clocks fixed at the exact expiry boundary. The first replacement succeeds, both competing writes encounter SQLite's write lock, both retries fail on the committed reservation and the original hold cannot convert.

**Scope and remaining work.** SQLite only. No persistent database migration, demo run on the development database, role grant or PostgreSQL verification. Step 4 must enforce authorization, handle token proof and audit user actions, apply schedule and buffer rules, expire lapsed rows and perform conversion and appointment creation atomically. The database guards alone do not create an appointment on conversion. The full application suite and UI acceptance remain pending.

**Final verification** — The nine appointment, appointment event, appointment hold, dentist schedule and clinic room test files passed on disposable SQLite, **78 tests and 1,898 assertions**, including seven new hold tests. PHPStan level 7 passed on the five new application and database files. Pint passed on those files and the new test. The shared demo seeder passed PHP syntax validation. Diff review preserved its existing unrelated credit-note changes and left previous migrations intact.

## Micro-checkpoints

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [ ] 06 Validation | [ ] 07 Service | [ ] 08 Authorization

[ ] 09 Audit | [ ] 10 HTTP | [ ] 11 Listing | [ ] 12 Search

[ ] 13 Sorting | [ ] 14 Filtering | [ ] 15 Pagination | [ ] 16 React UI

[ ] 17 Create | [ ] 18 Update | [ ] 19 Delete / restore | [ ] 20 Localization

[x] 21 Exports (N/A approved, no export requested and tokens are sensitive) | [ ] 22 Automated tests | [ ] 23 Acceptance tests | [ ] 24 Close

**Owner and date** — Owner in chat, 30 December 2026, checkpoints 01–05 and 21 (N/A). Stop after 177. Table 178 is outside this review.
