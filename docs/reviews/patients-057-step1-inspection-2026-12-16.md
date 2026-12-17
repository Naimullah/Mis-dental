# 057 patient_allergies | R1.4 S01 | 16 December 2026

## Step 1 inspection (read-only, nothing changed)

- **New app:** no migration, model, factory, seeder, route, controller, request, service, policy, enum, React screen, language entry, permission code or test exists for `patient_allergies`. The development database has no such table. A search for "allerg" in app, config, database, resources, routes, tests and lang finds nothing. The sheet says "reported partly done": nothing was found to support that. Nothing exists to rebuild.
- **Legacy source:** `D:\dental\dentalMIS` has no `patient_allergies` migration, model, route or screen. Its localization notes (L02 and L02B) say no allergy screen exists. The only field definition is the v5 catalog `Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md` (9 columns, lines 1006-1022): `id`, `clinic_id`, `patient_id`, `substance_name` VARCHAR(180), `reaction` VARCHAR(250) NULL, `severity` VARCHAR(20) NULL, `status` VARCHAR(20), `reviewed_at` NULL, `created_at`. It says create, read and correct only with explicit grants, audit and retention safeguards, and no unrestricted CRUD.
- **Dependencies:**
  - `clinics`: table and model exist and are in use. I found no written close record for it in docs/reviews.
  - `patients`: table exists with the unique key (`clinic_id`, `id`) needed for a tenant foreign key, in both the migration and the development database. Patient contacts (053) already use it. I found no written close record for the `patients` table itself, only the 049 and 052 approvals. Please confirm both are signed off.
  - Not a dependency: 056 `patient_medical_conditions`. A 056 note and model already exist and are separate work.
- **Used later by:** `prescription_safety_reviews` (references `patient_allergy_id`), so allergy rows must be retained.

## Differences between the sheet and the catalog

| Column | Catalog | Sheet |
|---|---|---|
| `reaction` | VARCHAR(250), optional | VARCHAR(160), required |
| `severity` | VARCHAR(20), optional | VARCHAR(40), required |
| `status` | VARCHAR(20) | VARCHAR(40), values active, inactive, entered_in_error |
| `reviewed_at` | optional | optional |
| Other | none | composite tenant foreign key, index (`clinic_id`, `patient_id`) |

All 9 columns are marked [proposed] in the sheet.

## Proposed additive changes (for owner decision)

1. Follow the sheet's columns. Foreign key (`clinic_id`, `patient_id`) to `patients(clinic_id, id)`, restrictive; index on (`clinic_id`, `patient_id`). Checks: trimmed text, no NUL, length limits, status in a PHP enum `PatientAllergyStatus` and a database CHECK.
2. **Decision A, severity values:** mild, moderate, severe, unknown. The sheet requires a value, so `unknown` covers a patient who cannot say. (Life-threatening is a possible fifth value; tell me if you want it.)
3. **Decision B, reaction:** required per the sheet, with the text "Unknown" accepted when the reaction is not known, rather than making the column optional.
4. **Retire by status, not delete:** `entered_in_error` and `inactive` are the retirement states, so I propose no `deleted_at` and no delete route, because later prescription safety reviews must be able to cite any row. This replaces the sheet's proposed `deleted_at`. Tell me if you still want it.
5. **Extra columns:** `updated_at`, `created_by` and `updated_by` for audit, which the sheet omits. `created_at` stays required.
6. **Named state actions, rejecting invalid moves:** `activate`, `deactivate` and `mark_entered_in_error`. Allowed moves: active to inactive, inactive to active, and active or inactive to entered_in_error. `entered_in_error` is terminal. Each move is a service action with its own audit event and no clinical text in the audit details.
7. **Dated review:** `reviewed_at` is set only by a named `review` action, never by an ordinary edit, and not after the row is `entered_in_error`.
8. **Identity and tenant guards:** `clinic_id` and `patient_id` cannot change after creation (trigger). No hard delete (trigger). Every query is limited to the signed-in clinic and branch access, as for patient contacts.
9. **Permissions (default deny):** `clinic.patient_allergies.view`, `.create` and `.update`, all High sensitivity. Each also requires `clinic.patients.view` for the patient's clinic. No role grants are made. A user who can see the patient but lacks these permissions sees no allergy data.
10. **Screen (Step 5):** React list with search and pagination, form, English, Dari and Pashto labels, and right-to-left check. Clinical text (substance, reaction) is stored as entered and not machine-translated, as the catalog's localization note requires.
11. **Seed data:** none for real patients. A synthetic factory only. No allergy data is published or seeded in the development database.

## Open points for the owner

- Confirm clinics and patients are signed off (see Dependencies).
- Decide A (severity values), B (reaction handling) and the retire-by-status instead of `deleted_at` (point 4).

## Step 2 owner approval recorded on 16 December 2026

