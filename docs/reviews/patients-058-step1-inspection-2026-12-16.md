# 058 patient_medications | R1.4 S01 | 16 December 2026

## Step 1 inspection (read-only, nothing changed)

- **New app:** no migration, model, enum, factory, seeder, route, controller, request, service, policy, React screen, language entry, permission code or test exists for `patient_medications`. The development database has no medication table. A search for "medication" across app, config, database, resources, routes, tests and lang finds only the 057 review note. The sheet says "reported partly done": nothing was found to support that, so there is nothing to rebuild.
- **Legacy source:** `D:\dental\dentalMIS` has no `patient_medications` migration, model, route or screen. Its localization notes (L02 and L02B) say no medication screen exists. The only field definition is the v5 catalog `Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` (10 columns, lines 1089-1101). Its operation note: create, read and correct only with explicit grants, audit and retention safeguards, no unrestricted CRUD. Its localization note: preserve the original clinical language, translate the interface only.
- **Dependencies:**
  - `clinics`: table and model exist and are in use.
  - `patients`: table exists with the unique key (`clinic_id`, `id`) needed for a tenant foreign key; patient contacts and allergies (057, closed) already use it.
  - `users`: table exists and is in use; `docs/reviews/user-management-acceptance.md` records its account, membership and role behaviour.
  - I found no written close record for the `clinics`, `patients` or `users` tables themselves. Please confirm all three are signed off.
- **Used later by:** no other table, so retired rows need no long-term citation guarantee, but the same retire-by-status rule as 057 keeps the history.
- **Relation to 057:** allergies exist for prescription safety reviews; medications have no consumer yet. The 057 patterns (enum with allowed moves, status-retired rows, named actions, signed audit without clinical text, clinic-scoped service) apply directly.

## Differences between the sheet and the catalog

| Column | Catalog | Sheet |
|---|---|---|
| `medication_name` | VARCHAR(200), required | VARCHAR(180), required |
| `dose_text` | VARCHAR(120), optional | TEXT, required |
| `frequency_text` | VARCHAR(160), optional | TEXT, required |
| `started_on` | DATE, optional | DATE, required |
| `ended_on` | DATE, optional | DATE, optional |
| `status` | VARCHAR(20) | VARCHAR(40), values active, stopped, entered_in_error |
| `recorded_by` | optional | required, FK `users.id` |

All 10 columns are marked [proposed] in the sheet.

## Proposed additive changes (for owner decision)

1. **Columns:** follow the sheet. Foreign key (`clinic_id`, `patient_id`) to `patients(clinic_id, id)`, restrictive; `recorded_by` restrictive to `users`. Indexes on (`clinic_id`, `patient_id`) and on `recorded_by`. Checks: trimmed text with no NUL; `medication_name` 1-180; `dose_text` and `frequency_text` 1-500 characters (TEXT with a bound); dates in `YYYY-MM-DD`; status in a PHP enum `PatientMedicationStatus` and a database CHECK.
2. **Dates:** `ended_on` may not be before `started_on`. A stopped medication must have an end date; an active one must not. Any valid `started_on` is accepted, including a planned future start.
3. **States and named actions:** active, stopped, entered_in_error. `stop` (active to stopped, needs an end date), `resume` (stopped to active, clears the end date), and `mark_entered_in_error` (active or stopped, terminal). All other moves are rejected, and a terminal row cannot be edited.
4. **Retire by status, no `deleted_at`, no delete route,** as approved for 057. Triggers block hard delete, replacing an id, moving a row to another clinic or patient, changing who recorded it or when, and new rows for merged patients.
5. **Extra columns:** `created_at`, `updated_at` and `updated_by`, which the sheet omits. `recorded_by` stays the creator.
6. **No silent rewriting:** medication name, dose and frequency are stored exactly as entered (only trimmed, no case change, no automatic translation, no normalization of units or numbers). Every edit is audited by field name. **Decision A:** allow editing the medication name while the row is active or stopped (typo fix, audited), or make it fixed after creation so a wrong name is corrected by marking the row entered in error and recording a new one. I recommend the second, as the safer clinical record.
7. **Sensitive data:** `medication_name` is hidden by default in the model, never written to logs or the audit record, and shown with automatic text direction. **Decision B:** require `clinic.patients.view_sensitive` in addition to the new medication permissions. I recommend yes, because the sheet asks to restrict this column.
8. **Permissions (default deny):** `clinic.patient_medications.view`, `.create` and `.update`, High sensitivity, each also requiring `clinic.patients.view` in the operating branch. No role grants are made.
9. **Audit:** a signed event per change with field names, status and dates' presence but no medication, dose or frequency text; a failed audit rolls the change back.
10. **Screen (Step 5):** a dedicated workflow page under the patient (list with search, filters, sort and pagination; one named button per action: Record medication, Edit, Stop, Resume, Mark entered in error), linked from the patient profile. English, Dari and Pashto labels, right-to-left check, and validation, empty, loading and access-denied states. **Decision C:** a separate page as the sheet says (recommended) or a panel on the profile as for allergies.
11. **Seed data (as you asked):** an opt-in `DemoPatientMedicationSeeder`, local and testing only, run explicitly and also added to the demo data run. For each demo patient from the demo seeders it records one active and one stopped clearly fictional placeholder (`Demo medication A`, `Demo medication B`, with `Demo dose` and `Demo schedule`), recorded by the platform admin. It is idempotent, writes a signed console audit per insert without text, and rolls back the batch if audit storage fails. No real drug names or clinical advice are seeded. It will be tested on a copy and run on the development database only after a backup and your word, after the migration and permission sync.

