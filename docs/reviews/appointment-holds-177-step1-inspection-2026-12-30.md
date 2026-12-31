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

## Step 4 evidence | 30 December 2026

**Owner accepted Step 4 on 30 December 2026.** The owner replied “Accept Step 4”, accepting checkpoints 06–10. The JSON list and action endpoints provide the backend for Step 5.

- **06 Validation.** [AppointmentHoldRequest](../../app/Http/Requests/Appointments/AppointmentHoldRequest.php) accepts patient, dentist, optional room, branch-local start, duration and optional hold minutes. Durations use the appointment range of 5–480 minutes in five-minute increments, then must match the dentist’s slot grid. Hold duration defaults to 30 minutes and accepts 5–1440, capped at slot start. Convert accepts only an active clinic service ID. Other actions take no business fields. Unexpected fields including status, clinic, digest and token are rejected.
- **07 Service.** [AppointmentHoldService](../../app/Services/Appointments/AppointmentHoldService.php) uses transactions, the existing SQLite immediate writer mode, named actions and [shared booking checks](../../app/Services/Appointments/ChecksAppointmentSlots.php). Dentist conflicts return only a busy flag for a dentist assigned to the authorized branch, including buffered time across branches. Rooms, patients and row lookups use branch scope. Booking, walk-ins, rescheduling and hold creation check live reservations. Scheduling writes expire due holds in the authorized branch. A lapsed hold no longer reserves time even before that update.
- **Conversion.** [Session proof](../../app/Services/Appointments/AppointmentHoldProof.php) binds a random nonce to the creating user and session. The client never submits a token or receives a digest. Conversion marks the hold converted inside the transaction, then books the exact slot via [AppointmentService](../../app/Services/Appointments/AppointmentService.php) with its own checks, number allocation and appointment event. A booking or audit failure rolls back the entire operation. Expired conversion attempts persist an audited expiry and return a validation error.
- **08 Authorization.** [The policy](../../app/Policies/AppointmentHoldPolicy.php) checks current branch membership, view plus the matching create or update permission, and denies unknown actions. Conversion also requires appointment view and create. Archive and restore require hold update, released or expired history, and clearance of [retention and protected-status checks](../../config/appointment_holds.php). No dependent table references holds. Restore rechecks patient, dentist, room, schedule and conflicts without reopening the hold.
- **09 Audit.** [Signed audit records](../../app/Services/Appointments/RecordsAppointmentHolds.php) capture the branch, allowed field changes and the resulting appointment ID on conversion. The token and digest are excluded. The tests verify audit signatures and rollback when the conversion audit fails.
- **10 HTTP.** [Routes](../../routes/appointment-holds.php) and [controller](../../app/Http/Controllers/Clinic/Appointments/AppointmentHoldController.php) provide a private, branch-authorized JSON list and options, POST creation and PATCH convert, release, expire, archive and restore. The list supports search, date and status filters, sorting and pagination. The [access tests](../../tests/Feature/AppointmentHoldAccessTest.php) use the same [fixture helpers](../../tests/Support/BuildsAppointmentBranch.php) as the existing appointment tests.

**Access configuration.** The catalog defines `clinic.appointment_holds.view`, `.create` and `.update`. Automatic approval review rejected assigning all three to receptionist and dentist roles without explicit approval for those roles. No role mapping or persistent grant was made for 177. Tests use disposable branch roles. No deployment, database migration on persistent data, permission sync or PostgreSQL verification was performed.

**Review scope.** Workspace commit `fc791c8` appeared during the work and includes part of Step 4. Review covers the table-related changes against its parent plus the working tree. Unrelated changes and the existing commit were left intact.

**Final Step 4 verification.** The appointment, hold, event, room, dentist schedule, permission catalog and administrator baseline suites passed on disposable SQLite with **103 tests and 2,428 assertions**, including eight hold access tests. The two-connection schema test used a temporary SQLite file. The focused PHPStan level 7, Pint, evidence-link and diff whitespace checks passed. The full application suite was outside this run.

## Step 5 evidence | 31 December 2026

**Owner accepted Step 5 on 31 December 2026.** The owner replied “Accept Step 5”, accepting checkpoints 11–20. The [React workflow](../../resources/js/pages/clinic/appointment-holds/index.tsx) is available under Scheduling → Appointment holds at `/clinics/{clinic}/branches/{branch}/appointment-holds`. The [sidebar](../../resources/js/components/app-sidebar.tsx) uses a [server-authorized branch URL](../../app/Http/Middleware/HandleInertiaRequests.php). The controller preserves the JSON list for API clients and supplies Inertia with the branch, permitted picker options, actions and server time. No role grants were changed.

- **11–15.** The list shows the patient, number, dentist, room, branch-local slot, state and expiry. Search covers patient names and numbers, dentist names and room codes. Date and status filters include archived records. Five sort fields, both directions, page sizes of 10, 25, 50 and 100 and previous/next navigation are available.
- **16–19.** New hold opens a form with patient search, dentist, optional room, branch-local start, duration and hold time. Convert asks for a service. Release, expire, archive and restore each have their own confirmation and endpoint. Expiry disables a stale conversion or release, including while its dialog is open. Views include loading, empty, validation and access-denied states. No raw token or digest is passed to the page.
- **20.** English uses the source labels. All 57 UI labels checked have entries in both [Dari](../../lang/fa-AF.json) and [Pashto](../../lang/ps-AF.json). Branch times and patient numbers remain left-to-right. Both locales also have form and scheduling validation messages. Native-language review remains open.

**Verification**