The owner replied **"Approve as proposed"** to the findings and the additive changes above, including severity values mild, moderate, severe and unknown, required reaction with "Unknown" accepted, retirement by status instead of `deleted_at`, and the named state actions. The reply did not separately restate whether `clinics` and `patients` are signed off; the build proceeds on the approval as given.

## Step 3 evidence | 16 December 2026

- [Migration](../../database/migrations/2026_12_16_030000_create_patient_allergies_table.php): the sheet's 9 columns plus `updated_at`, `created_by` and `updated_by`. Composite foreign key (`clinic_id`, `patient_id`) to `patients(clinic_id, id)`, restrictive; restrictive keys to `clinics` and `users`. Checks on trimmed, length-limited clinical text, severity and status. Index on (`clinic_id`, `patient_id`) and a unique (`clinic_id`, `id`) key for the later `prescription_safety_reviews` tenant link. Triggers block hard delete, replacing an id, moving a row to another clinic or patient, changing creation facts, any change to an `entered_in_error` row, clearing or back-dating `reviewed_at`, and new rows for merged patients. The down step refuses a populated table.
- [Enums](../../app/Enums/PatientAllergyStatus.php) `PatientAllergyStatus` (with the allowed moves) and `PatientAllergySeverity`. [Model](../../app/Models/Patients/PatientAllergy.php) casts them, hides substance and reaction by default, and has no soft deletes. [Factory](../../database/factories/Patients/PatientAllergyFactory.php) creates synthetic rows only.
- **Seed:** none, as approved. The development database is unchanged and the migration is Pending there.
- [Schema tests](../../tests/Feature/PatientAllergySchemaTest.php) passed on isolated in-memory SQLite, 6 tests and 100 assertions: columns, replay and rollback refusal, restrictive and tenant-safe keys, domain checks, identity and creation-fact retention, no delete or replace, status moves, review-date rules, the terminal state, merged patients and hidden clinical text. Pint and PHPStan passed.
- Remaining work starts with Step 4: permissions, policy, request, service with named state actions, audit and routes.

## Step 3 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 to 05.

## Step 4 evidence | 16 December 2026

- **Permissions (default deny):** `clinic.patient_allergies.view`, `.create` and `.update`, all High sensitivity, added to the permission catalog (sync needed before use). No role grants were made. As with patient contacts, authorization is enforced in the [service](../../app/Services/Patients/PatientAllergyService.php) and by branch-permission route middleware rather than a separate policy class. Every operation requires `clinic.patients.view` plus the matching allergy permission in the operating branch.
- **Routes:** under `clinics/{clinic}/branches/{branch}/patients/{patient}/allergies` in [routes/patients.php](../../routes/patients.php): GET (list, search by substance or reaction, status filter, pagination of 25, JSON for now), POST, PUT /{allergy}, and PATCH `activate`, `deactivate`, `mark-entered-in-error` and `review`. There is no delete route.
- **Validation:** the [request](../../app/Http/Requests/Patients/PatientAllergyRequest.php) requires substance (max 180), reaction (max 160) and severity on create, accepts any subset on update, and rejects `status`, `reviewed_at`, clinic, patient and audit-owner fields. Status and review date change only through the named actions.
- **Service:** one locked transaction per write; the patient must be visible to the branch and not deceased or merged; invalid status moves, edits after `entered_in_error`, and reviewing a non-active allergy are rejected with a message; unchanged saves are silent. Every query filters by the patient's own clinic and patient id.
- **Audit:** a signed event per change (`patient_allergy.created`, `updated`, `reviewed`, `activated`, `deactivated`, `marked_entered_in_error`) with field names, severity and old and new status, and no substance or reaction text. A failed audit rolls back the change.
- **Tests:** [access tests](../../tests/Feature/PatientAllergyAccessTest.php) 7 tests, 121 assertions: audited create, update and actions; invalid moves and the terminal state; validation and forbidden fields; a permission matrix (none, view only, no patient view, create only, update only, signed out); another clinic cannot read, link or change rows by either clinic's URL; search, filter and pagination with wildcard escaping; closed patient and failed-audit rollback. Pint and PHPStan pass.
- **Full suite:** 1151 tests, 1150 pass. The one failure is in the 054 test `MedicalConditionAccessTest::test_referenced_rows_are_retained_and_unknown_dependency_shapes_fail_closed`: it creates a fake `patient_medical_conditions` table, which now already exists from the 056 migration. It is not caused by 057 and was not changed here.
- **Not changed:** development database (migration Pending), role grants. The patient access journal is not written for allergy changes; the signed audit record is. The React screen follows in Step 5.

## Step 5 evidence | 16 December 2026

