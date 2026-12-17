# 062 clinic_rooms | S02 | 16 December 2026

## Step 1 inspection

**New app.** No migration, model, factory, seeder, route, service, policy, permission, language string or React page exists for `clinic_rooms`. Nothing in the app yet refers to a room.

**Legacy.** `D:\dental\dentalMIS` has no room table: its source, migrations, documents and both SQLite files (`database.sqlite`, `p03_dev.sqlite`) contain no table or code with that purpose. The legacy PostgreSQL endpoint was unreachable when 059 was inspected, so legacy fields remain unverified, and no legacy data is imported.

**Prerequisites asked to be signed off.**

- `clinics`: SQLite sign-off dated 5 December 2026 (per the module review); its final activation review is still open.
- `clinic_branches`: the table exists with the key this table needs, a unique index on (`clinic_id`, `id`), and branch statuses draft, active, suspended and closed. The last review I can see rates it ready for SQLite acceptance (26 of 28) but not finally accepted. Branch-scoped access already works through memberships and `branch.permission:` route middleware (patients, genders, medical conditions use it).
- The development database has 2 clinics and 2 branches (one main branch each).

## Findings

1. **Branch scoping is the access model.** The sheet requires "every query limited to the signed-in clinic and allowed branches" and "a user without that branch is denied". That matches the branch route pattern, not the clinic-wide pattern used for consent templates.
2. **Code uniqueness is per clinic**, as the sheet says, while rooms belong to a branch. Two branches of one clinic therefore cannot reuse a code.
3. **Later tables need stable keys.** `appointments`, `treatment_sessions`, `appointment_holds` and `clinic_room_translations` will reference a room and must be able to prove the room belongs to the same clinic and branch.
4. **The sheet has no vocabulary for `room_type`**, and no catalog table for it exists.
5. **"Room availability and overlap verification" cannot be built yet.** Overlaps are between appointments or sessions in a room, and none of those tables exist. This table can only say whether a room is usable (active, not archived, branch not closed).
6. **No timestamps or archive column in the sheet**, but the lifecycle says MUTABLE with `deleted_at` and soft deletion, subject to dependency checks.
7. **PostgreSQL rule.** Step 6 requires a test on an approved disposable PostgreSQL database and the table stays open until it passes. None is available (same blocker as table 060).

## Proposal (additive, for your approval)

**Columns** (the seven proposed, plus additive ones marked +):

| Column | Definition |
|---|---|
| id | integer identity, PK |
| clinic_id | required, FK clinics.id, restrictive |
| branch_id | required; with clinic_id a composite FK to clinic_branches(clinic_id, id), restrictive |
| code | VARCHAR(40) required, uppercase ASCII letters, digits, `_` and `-`, starting with a letter or digit |
| name | VARCHAR(180) required, trimmed, not empty, no control characters |
| room_type | VARCHAR(40) required, an uppercase identifier in the database; the allowed list lives in configuration (decision C) |
| is_active | BOOLEAN required, default 1 |
| + created_at, updated_at | timestamps |
| + deleted_at | archive marker (soft delete) |

**Keys, indexes and triggers.** Unique (`clinic_id`, `code`) including archived rows, so a code is never reused; unique (`clinic_id`, `id`) and unique (`clinic_id`, `branch_id`, `id`) for later composite references; index (`clinic_id`, `branch_id`, `is_active`) as the sheet's index with the status. Triggers: no hard delete; no replacing an id or code; `id`, `clinic_id`, `branch_id` and `code` fixed after creation; an archived room must be inactive and can only be restored as inactive; no new room on a closed branch.

**Decisions for you:**