## Open points for the owner

- Confirm `clinics`, `patients` and `users` are signed off.
- Decide A (medication name editable or fixed), B (require view_sensitive) and C (page or panel), and approve the bounds in point 1 and the states in point 3.

## Step 2 owner approval recorded on 16 December 2026

The owner replied **"Approve as recommended"** to the findings and additive changes above: decision A (medication name fixed after creation), decision B (also require `clinic.patients.view_sensitive`), decision C (dedicated workflow page), the bounds, the states and named actions, and the seed proposal. The reply did not separately restate whether `clinics`, `patients` and `users` are signed off; the build proceeds on the approval as given.

## Step 3 evidence | 16 December 2026

- [Migration](../../database/migrations/2026_12_16_040000_create_patient_medications_table.php): the sheet's 10 columns plus `created_at`, `updated_at` and `updated_by`. Composite foreign key (`clinic_id`, `patient_id`) to `patients(clinic_id, id)`; restrictive keys to `clinics` and `users`; indexes on (`clinic_id`, `patient_id`) and `recorded_by`. Checks: trimmed text with no NUL, name 1-180, dose and frequency 1-500, real calendar dates, end date not before start, status in the three values, and a stopped row must have an end date while an active row must not. Triggers block hard delete, replacing an id, moving a row, changing the recorder, creation time or medication name, any change to an `entered_in_error` row, and new rows for merged patients. The down step refuses a populated table.
- [Enum](../../app/Enums/PatientMedicationStatus.php) with the allowed moves, [model](../../app/Models/Patients/PatientMedication.php) (no soft deletes; name, dose and frequency hidden by default; dates cast as YYYY-MM-DD) and [factory](../../database/factories/Patients/PatientMedicationFactory.php) with synthetic placeholders.
- [Seeder](../../database/seeders/Patients/DemoPatientMedicationSeeder.php): local and testing only, opt-in and also added to [DemoDataSeeder](../../database/seeders/DemoDataSeeder.php) after the demo patients. It records one active and one stopped fictional placeholder (`Demo medication A` and `B`) for each demo patient, is idempotent, writes a signed console audit per insert without text, and rolls back the batch if audit storage fails.
- **Seeder test on a copy of the development database** (after applying the pending migrations to the copy only): 12 rows for the 6 demo patients (6 active, 6 stopped), 12 signed audits, and a second run added nothing. The copy was deleted. The development database itself is unchanged and its migrations are still Pending.
- [Schema and seeder tests](../../tests/Feature/PatientMedicationSchemaTest.php) passed on isolated in-memory SQLite, 8 tests and 139 assertions: columns and replay, tenant and recorder keys, domain and date checks, identity and name retention, no delete or replace, status moves and the terminal state, merged patients, hidden text, seeder idempotence and audit, rollback on failed audit and refusal outside local and testing. Pint and PHPStan passed. A first run caught that an invalid date passed the date check because SQLite treats NULL as passing; the check now requires a real date.
- Remaining work starts with Step 4: permissions, request, service with named actions, audit and routes.

## Step 4 evidence | 16 December 2026

