# Table 148 `laboratory_cases` | Inspection and approval request | 27 December 2026

R2.4 · S07 Dental laboratory lifecycle · Size L · 4 days · **Mutable**

**Status: Step 1 done. Waiting for the owner's written approval (Step 2). Nothing else was changed.**

## Inspection

### New app

| Item | Found |
| --- | --- |
| Migration, model, factory, seeder | none |
| Policy, request, service, controller, route, page | none |
| `laboratory_cases` in the development database | not present |
| Already refers to it | `DentalLaboratories::CONSUMERS` (table 146) refuses to archive a laboratory that a case uses |
| Another session building it | none seen in the session list |

Nothing is partly built, so there is nothing to keep or rebuild.

**One thing Step 3 must change:** `tests/Feature/DentalLaboratoryTest.php:139` creates its own stand-in `laboratory_cases` table. With the real migration that statement fails ("table already exists"). The test needs to use a real case row instead.

### Legacy (`D:\dental\dentalMIS`)

No laboratory table was found in the code, the migrations or the two SQLite files there. The legacy app is set to PostgreSQL; that database was not opened.

Two empty report exports in `D:\dental` show what a legacy screen listed. They are column headings only, with no data rows.

| Heading (translated) | Where it goes here |
| --- | --- |
| Code | `case_no` |
| Patient, laboratory, doctor | `patient_id`, `laboratory_id`, `dentist_id` |
| Work type | `work_type` |
| Teeth | later table `laboratory_case_teeth` |
| Sent date, delivery date | `sent_at`, `received_at` |
| Cost, paid | later tables (case items, laboratory invoices and payments) |
| Status | `status` |

Nothing to migrate.

### Needed tables

All seven exist in the development database (read-only check; `quick_check` ok). No needed table is missing.

| Table | Rows | Written sign-off (SQLite) |
| --- | --- | --- |
| `clinics` | 2 | 5 December |
| `clinic_branches` | 2 | 7 December |
| `patients` | 6 | accepted |
| `locales` | 3 | 7 December |
| `treatment_plan_items` | 0 | closed 20 December |
| `dental_laboratories` | 0 | closed 27 December |
| `dentists` | 2 | **none found** (noted as missing in the 064 and 065 reviews) |

`dentists` already has the `(clinic_id, id)` key this table needs. None of these sign-offs covers PostgreSQL.

Tables 149, 150, the case teeth and laboratory invoice items do not exist yet. That is expected.

## Proposed columns

The 17 columns of the sheet, as written there. The older v5 catalog gives some different lengths (for example `work_type` 120, not 40); the sheet is followed.

| Column | Proposed rule |
| --- | --- |
| `id` | identity key |
| `clinic_id`, `branch_id`, `patient_id` | required, fixed after creation |
| `dentist_id` | active dentist assigned to the branch |
| `laboratory_id` | active laboratory of the clinic |
| `plan_item_id` | optional; same patient and same branch; item accepted or done |
| `case_no` | typed by the user; 1 to 40 of `A-Z 0-9 _ . / -`; unique in the clinic; fixed |
| `work_type` | required free text, up to 40 |
| `material_specification` | optional, up to 2,000 |
| `shade_code` | optional, up to 40 |
| `sent_at`, `received_at` | set by the Send and Receive actions, stored in UTC |
| `expected_back_at` | optional; entered in branch time; not before `sent_at` |
| `status` | `ordered`, `sent`, `received`, `fitted`, `remake`, `cancelled`; CHECK and PHP enum |
| `notes` | optional, up to 2,000, sensitive, never logged |
| `created_at` | required, UTC |

**Additions to the sheet (two):**

| Column | Why |
| --- | --- |
| `authored_locale_code` | optional, FK `locales.code`; language of the specification text. The text is stored as typed and never translated over. |
| `remake_of_case_id` | optional; the sheet says a remake links to the original but lists no column for it. Same clinic and same patient; fixed; one remake per original. |

**Not added:** `deleted_at`. The sheet proposes it, but a case is a patient record and `cancelled` already retires it. No screen or database path would delete or archive a case. This also matches the sheet's permissions, which have no archive action.

Keys: composite tenant keys to branch, patient, dentist and laboratory; `(clinic_id, patient_id, plan_item_id)` to the plan item and `(clinic_id, patient_id, remake_of_case_id)` to the original, so neither can cross patients. Unique `(clinic_id, case_no)`. Indexes on `clinic_id` and each foreign key.

## Proposed states and changes

| Button | From | To | Sets |
| --- | --- | --- | --- |
| Create case | (new) | ordered | |
| Send to laboratory | ordered | sent | `sent_at` |
| Mark received | sent | received | `received_at` |
| Mark fitted | received | fitted | |
| Request remake | received, fitted | remake | a new `ordered` case linked to this one |
| Cancel case | ordered, sent, received | cancelled | |

- `cancelled` and `remake` are final. `fitted` allows only Request remake. There is no undo.
- The send and receive time is the moment the button is pressed.
- Request remake does both steps in one transaction and asks for the new case number. It needs `create` and `update`.
- No column records when a case was fitted or cancelled. The audit log does; table 150 (case events) will hold the history. Changes made before it exists get no event row.