- **Screen:** an Allergies panel on the patient profile ([component](../../resources/js/components/patients/patient-allergies.tsx), shown from [show.tsx](../../resources/js/pages/clinic/patients/show.tsx)). It has search, status, severity, sort and direction controls, a list of 10 per page with previous and next links, an add and edit form (substance, reaction, severity), and per-row actions that match the allowed status moves: Edit, Mark reviewed, Deactivate, Activate and Mark entered in error (with a confirmation). A row entered in error shows no actions.
- **Data:** [PatientAllergyList](../../app/Services/Patients/PatientAllergyList.php) filters, sorts and paginates the already-authorised rows of one patient, folding case for Dari and Pashto and treating % and _ literally. [The controller](../../app/Http/Controllers/Clinic/Patients/PatientController.php) passes the rows and `canViewAllergies`, `canCreateAllergies` and `canUpdateAllergies` only for the signed-in user's permissions.
- **States:** access denied (no allergy view permission), empty, loading, field and action errors, and read-only when the patient is deceased, merged or the user lacks create or update.
- **Localization:** English, Dari and Pashto labels for the panel and messages (22 new keys each; the Dari and Pashto wording is machine-drafted and needs a native reviewer). Clinical text is shown as entered with automatic direction and is not translated.
- **Checks:** 7 new frontend tests; all 63 frontend files (228 tests) pass; `tsc` is clean; build succeeds. Allergy PHP tests: 14 tests, 273 assertions, including a profile test for the new props, search, filters and abilities. Pint and PHPStan pass. The full PHP suite is 1154 tests with 1153 passing; the one failure is the same 054 test that collides with the 056 table, not caused by 057.
- **Not done:** no browser check, so right-to-left layout is checked by attribute tests only. The development database migration is still Pending and no role holds the new permissions, so the panel shows Access denied there until both are done. Exports and final acceptance remain for later steps.

## Step 5 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 5"**. Checkpoints 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update and 20 Localization are accepted. Checkpoint 19 Delete / restore has no delete or restore route by the approved design (rows are retired by status), and 21 Exports is outside the scope. Both are proposed N/A and wait for the owner to confirm.

## Step 6 evidence | 16 December 2026

- **Valid create and update succeed and are audited:** `test_create_update_and_named_actions_are_audited_without_clinical_text` (signed events, no clinical text).
- **Linking another clinic's record is rejected:** the database refuses a patient of another clinic and unknown clinic or patient ids (`test_references_are_restrictive_and_tenant_safe`); the service answers 404 for another clinic's patient (`test_another_clinic_cannot_read_link_or_change_rows`).
- **Invalid state change is rejected:** `test_invalid_state_changes_and_edits_after_the_terminal_state_are_rejected`, and in the database `test_status_moves_review_dates_and_the_terminal_state`.
- **Another clinic cannot read or change rows:** `test_another_clinic_cannot_read_link_or_change_rows` covers read, create, update and state actions by either clinic's URL.
- **Also covered:** default deny matrix, validation and forbidden fields, listing, search, filter and pagination, the profile data and abilities, closed patients and failed-audit rollback, and 7 panel tests.
- **Results:** allergy PHP tests 14 tests and 273 assertions; frontend 228 tests; full PHP suite 1153 of 1154, the one failure being the 054 test that collides with the 056 table.
- **Not done:** no browser check of right-to-left layout.

## Step 7 close recorded on 16 December 2026

The owner replied **"Approve and close"** to "Approve Step 7 and close Table 057?". Checkpoints 22 Automated tests, 23 Acceptance tests and 24 Close are accepted. Evidence: 14 allergy PHP tests (273 assertions), 228 frontend tests, and the full PHP suite at 1153 of 1154. Caveats recorded with the acceptance: (1) the one failing test is the 054 `MedicalConditionAccessTest::test_referenced_rows_are_retained_and_unknown_dependency_shapes_fail_closed`, which collides with the 056 table and needs a small test fix when 056 finishes; (2) the right-to-left layout was checked by attribute tests only, with no visual browser check; (3) the development database still needs the 057 migration and a permission catalog sync, and no role holds the new allergy permissions, so the panel shows Access denied there until both are done; (4) allergy changes are written to the signed audit record but not the patient access journal. Table 058 patient_medications is unopened.

## N/A confirmation recorded on 16 December 2026

The owner replied **"Confirm N/A"**. Checkpoint 19 Delete / restore is N/A because the approved design retires allergies by status (inactive or entered in error) and has no delete or restore route, so later prescription safety reviews can cite any row. Checkpoint 21 Exports is N/A because exports are outside the scope.

## Step 4 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 10.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [N/A] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Owner accepted 01 through 18 and 20 on 16 December 2026 (Step 2 approval, then Steps 3, 4 and 5). N/A confirmed by owner: 19 and 21. Owner accepted 22, 23 and 24 and closed Table 057 on 16 December 2026 with "Approve and close". Next table after this one: 058 patient_medications (not opened).