- **Permissions (default deny):** `clinic.patient_medications.view`, `.create` and `.update`, High sensitivity, added to the permission catalog (sync needed before use). No role grants were made. Per decision B, every operation requires `clinic.patients.view`, `clinic.patients.view_sensitive` and the matching medication permission in the operating branch. As with contacts and allergies, the check is in the [service](../../app/Services/Patients/PatientMedicationService.php) and the branch-permission route middleware, not a separate policy class.
- **Routes** in [routes/patients.php](../../routes/patients.php) under `clinics/{clinic}/branches/{branch}/patients/{patient}/medications`: GET (list, search, status filter, 25 per page, JSON until Step 5), POST, PUT /{medication}, and PATCH `stop`, `resume` and `mark-entered-in-error`. No delete route.
- **Validation:** the [request](../../app/Http/Requests/Patients/PatientMedicationRequest.php) requires name (max 180), dose and frequency (max 500) and a real start date on create. Update accepts dose, frequency, start date and, for a stopped medication, the end date; the name is prohibited with a message that explains the correction path. Status, recorder, clinic and patient fields are rejected. The [stop request](../../app/Http/Requests/Patients/StopPatientMedicationRequest.php) requires only a real end date.
- **Service:** one locked transaction per write; the patient must be visible to the branch and not deceased or merged. Invalid status moves, edits after `entered_in_error`, an end date on an active medication, and an end date before the start date are rejected with a message. Unchanged saves are silent. Name, dose and frequency are trimmed only, never case-changed, translated or normalized. Every query filters by the patient's own clinic and patient id.
- **Audit:** a signed event per change (`created`, `updated`, `stopped`, `resumed`, `marked_entered_in_error`) with field names and old and new status, and no name, dose or schedule text. A failed audit rolls back the change.
- **Tests:** [access tests](../../tests/Feature/PatientMedicationAccessTest.php) 8 tests, 152 assertions: audited create, update and actions; the name is fixed and wording stored as entered (mixed case, Persian digits, fractions); invalid moves, dates and the terminal state; validation and forbidden fields; a permission matrix (none, view only, no sensitive access, no patient view, create only, update only, signed out); another clinic cannot read, link or change rows by either clinic's URL; search, filter and pagination with wildcard escaping; closed patient and failed-audit rollback. Pint and PHPStan pass.
- **Full suite:** 1170 tests, 1169 pass. The one failure is the 054 test `MedicalConditionAccessTest::test_referenced_rows_are_retained_and_unknown_dependency_shapes_fail_closed`, which creates a fake `patient_medical_conditions` table that now exists from 056. It is not caused by 058 and was not changed here.
- **Not changed:** development database (migrations Pending), role grants, patient access journal (the signed audit record is written instead). The workflow page follows in Step 5.

## Step 7 close recorded on 16 December 2026

The owner replied **"Approve and close"** to "Approve Step 7 and close Table 058?". Checkpoints 22 Automated tests, 23 Acceptance tests and 24 Close are accepted. Evidence: 17 medication PHP tests (372 assertions), 234 frontend tests, and the full PHP suite at 1170 of 1171, the one failure being the 054 test that collides with the 056 table. Table 058 patient_medications is closed. Open items carried forward: migrations 054 to 058 and the permission sync are not applied to the development database, no role holds the new permissions, right-to-left layout has no browser check, Dari and Pashto strings need a native reviewer.

## N/A confirmation recorded on 16 December 2026

The owner replied **"Confirm N/A"**. Checkpoint 19 Delete / restore is N/A because the approved design retires medications by status (stopped or entered in error) and has no delete or restore route, so any row can be cited later. Checkpoint 21 Exports is N/A because exports are outside the scope.

## Step 5 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 5"**. Checkpoints 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update and 20 Localization are accepted. Checkpoint 19 Delete / restore has no delete or restore route by the approved design (medications are retired by status), and 21 Exports is outside the scope. Both are proposed N/A and wait for the owner to confirm.

## Step 6 evidence | 16 December 2026