| Editing while | Allowed |
| --- | --- |
| ordered | laboratory, dentist, plan item, work type, material, shade, language, expected date, notes |
| sent, received | expected date and notes only (the instructions already sent stay as they were) |
| fitted, remake, cancelled | nothing |

A deceased or merged patient gets no new case, edit, send, fit or remake. Receive and cancel stay allowed.

## Proposed access

`clinic.laboratory_cases.view`, `.create`, `.update`: branch permissions, default deny, no role granted. Each also needs `clinic.patients.view`, and only patients visible at the branch are shown. Linking a plan item also needs permission to view treatment plans. Seeing or writing `notes` also needs `clinic.patients.view_sensitive`. `update` covers every button after creation; marking fitted is not limited to the case's own dentist.

## Screen and tests

- One branch page: list and form, search by case number or patient, filters for status, laboratory and dentist, sorting, pagination, one button per action. English, Dari, Pashto, right to left; validation, empty, loading and access-denied states.
- Audit: event and field names only, never notes, specification or other typed values.
- Money: this table stores no amount and posts nothing. What the clinic owes the laboratory stays separate from the patient's invoice.
- Tests: the six on the sheet, plus remake linking, frozen instructions after sending, notes permission, closed patient and database guards. Browser check on a copy of the database.
- PostgreSQL gets constraints and guards in the migration, untested without a disposable database.

## For the owner to decide

Recommended answer to all: **yes**.

1. Approve the 17 columns with the rules above.
2. Add `authored_locale_code`.
3. Add `remake_of_case_id`.
4. No `deleted_at`: a case is cancelled, never deleted or archived.
5. Approve the states, buttons and editing rules.
6. Approve the access above, including the notes permission.
7. Count `dentists` as signed off. If not, say so; the build can still go ahead with that recorded as open.

Approval covers the build in this folder and on copies of the database. It does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 27 December 2026: "Approve as recommended" (all seven, including counting `dentists` as signed off).

**Status: closed.**

Owner, in chat, 27 December 2026: "Accept build", then "Close table 148". Next table: 149 `laboratory_case_items`.

## Implementation

Migration (with database guards), enum, model, factory, opt-in demo seeder, policy, request, service, controller, routes, branch page, navigation and Dari/Pashto labels. Three `clinic.laboratory_cases.*` permissions are defined; none is synced or granted. The table 146 test now writes a real case instead of its stand-in table.

Choices made during the build:

- Send also checks that the laboratory is still active and the dentist still assigned. A remake does not, so a failed piece can always be recorded; the new case is checked when sent.
- A remake copies the instructions, not the notes or the expected date.
- Sending is refused while the expected date is already past.
- No retention or protected-code settings: nothing deletes or archives a case.

## Checks

- `tests/Feature/LaboratoryCaseTest.php`: 10 tests; they passed with the dental laboratory and laboratory service tests (28 of 28).
- `tests/frontend/laboratory-cases.test.tsx`: 6 passed.
- Full server suite: 2087 tests, 2083 passed, 4 skipped, 0 failed.
- Full screen suite: 679 passed, 1 failed (`master-data-pages`, identity document type translations; recorded as failing before table 147).
- Pint and PHPStan on this table's files passed. One PHPStan notice remains on an older line of `DentalLaboratoryTest.php`. `tsc`, lint and the production build passed.
- Browser, on a copy of the development database with a throwaway user: order, send, receive, remake with its link, Dari right to left; no console errors. The patient search fix made afterwards is covered by the type check, screen tests and build, not re-checked in the browser.
- The development database was not written during the build; see below for the later apply.
- Not run: PostgreSQL. Pashto was checked by test only. Dari and Pashto need native review.

Not part of this table, seen in the working folder: `lang/en.json` is deleted, and `AppServiceProvider.php`, `AdministratorBaselineTest.php` and four files in `storage/` have other uncommitted changes. They were left alone.

## Commit

Owner, in chat, 27 December 2026: "Commit and push 148", on `fix/privileged-account-email`. Unrelated uncommitted changes in the folder were left out.

## Development database

Owner, in chat, 27 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-148-laboratory-cases-20261227-143432.sqlite`, integrity ok.
- Applied only `2026_12_27_160000_create_laboratory_cases_table`: migrations 185 to 186, tables 180 to 181, 4 triggers, no rows. Integrity ok, no foreign key violations. Permissions (437) and grants (770) unchanged. 15 other migrations stay pending.

Owner, in chat, 27 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-case-permission-sync-20261227-143522.sqlite`, integrity ok. Three `clinic.laboratory_cases.*` permissions added through the app's catalog service, limited to these three (438 to 440; permissions 437 to 440). Grants unchanged at 770; no role holds them. The full catalog preview also lists 21 payroll payment and expense permissions not yet in this database; they were left out.

Owner, in chat, 27 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-case-role-grant-20261227-143553.sqlite`, integrity ok. `clinic_admin` granted the three permissions through the app's matrix service, limited to these three (grants 770 to 773), no revocations. The role already holds patient view, sensitive patient view and treatment plan view.