- **105 PHP tests and 2,520 assertions passed** across scheduling, permissions and administrator baselines on disposable SQLite. [Hold access tests](../../tests/Feature/AppointmentHoldAccessTest.php) include authorized and denied Inertia pages, viewer-only data, hidden token fields, locale direction and translated validation.
- **52 frontend tests passed** across the [hold workflow](../../tests/frontend/appointment-holds.test.tsx), appointments and [sidebar](../../tests/frontend/app-sidebar.test.tsx). Tests cover the action buttons and payloads, expiry during conversion, pagination, filters, validation and RTL dialogs.
- The production build passed after rebuilding the Vite manifest for the new page. The build reported an optional font fallback optimization warning. TypeScript, focused frontend lint, PHPStan, focused Pint, PHP syntax and whitespace checks passed. The middleware PHPDoc was corrected to include its existing credit-note and refund links. Finance behavior is unchanged.
- Headless Chrome rendered the production assets with synthetic Inertia data in English, Dari and Pashto at 320, 390, 768 and 1366 pixels. The list, creation dialog and conversion dialog had the expected direction and no horizontal overflow in all 12 combinations. The browser check used intercepted local responses. Server authorization and database writes were tested separately. Live user acceptance, PostgreSQL and the full application suite were outside this check.

## Step 6 evidence | 31 December 2026

**Owner acceptance pending for checkpoints 22 and 23.** The following checks used synthetic data on disposable SQLite databases.

| Acceptance case | Evidence |
|---|---|
| Valid create and update | [HTTP and service tests](../../tests/Feature/AppointmentHoldAccessTest.php) verified a confirmed booking, appointment event, signed audits and exclusion of token material. A simulated audit failure rolled back the hold transition, appointment, event and number allocation. |
| Foreign links | Requests rejected another clinic’s dentist, patient, room and service, plus a room in another branch. [Database tests](../../tests/Feature/AppointmentHoldSchemaTest.php) exercised composite foreign keys. |
| Invalid transitions | Tests rejected early expiry, repeated conversion, release after conversion, protected archive and conflicting restore. At the exact expiry boundary, another patient reserved the slot. The old conversion failed and only the replacement patient received an appointment. Two independent SQLite writers also competed for a lapsed slot. |
| Another clinic or a user outside the branch | Both actors received 403 for the list, options, create and all five named updates. Their own lists excluded the hold. Using the target ID under their authorized branch returned 404 for every update. The original hold and its creation audit were unchanged. |

**Test results**

- **106 PHP tests passed with 2,555 assertions** across appointments, appointment holds, dentist schedules, clinic rooms, the permission catalog and administrator baselines. **52 frontend tests passed** across appointment holds, appointments and the sidebar.
- **One additional browser test passed with 16 PHP assertions** and checks in [Playwright](../../tests/Browser/appointment-holds.cjs). The [browser fixture](../../tests/Browser/AppointmentHoldBrowserTest.php) started a local Laravel server with its own temporary database, test users and database sessions. Chrome signed in normally and exercised the built React page. The original session retained conversion after reload. A separate login by the same user could release the hold but could not see Convert. A user without permissions saw access denied and no patient number.
- Chrome verified a conflict message both during a live hold and after booking. Release, archive, filtering, restore, rebooking and conversion produced six hold audits and one confirmed appointment. The 08:00 Kabul slot persisted as 03:30 UTC. Switching to Dari and Pashto applied RTL to the document and page without horizontal overflow.
- The browser test is opt-in. With the production build present and the Vite development server stopped, set `PLAYWRIGHT_CORE_PATH` to the installed Playwright Core module and `CHROME_PATH` to Chrome. Run `php vendor/bin/phpunit tests/Browser/AppointmentHoldBrowserTest.php` with the testing configuration and the default SQLite database set to `:memory:`. The test creates and removes its own file for the server.

## Step 7 review | 31 December 2026

**Final owner sign-off pending.** Reviewed the table-specific changes from `a1481e1` through `fc791c8` and the working tree, including the new page and browser files. Checked shared booking and rescheduling logic, overlap triggers, branch permissions, session proof, audit fields, controller responses, navigation and localization. No blocking issue was found within the approved SQLite scope. Focused PHPStan, Pint, syntax, browser script lint and formatting and diff whitespace checks passed.

No persistent database migration, permission sync, role grant or deployment was performed. PostgreSQL, the full application suite and native-language review remain unverified. The approved legacy and parent evidence limits above still apply. The browser test is automated and owner acceptance remains separate.

## Micro-checkpoints

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A approved, no export requested and tokens are sensitive) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close (SQLite only, see Closure below)

**Owner and date** — Owner in chat, 30 December 2026 for 01–10 and 21 (N/A), 31 December 2026 for 11–20. Stop after 177. Table 178 is outside this review.

## Closure | 31 December 2026

**Owner closed table 177 on 31 December 2026.** The owner replied “Accept and close 177” to the question “Do you accept checkpoints 22–23 and close table 177 for SQLite only?”. This accepts checkpoints 22 and 23 and closes 24. It supersedes the “pending” notes in the Step 6 and Step 7 sections above.

**Test results at closure.** Rerun on 31 December: the two hold PHP files on in-memory SQLite, 18 passed (469 assertions), and the hold frontend file, 14 passed. The wider suites and the browser test were not rerun; their results above are the earlier ones. See the [re-inspection record](appointment-holds-177-reinspection-2026-12-31.md).

**Open after closure.** PostgreSQL, native-language review of Dari and Pashto, the `clinic_rooms` (table 062) sign-off, the development database migration, permission sync and role grants, and committing the uncommitted 177 files. Closure approves none of the last three. Table 178 is not opened.