- **Valid create and update succeed and are audited:** `test_create_update_and_named_actions_are_audited_without_clinical_text` (signed events, no clinical text).
- **Linking another clinic's record is rejected:** the database refuses a patient of another clinic and unknown clinic, patient or user ids (`PatientMedicationSchemaTest`, references test); the service answers 404 for another clinic's patient (`test_another_clinic_cannot_read_link_or_change_rows`).
- **Invalid state change is rejected:** `test_invalid_state_changes_dates_and_edits_after_the_terminal_state_are_rejected`, and in the database the status moves test.
- **Another clinic cannot read or change rows:** `test_another_clinic_cannot_read_link_or_change_rows`, by either clinic's URL.
- **Also covered:** the medication name stays fixed and wording is stored as entered, default-deny matrix including the extra sensitive-data requirement, validation and forbidden fields, listing, search, filter, sort and pagination, the workflow page props and hidden controls, closed patients, failed-audit rollback, the seeder (idempotent, audited, no text) and 6 page tests.
- **Results:** 17 medication PHP tests, 372 assertions; frontend 64 files, 234 tests; full PHP suite 1170 of 1171, the one failure being the 054 test that collides with the 056 table.
- **Not done:** no browser check of right-to-left layout; development database not migrated and no role holds the new permissions.

## Step 5 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 5"**. Checkpoints 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update and 20 Localization are accepted. Checkpoint 19 Delete / restore has no delete or restore route by the approved design (medications are retired by status), and 21 Exports is outside the scope. Both are proposed N/A and wait for the owner to confirm.

## Step 6 evidence | 16 December 2026

- **Valid create and update succeed and are audited:** `test_create_update_and_named_actions_are_audited_without_clinical_text` (signed events, no clinical text).
- **Linking another clinic's record is rejected:** the database refuses a patient of another clinic and unknown clinic, patient or user ids (`PatientMedicationSchemaTest`, references test); the service answers 404 for another clinic's patient (`test_another_clinic_cannot_read_link_or_change_rows`).
- **Invalid state change is rejected:** `test_invalid_state_changes_dates_and_edits_after_the_terminal_state_are_rejected`, and in the database the status moves test.
- **Another clinic cannot read or change rows:** `test_another_clinic_cannot_read_link_or_change_rows`, by either clinic's URL.
- **Also covered:** the medication name stays fixed and wording is stored as entered, default-deny matrix including the extra sensitive-data requirement, validation and forbidden fields, listing, search, filter, sort and pagination, the workflow page props and hidden controls, closed patients, failed-audit rollback, the seeder (idempotent, audited, no text) and 6 page tests.
- **Results:** 17 medication PHP tests, 372 assertions; frontend 64 files, 234 tests; full PHP suite 1170 of 1171, the one failure being the 054 test that collides with the 056 table.
- **Not done:** no browser check of right-to-left layout; development database not migrated and no role holds the new permissions.

## Step 5 evidence | 16 December 2026

- **Dedicated workflow page** [medications.tsx](../../resources/js/pages/clinic/patients/medications.tsx) at `.../patients/{patient}/medications` (decision C), linked from the patient profile by an Open medications link that appears only with the medication and sensitive-data permissions. One named button per action: Record medication, Edit, Stop (asks for an end date, minimum the start date), Resume, and Mark entered in error (asks for confirmation). Rows entered in error show no buttons. Buttons appear only for users with create or update permission and a patient who is active or inactive.
- **Listing, search, sort, filter, paging:** [PatientMedicationList](../../app/Services/Patients/PatientMedicationList.php) searches name, dose and frequency with Unicode case folding and literal `%` and `_`, filters by status, sorts by status, name, start or end date in either direction, and pages 10 per row set with `pm_` parameters. The JSON list from Step 4 remains.
- **Edit** shows the medication name read-only with the reason and never sends it. **States:** loading, empty, error text, disabled buttons while busy. Clinical wording uses `dir="auto"` and `bdi`; labels are translated.
- **Localization:** 25 new English, Dari and Pashto strings added (machine-drafted, needing a native reviewer).
- **Tests:** page test 6 tests (header and back link, empty state, wording and dates, buttons per status, stop with a date and resume and confirm, read-only controls and paging, create and edit payloads); backend page test (props, filters, sorting, paging, read-only user, no-sensitive user 403, other clinic 404, deceased patient hides controls). All 17 medication tests pass (372 assertions), frontend 64 files and 234 tests, tsc clean, build OK, PHPStan and Pint pass. Full PHP suite 1171 tests, 1170 pass; the one failure is the same 054 versus 056 table collision.
- **Not verified visually:** the browser pane is not signed in, so right-to-left layout was checked by attribute tests only.

## Step 4 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 10.

## Step 3 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 to 05.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [N/A] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Owner approved Step 2 and accepted 01 through 18 and 20 on 16 December 2026. N/A confirmed by owner: 19 and 21. Owner accepted 22, 23 and 24 and closed Table 058 on 16 December 2026 with "Approve and close". Next table after this one: 059 consent_templates (not opened).