- **A. Keys.** Composite tenant key to the branch, plus the two unique keys for later tables, as above.
- **B. Fixed fields.** Clinic, branch and code never change. Name, type and active flag can be edited. Moving a room to another branch means creating a new room, so history in later tables stays truthful.
- **C. Room types.** Database checks only the identifier shape. The allowed set is configuration, starting with CONSULTATION, TREATMENT, SURGERY, RADIOLOGY, STERILIZATION and OTHER, so a type can be added without a migration. The names are shown as entered; Dari and Pashto names come with table 063.
- **D. Lifecycle.** Only an inactive room can be archived. Restore returns it inactive and checks the branch is not closed and the code is still free. Archive is refused while a later table (`clinic_room_translations`, `appointments`, `treatment_sessions`, `appointment_holds`, each with a `room_id` column) holds the room, and fails closed if one of those tables exists with an unexpected shape, as the 054 guard does.
- **E. Access.** Branch-scoped permissions `clinic.clinic_rooms.view`, `.create`, `.update`, `.archive` and `.restore` (view Low, the rest High), default deny, enforced by branch route middleware under `clinics/{clinic}/branches/{branch}/rooms`. A user sees and changes only rooms of branches where their active membership grants the permission. Writes also need view.
- **F. Availability and overlap.** I provide a "usable room" check (active, not archived, branch not closed) for later tables to call. Overlap verification waits for appointments and is **proposed as deferred**, which needs your written confirmation, like an N/A.
- **G. Audit.** A signed event per create, update, archive and restore, with field names and ids only.
- **H. PostgreSQL.** Keep the table open at Step 7 until a disposable PostgreSQL database is supplied.

**Seed proposal (opt-in).** `DemoClinicRoomSeeder`, local and testing only, for the main branch of each demo clinic (the two demo clinics and their branches): `ROOM-01` Demo consultation room (CONSULTATION), `ROOM-02` Demo treatment room (TREATMENT) and `ROOM-03` Demo X-ray room (RADIOLOGY), active, and `ROOM-04` Demo storage room (OTHER), inactive. All names are fictional placeholders. Idempotent by clinic and code including archived rooms, a signed console audit per insert, the batch rolls back if audit storage fails, and it does nothing when the demo clinics or branches are missing. I would add it to `DemoDataSeeder` after the clinic structure. It would be tested on a database copy and run on the development database only after a backup and your word, after the migration and permission sync.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 11 to 20 (listing, search, sorting, filtering, paging, screen, create, update, archive and restore, localization). The Dari and Pashto strings still need a native reviewer.

## Step 6 evidence | 17 December 2026

- **21 Exports: N/A, confirmed by the owner ("Confirm N/A", 17 December 2026).** The sheet asks for no export, and room codes and names carry no clinical data worth exporting on their own. Needs your confirmation.
- **22 Automated tests:** 19 PHP room tests (8 schema and seeder, 11 access and page) and 8 frontend tests pass, as recorded above. The sheet also requires the rule test on PostgreSQL, and no approved disposable PostgreSQL database exists, so this stays unticked.
- **23 Acceptance tests and 24 Close:** held back for the same reason, and because overlap verification (decision F) waits for the appointments table.
- **Table 062 stays open**, like 060, until a disposable PostgreSQL database is supplied and the rule test passes.

## Step 5 evidence | 16 December 2026

- **Screen:** [rooms page](../../resources/js/pages/clinic/rooms/index.tsx) at `clinics/{clinic}/branches/{branch}/rooms`, served by the same controller (JSON for API calls). It has a list (name, code, type, state), search by code or name, filters for status (all unarchived, active, inactive, archived) and type, sort and order, rows per page (10 to 100), previous and next with page count, and reset. Create and edit share one form; the code is editable only on create and is never sent on update. Archive is offered only on inactive rooms and asks for confirmation; restore is offered on archived rooms and returns them inactive. Loading, empty and server-error states are shown; each button appears only if the user holds that permission.
- **Direction and language:** the page follows the interface direction (RTL for Dari and Pashto); room names use automatic direction and codes are always left-to-right. 24 new strings in Dari and Pashto, machine-drafted and needing a native reviewer. Room types are shown through the same string table.
- **Sidebar:** a "Rooms" link for the user's current branch, shown only with `clinic.clinic_rooms.view`.
- **Frontend build rebuilt** (it succeeded this time), so the Consent templates, Genders and Patients sidebar items from other work now appear too.
- **Tests:** [page tests](../../tests/frontend/clinic-rooms.test.tsx) 8: direction and list content, empty state, per-room actions, hidden actions without permission, search, paging and reset, create versus edit (read-only code, code never sent), archive confirmation and restore, server error display. One more PHP test checks the page props, filters, abilities per permission set, the sidebar flag and the JSON form. Now 11 PHP room tests pass (241 assertions) and 8 schema tests. Whole frontend suite: 65 files, 246 tests pass. TypeScript has no errors; PHPStan and Pint pass.
- **Full PHP suite:** 1241 tests, 1227 passed; the same 14 patient tests fail on `Undefined variable $permissions` in `PatientController::show` (other work in progress).
- **Not verified:** I have not looked at the page in a browser, because I do not sign in for you. The Dari and Pashto right-to-left layout is checked only through attribute tests. The development database is unchanged: migration Pending, permissions unsynced, no role holds the room permissions, so the Rooms link is hidden for everyone until you approve those steps.

## Step 4 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 10.

## Step 4 evidence | 16 December 2026

- **Permissions (default deny):** `clinic.clinic_rooms.view` (Low), `.create`, `.update`, `.archive` and `.restore` (High), added to the permission catalog (sync needed before use; no role grants made). Every route also needs view, so a write permission alone gets nothing.
- **Routes** in [clinic-rooms.php](../../routes/clinic-rooms.php) under `clinics/{clinic}/branches/{branch}/rooms`, each guarded by the branch-permission middleware: GET (list, JSON until Step 5; search by code or name, status, type, sort, 10 to 100 per page), POST, PUT `{room}`, PATCH `{room}/archive` and `{room}/restore`. No delete route.
- **Validation:** the [request](../../app/Http/Requests/ClinicRooms/ClinicRoomRequest.php) uppercases code and type, requires a unique code within the clinic (archived codes included), a name of 1 to 180 characters with no control characters, a type from `config/clinic-rooms.php` and an active flag. Update rejects the code and any clinic, branch or id field.
- **Service:** [ClinicRoomService](../../app/Services/ClinicRooms/ClinicRoomService.php) checks the actor against the exact branch, scopes every query to that clinic and branch, locks the row inside a transaction and records a signed audit event for create, update (only when something changed), archive and restore. Archive needs an inactive room and is refused while `clinic_room_translations`, `appointments`, `treatment_sessions` or `appointment_holds` reference it, failing closed if such a table has no `room_id` column. Restore returns the room inactive. A `usable` check (active, not archived, branch not closed) is ready for later tables.
- **Closed branches:** memberships of suspended or closed branches are not effective in the app's access layer, so those branches take no new, changed or restored rooms (403); this replaces the database trigger I removed at Step 3 and is tested.
- **Audit:** field names, ids and codes only; the room name is recorded as "changed" and never as text. A failed audit rolls back every write.
- **Tests:** [access tests](../../tests/Feature/ClinicRoomAccessTest.php) 8 tests: signed audit of the four actions; validation, forbidden fields and duplicate codes across branches and archived rooms; the dependency guard and unknown shapes; closed and suspended branches and the usable check; a permission matrix (none, write without view, view only, create only, update only, archive only, restore only, signed out); a user without the branch (same clinic) and other clinics, including a room of a sibling branch through the wrong branch URL; listing, search with wildcard escaping, type and status filters, sort and paging; failed-audit rollback. With the schema tests, 15 pass (303 assertions). Pint and PHPStan pass.
- **Full PHP suite:** 1237 tests, 1223 passed. All 14 failures are patient tests broken by `Undefined variable $permissions` in `PatientController::show` (other work in progress; not changed here). No room test fails.
- **Not done:** no screen yet; development database unchanged (migration Pending, permissions unsynced); PostgreSQL test still open.

## Step 3 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 to 05, including moving the closed-branch rule from the database to the service.

## Step 2 owner approval recorded on 16 December 2026

The owner replied **"Approve as recommended"** to decisions A to H, the columns, keys, triggers and the seed proposal. This includes deferring overlap verification (decision F) until appointments exist, and keeping the table open for the PostgreSQL test (decision H).

## Step 3 evidence | 16 December 2026

- [Migration](../../database/migrations/2026_12_16_080000_create_clinic_rooms_table.php): the seven sheet columns plus `created_at`, `updated_at` and `deleted_at`. Composite key (`clinic_id`, `branch_id`) to `clinic_branches(clinic_id, id)`, restrictive key to `clinics`; unique (`clinic_id`, `code`) including archived rooms, unique (`clinic_id`, `id`) and unique (`clinic_id`, `branch_id`, `id`); index (`clinic_id`, `branch_id`, `is_active`). Checks: code uppercase letters, digits, `_` and `-` (1 to 40); name 1 to 180 characters, not blank, no tab, line break or NUL; type an uppercase identifier; active flag 0 or 1 (default 1); an archived room is inactive. Triggers: no hard delete, no replacing an id or code, clinic, branch, code and creation time fixed, an archived room cannot be activated.
- **Change from the approved proposal, for your attention:** the proposal said a closed branch would take no new or restored room, enforced in the database. A trigger that reads `clinic_branches` broke an existing test that rebuilds that table (SQLite checks triggers when a table is renamed) and would break any later rebuild of it. I removed the trigger. That rule will be enforced in the service at Step 4 and tested there; the demo seeder already skips closed branches.
- [Model](../../app/Models/ClinicRooms/ClinicRoom.php) with SoftDeletes, editable name, type and active flag only, branch and clinic relations and a branch scope; [factory](../../database/factories/ClinicRooms/ClinicRoomFactory.php) with synthetic names; [room type list](../../config/clinic-rooms.php) (CONSULTATION, TREATMENT, SURGERY, RADIOLOGY, STERILIZATION, OTHER) in configuration, enforced at Step 4.
- [Seeder](../../database/seeders/ClinicRooms/DemoClinicRoomSeeder.php): local and testing only; four fictional rooms (`ROOM-01` to `ROOM-04`, the last inactive) in the main branch of each demo clinic, skipping closed branches; idempotent including archived rooms; a signed console audit per insert without room text; the batch rolls back if audit storage fails; added to [DemoDataSeeder](../../database/seeders/DemoDataSeeder.php) before the staff seeder.
- **Seeder on a copy of the development database** (pending migrations applied to the copy only): 8 rooms (6 active) and 8 signed audits for the two demo clinics, and a second run added nothing. The copy was deleted. The development database itself is unchanged and the migration is Pending there.
- [Schema and seeder tests](../../tests/Feature/ClinicRoomSchemaTest.php) 7 tests on isolated in-memory SQLite: replay, indexes and rollback refusal; tenant-safe and restrictive keys; field bounds and per-clinic code uniqueness across branches; fixed identity, no delete or replace, editable fields; archive and restore rules; seeder idempotence, audit and skipped data; rollback on failed audit and refusal in production. With the branch tests, 25 tests and 356 assertions pass. Pint and PHPStan pass.
- **Full PHP suite:** 1229 tests, 1214 passed on the first run. One failure came from my removed trigger (fixed above). About 14 failures in patient tests (`PatientContactHttpTest`, `PatientCommunicationMethodHttpTest`, `PatientBranchAccess*`, `PatientAllergyAccessTest` and others) come from `Undefined variable $permissions` in `PatientController::show`, a line that other work in progress removed (the file changed at 14:12). It also hides the allergies and medications sections of the patient profile. I did not change it. The known 054 versus 056 collision may also remain.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A, confirmed by the owner on 17 December 2026: the sheet asks for no export and room data holds nothing clinical worth exporting) | [ ] 22 Automated tests | [ ] 23 Acceptance tests | [ ] 24 Close

Owner approved Step 2 on 16 December 2026. Step 3 evidence is ready; owner accepted 03 through 05 on 16 December 2026. Next table after this one: 063 clinic_room_translations (not opened).
