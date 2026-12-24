# 075 diagnoses | Step 1 inspection | 17 December 2026

Sheet: R1.6, S04 Examinations, findings & diagnoses, size M (2 days, working days 114-115), **protected** lifecycle (no routine soft delete of signed or evidentiary rows; correction through approved actions; draft deletion only if explicitly approved). Needs: clinics, dentists, examinations, locales, patients, teeth. Used later by: treatment_plan_items. Next table named on the sheet: 76 treatment_plans.

**Order note.** The previous close said table 74 `dental_finding_surfaces` comes next. You pasted 075 instead, so I am working on 075 and have **not** opened or built 074. 075 does not depend on 074 (the sheet's dependencies are clinics, dentists, examinations, locales, patients, teeth). 074 stays unopened until you say "Open 74".

**Status of earlier tables:** 064 to 073 are closed (073 closed today). 060 and 062 stay open on a PostgreSQL blocker. About 96 old-path test failures from another session's migration-folder reorganisation are untouched. Dentist sign-off is still carried forward as unconfirmed.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `diagnoses`. The only hit is the forward reference in `DiagnosisCodeCatalog::inUse()` (070): it expects a `diagnoses.diagnosis_code` column, treats an unexpected shape as "in use", and so blocks archiving a diagnosis code that a diagnosis uses. My column name must keep that contract.

**Legacy app (`D:\dental\dentalMIS`).** No diagnoses table, model, migration or page. Only permission-inventory text mentions the word. Nothing to carry over.

**Dependencies (all present):**
- `examinations` (072) and `dental_findings` (073): `examinations` has `UNIQUE (clinic_id, id)`, `(clinic_id, branch_id, id)` and `(clinic_id, patient_id, id)`; states draft, signed, amended; never deleted.
- `dentists`: `UNIQUE (clinic_id, id)`, `professional_status`, dated branch assignments, and the link from a user to the dentist through `employees.user_id` (used in 072 and 073 for "only the examining dentist").
- `teeth` (global, 52 rows), `patients` (`UNIQUE (clinic_id, id)` and clinical access rules), `clinics`, `locales` (`code` unique).
- `diagnosis_codes` (070, closed): platform catalog; `code` unique, may contain inner dots (K02.1); seeded codes are **inactive** until a clinician lists the exact code and name in `config/diagnosis-codes.php`, which is empty today. No published code set (ICD or similar) is bundled; its licence is not confirmed.
- I did not re-open the sign-off records of the tables before 064.

**Gaps the sheet leaves open (these need your decisions):**
1. The sheet has no `branch_id`, but access is branch-scoped, and `examination_id` is optional, so a diagnosis without an examination would have no branch. A required `branch_id` (where it was recorded) fixes both and lets the database check it against the examination.
2. The sheet has only `created_at`. Who recorded it, who changed its state and when need extra columns, or an event history (decision D).
3. "No silent translation" and "original text retained": text is stored exactly as typed in its own language and never rewritten; correction is a new diagnosis, not an edit (decision C).
4. The sheet lists `diagnosis_code` and `diagnosis_text` as sensitive and never logged, so the audit must not even hold the code.
5. Which state moves are allowed, and who may make them, is not stated beyond the four state names.
6. Draft deletion is allowed "only if explicitly approved" (decision E).
7. `authored_locale_code` is for you to decide (question 2).

## Proposal

### Columns (the 10 sheet columns, `authored_locale_code`, plus additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, FK clinics.id; fixed |
| `branch_id` (**added**) | BIGINT | required, composite FK to clinic_branches; fixed; the branch where it was recorded |
| `patient_id` | BIGINT | required, composite FK (clinic_id, patient_id) to patients; fixed |
| `examination_id` | BIGINT | optional, composite FKs to examinations; fixed; same clinic, branch and patient |
| `dentist_id` | BIGINT | required, composite FK (clinic_id, dentist_id) to dentists; fixed (the diagnosing dentist) |
| `tooth_id` | BIGINT | optional, FK teeth.id; fixed; empty means whole mouth |
| `diagnosis_code` | VARCHAR(40) | required, FK diagnosis_codes.code; fixed; **sensitive** |
| `diagnosis_text` | TEXT | required, 1 to 2000 characters, safe text; fixed; **sensitive** |
| `status` | VARCHAR(40) | required: provisional, confirmed, resolved, entered_in_error (CHECK and PHP enum) |
| `created_at` | TIMESTAMPTZ (UTC text `Y-m-d H:i:s`) | required; fixed; not in the future (service) |
| `authored_locale_code` | VARCHAR(20) | optional, FK locales.code; language of the original text; fixed |
| `created_by` (**added**) | BIGINT | required, FK users; fixed |
| `updated_at` (**added**) | UTC text | required |

### States and allowed moves
- **provisional** (initial) can become **confirmed**, **resolved** or **entered_in_error**.
- **confirmed** can become **resolved** or **entered_in_error**.
- **resolved** can become **entered_in_error** only (a returning condition is a new diagnosis).
- **entered_in_error** is final.
- Not allowed: any move back, staying in the same state, a new row starting in any state except provisional, and any delete. A save that moves to a disallowed state is refused by the database and by the named action.

### Keys, indexes, checks
- Primary key `id`. Unique (clinic_id, id), (clinic_id, patient_id, id) and (clinic_id, branch_id, id) for table 76 onward.
- Composite tenant FKs (the sheet asks for patient_id, examination_id and dentist_id): (clinic_id, patient_id) to patients; (clinic_id, branch_id, examination_id) and (clinic_id, patient_id, examination_id) to examinations (a NULL examination skips both); (clinic_id, dentist_id) to dentists; also (clinic_id, branch_id) to clinic_branches. Plain FKs to teeth(id), diagnosis_codes(code), locales(code) and users, all RESTRICT.
- Indexes: clinic_id, patient_id, examination_id, dentist_id, tooth_id (as the sheet), plus branch, code, locale, user columns and (clinic_id, branch_id, created_at).
- One open diagnosis per patient, tooth (or whole mouth) and code: partial unique index while the status is provisional or confirmed; a resolved or entered-in-error one does not block a new one.
- Triggers: starts only as provisional; identity and all content fixed after insert (clinic, branch, patient, examination, dentist, tooth, code, text, locale, creator, created_at); status moves only along the table above; entered_in_error is frozen; no delete.
- Rules that read other tables (patient not closed, dentist active and assigned to the branch, the actor is that dentist, examination match, active reviewed code, time not in the future) stay in the service, as in 072 and 073.
- The migration refuses PostgreSQL; `down()` refuses when rows exist.

### Decisions to approve

- **A. Columns** as above; no `deleted_at`.
- **B. Permissions** (High, branch-scoped, default deny): `clinic.diagnoses.view`, `.create`, `.confirm`, `.resolve`, `.void` (mark entered in error). The sheet's "update" is split into the named actions, as in 072 (sign, amend). Every action also needs patient view access at the branch.
- **C. Content is never edited.** Code, text, tooth, dentist, examination and language are fixed once recorded; a wrong diagnosis is marked entered in error and a new one is recorded. So the original text is always kept, nothing is silently translated, and no version table is needed.
- **D. State history table `diagnosis_events`** (append-only, no update, no delete): diagnosis, from status, to status, actor, time; written for the first record and for every move. This keeps "historical visibility" without relying on the audit log. (Alternative: only the audit log. I recommend the table.)
- **E. No deletion at all**, including provisional ones: a mistaken diagnosis is marked entered in error.
- **F. Who may act (signed clinical interpretation):** only a user linked to the diagnosing dentist (through the employee record) may record, confirm, resolve or void it, and only with the matching permission; a manager cannot act for a dentist. Viewing needs only the view permission.
- **G. Service rules:** patient visible at the branch and not closed (deceased or merged); dentist active and assigned to the branch at the time; examination (when given) same clinic, branch and patient; code active and clinically reviewed (070) when recorded; the time not in the future; one open diagnosis per patient, tooth and code.
- **H. Privacy:** `diagnosis_code` and `diagnosis_text` are never in the audit log, errors, URLs or list rows; the list shows patient number, tooth, status, dentist and time only; the detail and the code appear only on a detail request with `no-store`; audit records patient, dentist, tooth, examination, status and field names only, **without the code**.
- **I. Service** `DiagnosisService`: one transaction per action with the patient row locked; signed audit events `diagnosis.created|confirmed|resolved|voided`.
- **J. Screen:** branch page `clinics/{clinic}/branches/{branch}/diagnoses`: list with search by patient number, filters (dentist, tooth, status, date range), sorting, paging; a form to record a diagnosis (patient, optional examination, dentist, tooth, a reviewed code, text, optional language); detail with the history and one named button per action (Confirm, Resolve, Mark as entered in error); Dari and Pashto; validation, empty, loading and access-denied states; sidebar link under Clinical.
- **K. Demo-only seeder** (local/testing): plainly synthetic text ("Demo ..."), one diagnosis in each of the four states for the demo patients, linked to the demo examinations where they exist; it refers directly to the diagnosis codes, which are still inactive until reviewed.
- **L. Migration folder** `database/migrations/findings/`. **M.** PostgreSQL not built; waiver asked at close.
- **N. Tests (Step 6):** valid create and each named action audited; another clinic's patient, examination, dentist or branch rejected; invalid state change rejected; another clinic and a user without the branch denied; only the diagnosing dentist acts; code and text never in the audit log; content never changes; history table append-only.

### Questions for you (answer "Approve as recommended" to accept all)
1. Approve the 10 sheet columns plus `branch_id`, `created_by`, `updated_at`? (A)
2. Keep `authored_locale_code` (original text language, optional)? I recommend yes.
3. Approve the four states and the allowed moves above? (resolved can only go to entered_in_error; entered_in_error is final)
4. Approve the five permissions and "only the diagnosing dentist acts"? (B, F)
5. Approve fixed content with correction by entered-in-error plus a new diagnosis, no deletion, and the `diagnosis_events` history table? (C, D, E)
6. Approve the service rules, the privacy rule (code and text never logged) and the branch page with a demo-only seeder? (G, H, J, K)

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to M and questions 1 to 6 are approved as written, including the 10 sheet columns plus `branch_id`, `created_by`, `updated_at`; the optional `authored_locale_code`; the four states and the allowed moves (resolved only to entered_in_error, entered_in_error final); the five permissions with only the diagnosing dentist acting; fixed content with correction by entered-in-error plus a new diagnosis, no deletion, and the append-only `diagnosis_events` table; the service and privacy rules (code and text never logged); the branch page; the demo-only seeder; and the folder `database/migrations/findings/`. PostgreSQL (M) is confirmed at close.

## Step 3 evidence | 17 December 2026

Built (additive; the only shared file touched is the demo seeder list):
- [Migration](../../database/migrations/findings/2026_12_17_190000_create_diagnoses_table.php) with two tables, refusing PostgreSQL; `down()` refuses when either has rows.
  - **`diagnoses`**: the 10 sheet columns plus `authored_locale_code`, `branch_id`, `created_by`, `updated_at`; no `deleted_at`. Composite tenant keys to branch, patient, dentist and examination (clinic, branch and examination together, and clinic, patient and examination together; a missing examination skips both), plain keys to `teeth.id`, `diagnosis_codes.code`, `locales.code` and users, all RESTRICT. Unique (clinic, id), (clinic, patient, id) and (clinic, branch, id). Indexes on clinic, patient, examination, dentist, tooth, branch with creation time, code, locale and creator. One open (provisional or confirmed) diagnosis per patient, tooth (or whole mouth) and code, by a partial unique index.
  - Checks: text 1 to 2000 characters, non-blank, no NUL; status in provisional, confirmed, resolved, entered_in_error; both times in the UTC format. Triggers: starts only as provisional; all content fixed (clinic, branch, patient, examination, dentist, tooth, code, text, language, creator, creation time); status moves only provisional to confirmed, resolved or entered_in_error, confirmed to resolved or entered_in_error, and resolved to entered_in_error; entered_in_error is frozen; no delete.
  - **`diagnosis_events`** (approved history table): clinic, diagnosis, from status, to status, actor, time. The first event has no from status and goes to provisional; every later event must start where the previous one ended and follow an allowed move; tied to the same clinic's diagnosis; no update, no delete. It holds no clinical text.
  - Rules that read other tables (patient not closed, dentist active and assigned, the acting dentist, reviewed code, time not in the future) are left to the Step 4 service, as in 072 and 073.
- [DiagnosisStatus](../../app/Enums/DiagnosisStatus.php) enum with the allowed moves; [Diagnosis](../../app/Models/Diagnoses/Diagnosis.php) and [DiagnosisEvent](../../app/Models/Diagnoses/DiagnosisEvent.php) models (code and text hidden from serialization; no soft delete); [factory](../../database/factories/Diagnoses/DiagnosisFactory.php) with synthetic text, a first event on creation and a `moved` state that records each event.
- [DemoDiagnosisSeeder](../../database/seeders/Diagnoses/DemoDiagnosisSeeder.php): demo-only; four diagnoses per demo clinic (provisional, confirmed, resolved, entered in error), linked to the patient's demo examination, "Demo ..." text only; idempotent including every state; each step writes its history event and a signed console audit without any code or text; rolls back if audit fails; listed in `DemoDataSeeder` after the findings seeder (the diagnosis codes must exist first). It refers directly to the seeded diagnosis codes, which are still inactive until reviewed.

Evidence:
- [DiagnosisSchemaTest](../../tests/Feature/DiagnosisSchemaTest.php): 8 tests, 172 assertions pass. They cover: replay with exact column lists, indexes, factory and populated-rollback refusal; about 45 invalid inserts rejected (blank, too long or NUL text, unknown or lower-case code, any starting status other than provisional, bad times, bad language, unknown tooth, another clinic's or another patient's examination, dentist, patient or branch, an examination of another branch, missing clinic or creator) and boundary values accepted (2000 characters, a Dari text with a line break); one open diagnosis per patient, tooth and code, with resolved and entered-in-error ones not blocking; every one of the 16 state pairs walked (allowed ones accepted, all others refused), every content column refused, the final state frozen, deletes refused; history events ordered, chained, tied to their clinic and append-only; factory states keep the same history; seeder idempotent (8 diagnoses, 16 events, audit counts 8 + 4 + 2 + 2, all console, no code or text in any audit table), skips missing data, rolls back on audit failure and is in the demo list. PHPStan and Pint pass; Pint re-ordered an import in the shared `DemoDataSeeder.php`.
- My earlier 070 test that stands in a fake `diagnoses` table now drops the real tables first (one line added); with 070 and 075 together: 26 tests, 642 assertions pass. 069, 070, 072, 073 and 075 together: 55 tests, 1262 assertions (before that fix one error, now none).
- Run on a **copy** of the development database: all pending migrations through 075 applied to the copy only (clean) and the full demo seeder run; 8 diagnoses (2 in each state) with 16 history events beside 6 examinations; the foreign-key check found no violation; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 075, the permission sync and the seeders are still pending there).
- Not yet built: validation, permissions, policy, service, routes, screen (Steps 4 and 5). Table 74 `dental_finding_surfaces` was not opened.

## Step 3 acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 (validation, permissions, policy, service, audit, HTTP, listing) has not started and waits for the owner's "Start Step 4".

## Step 4 evidence | 17 December 2026

Built (validation, permissions, policy, service, audit, HTTP and listing; the screen is Step 5):
- **Permissions** (High, default deny): `clinic.diagnoses.view`, `.create`, `.confirm`, `.resolve`, `.void`, added to [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). No role is granted them by this step; no permission sync was run.
- [DiagnosisPolicy](../../app/Policies/DiagnosisPolicy.php): every action needs patient view, diagnosis view and its own permission at the branch; recording or changing a diagnosis also needs the user to be the diagnosing dentist (the user linked, through the employee record, to that active dentist).
- [Request](../../app/Http/Requests/Diagnoses/DiagnosisRequest.php): create takes patient, optional examination, dentist, optional tooth (must exist), diagnosis code (upper-case pattern, inner dots allowed), diagnosis text (1 to 2000 characters, no NUL) and an optional language; confirm, resolve and void take nothing; any other field or query string is refused. `diagnosis_code` and `diagnosis_text` were added to the "never flash" list in `bootstrap/app.php` (shared file, with the route file registration and the access-denied page for this screen).
- [Service](../../app/Services/Diagnoses/DiagnosisService.php): one transaction per action with the patient row locked; a closed patient (deceased or merged) is refused; the dentist must be active and assigned to the branch; the examination, when given, must be this patient's at this branch; the code must be active, not archived and listed as clinically reviewed in `config/diagnosis-codes.php` (empty today, so no code can be recorded on a real clinic until a clinician reviews one); the language must be active; one open diagnosis per patient, tooth and code. Named actions confirm, resolve and void each check the allowed moves (resolved can only be voided, entered in error is final) and write the history event in the same transaction. Content is never edited and nothing is deleted. SQL errors are replaced by a generic error so clinical text never leaks.
- **Audit:** signed events `diagnosis.created|confirmed|resolved|voided` with ids, status and field names only; the code and the text never appear in the audit (no value, not even the word "changed" for them beyond the field name). Audit failure rolls the write and its history event back.
- [Routes](../../routes/diagnoses.php) and [controller](../../app/Http/Controllers/Clinic/Diagnoses/DiagnosisController.php): `GET /clinics/{clinic}/branches/{branch}/diagnoses` (list), `/options` (patients by number, a patient's examinations, the user's own dentist records, the 52 teeth, reviewed codes, active languages), `/{diagnosis}` (detail with code, text, history and what the user may do, `no-store`), `POST` create, `PATCH .../confirm`, `.../resolve`, `.../void`. No update route (content is fixed) and no delete route. The list supports patient-number search, filters (patient, examination, dentist, tooth, status, dates), sorting and paging of 10, 25, 50 or 100; it never contains the code or the text.

Evidence:
- [DiagnosisAccessTest](../../tests/Feature/DiagnosisAccessTest.php): 6 tests, 168 assertions pass. They cover: create, confirm, resolve and void each audited, with four history events and neither the code nor the text (Latin or Dari) in any audit or history table; every invalid move refused (confirming twice, resolving a resolved diagnosis, anything on an entered-in-error one); bad input (inactive, unreviewed, unknown or lower-case code, unknown tooth, blank or long text, bad language, another patient's or another clinic's examination, unexpected fields), duplicates, and a dentist whose assignment ended; the list, search, filters, sorting and paging without code or text, and the options; another clinic's patient (404), another clinic's and another branch's users unable to read or change a row (403 or 404, stored row and history unchanged); each missing permission denying only its own action; a manager or a second dentist unable to act for the diagnosing dentist; closed patient refused; audit failure rolling back both create and confirm.
- 069, 070, 072, 073 and 075 suites run together before the full run. Full PHP suite: 1441 tests, 1345 passed, 26485 assertions, **96 errors, all the known old-path failures** (older tests requiring files from the old `database/migrations/` path); none in 075. PHPStan and Pint pass on my files.
- Not done: the React screen, sidebar link and Dari/Pashto text (Step 5). No role was granted the new permissions and the development database was not touched. Table 74 was not opened.
- Shared files touched: `Permission.php`, `config/permissions.php`, `bootstrap/app.php`.

## Step 4 acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing and 12 Search are accepted on the evidence above. Sorting, filtering and paging are built and tested in the listing but stay unticked until Step 6. Step 5 (React screen) has not started and waits for the owner's "Start Step 5".

## Step 5 evidence | 17 December 2026

Built (the screen and its wiring):
- [Page](../../resources/js/pages/clinic/diagnoses/index.tsx) `clinics/{clinic}/branches/{branch}/diagnoses`, rendered by the controller's `index` for browser visits (JSON for API calls). Right-to-left aware (`dir` from the language, `bdi` around numbers, names and times, `dir="auto"` on the clinical text).
  - **List:** patient number, tooth (or whole mouth), diagnosing dentist, time (UTC) and a status badge. It never shows the code or the text.
  - **Filters and paging:** patient-number search, dentist, tooth, status, from and to dates, rows per page, sort and order, search and reset, previous and next with "Page x of y".
  - **States:** loading, empty ("No diagnoses found."), validation errors, and an access-denied page when the server answers 401, 403, 404 or 419.
  - **Detail dialog** (fetched fresh, never cached): tooth, dentist, code name, text, language of the text and the status history. One named button per action, shown only when the server says the user may act: **Confirm**, **Resolve**, **Mark as entered in error** (asks for confirmation first). There is no edit and no delete button.
  - **New diagnosis dialog** (only with create permission): patient number search, patient, the patient's examinations, the user's own dentist record, tooth, reviewed code, text (2000 characters) and the language of the text. It says so when no reviewed code, no patient or no own dentist record is available.
- **Sidebar:** "Diagnoses" under Clinical, offered only when the server sends `diagnosesUrl` (patient view plus diagnosis view at some branch the user belongs to; the user's current branch first). Added `HandleInertiaRequests::diagnosesUrl`, the `global.d.ts` prop, the sidebar item and its test. The access-denied page already covers `clinic.diagnoses.*` (Step 4).
- **Dari and Pashto:** 22 new keys in `lang/fa-AF.json` and `lang/ps-AF.json` (machine-drafted, **need native review**); existing keys such as Confirm, Resolve, Patient, Dentist and the status words were reused.

Evidence:
- [diagnoses.test.tsx](../../tests/frontend/diagnoses.test.tsx): 8 tests pass (right-to-left list with no code or text; create button hidden without permission and the empty state; search, reset and paging through the server; open, read and confirm with its own button; every action hidden when not allowed, and mark-as-entered-in-error after confirmation; record from the server's choices with the exact request body; no reviewed code, no patient or no own dentist; validation errors and the access-denied page). Sidebar test for the new link added: app-sidebar test file passes.
- PHP page test added to DiagnosisAccessTest (`test_screen_renders_...`): permitted staff get the page with the list, teeth and dentists and no code or text in the props or the page source; a reader sees no create button; a user without diagnosis permission or from another clinic gets the access-denied page (403). DiagnosisAccessTest now has 7 tests, 222 assertions, passing (build run first, `withoutVite` in the page test).
- Whole frontend run: 76 test files, 331 tests pass. `tsc --noEmit` and `npm run build` clean. Full PHP suite: 1442 tests, 1346 passed, 26547 assertions, **96 errors, all the known old-path failures**, none in 075. PHPStan and Pint pass on my files (ESLint is not runnable here).
- **Not verified:** the screen was not opened in a real browser (no development database writes and no permission sync were done, so there is no logged-in demo user holding the new permissions); the Dari and Pashto text is machine-drafted.
- Shared files touched: `HandleInertiaRequests.php`, `global.d.ts`, `app-sidebar.tsx`, `app-sidebar.test.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`.

## Step 5 acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**: checkpoints 16 React UI and 20 Localization are accepted on the evidence above (the screen was not opened in a real browser and the Dari and Pashto text still needs native review). Step 6 has not started and waits for the owner's "Start Step 6".

## Step 6 evidence | 17 December 2026

Nothing new was built. The Step 5 full runs still stand (nothing changed since): full PHP suite 1442 tests, 1346 passed, 96 errors that are all the known old-path failures and none in 075; frontend 76 files, 331 tests; `tsc` and `npm run build` clean. Re-run now on my files: the diagnosis tests (`--filter=Diagnosis`, which includes the 070 code tests) 33 tests, 864 assertions pass; the diagnoses and sidebar frontend tests 18 pass; PHPStan and Pint pass.

**Sheet tests mapped to evidence**
- "Valid create and update succeeds and is audited": `DiagnosisAccessTest::test_create_confirm_resolve_void_are_audited_...` (create, confirm, resolve and void each succeed, each writes one signed audit event and one history event; neither the code nor the text, Latin or Dari, appears in any audit or history table).
- "Linking another clinic's record is rejected": the schema test (about 45 invalid inserts including another clinic's or patient's examination, dentist, patient, branch) and `test_rejects_bad_input_...` plus `test_other_clinics_and_branches_...` (another clinic's patient answers 404, another clinic's examination is refused, another clinic's dentist is refused).
- "Invalid state change is rejected": the schema test walks all 16 status pairs (only the approved ones succeed, entered in error is frozen), and the access test refuses confirming twice, resolving a resolved diagnosis and any action on an entered-in-error one with 422.
- "Another clinic cannot read or change rows": `test_other_clinics_and_branches_...` (list empty, detail 404, confirm 404, other branch 403, rows and history unchanged) and the screen test (403 access-denied page).
- Added by the approved plan: only the diagnosing dentist acts (`test_only_the_diagnosing_dentist_...`), exact permissions per action, closed patients refused, audit failure rolls back the write and its history event, content never changes and the history table is append-only (schema test), screen and no code or text in the page source.

**Checkpoints for this step**
- 13 Sorting, 14 Filtering, 15 Pagination: `test_listing_search_filters_sorting_and_pagination_...` (sort by status, filters by patient, tooth, dentist, status, dates and patient-number search, per-page 10 to 100, unsupported sort or per-page value refused with 422) and the page test that searches, resets and pages through the server.
- 17 Create: the create dialog and the create route, tested above.
- 18 Update: by the approved decision C the content of a diagnosis is never edited (a wrong diagnosis is marked entered in error and a new one recorded). What can change is its status, through the named actions Confirm, Resolve and Mark as entered in error, each audited; there is no edit route or edit button. Offered for your acceptance on that basis.
- 22 Automated tests: the suites above. 23 Acceptance tests: the sheet-test mapping above.
- **19 Delete / restore: proposed N/A.** Reason: decision E says nothing is deleted, not even a provisional diagnosis. The database refuses deletes by trigger, there is no delete route and no delete button, and a mistaken diagnosis is marked entered in error, which keeps it in the record. A restore therefore has nothing to restore.
- **21 Exports: proposed N/A.** Reason: the sheet asks for no export, and an export of diagnosis code and text would add a new place for sensitive clinical data to leave the system. No export route or button exists.
- 24 Close: Step 7, after your acceptance.

Still open and carried forward (not 075 failures): the 96 old-path test errors in older tests, the screen not opened in a real browser, native review of the Dari and Pashto text, clinician review of diagnosis codes (the reviewed list is empty), development-database steps (backup, migrations 062 to 075, permission sync, seeding) which wait for your word, tables 060 and 062 open on PostgreSQL, and the PostgreSQL waiver for 075 to be asked at close.

## Step 6 acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: 19 Delete / restore and 21 Exports are confirmed N/A for the written reasons above; 13 Sorting, 14 Filtering, 15 Pagination, 17 Create, 18 Update (status actions only, content never edited), 22 Automated tests and 23 Acceptance tests are accepted. Only 24 Close remains. Step 7 (close) has not started and needs the owner's "Approve and close", with the PostgreSQL waiver asked then.

## Close recorded on 17 December 2026

The owner replied **"Approve and close"**. Table 075 `diagnoses` is signed off. The PostgreSQL build was not done and is waived as the owner's decision, as for the earlier tables; the migration refuses any non-SQLite database. Carried forward, not 075 failures: the 96 old-path test errors in older tests; the screen not opened in a real browser; native review of the Dari and Pashto text; clinician review of diagnosis codes (the reviewed list is empty, so no code can be recorded on a real clinic yet); the development database steps (backup, migrations 062 to 075, permission sync, seeding) waiting for the owner's word; tables 060 and 062 open on PostgreSQL. Table 74 `dental_finding_surfaces` was not opened and opens only on "Open 74". Stopping here.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Status: Closed on 17 December 2026. 01 to 24 done (19 and 21 N/A).

## Addendum after close | demo access seeder | 20 December 2026

At the owner's request (answer: both) a demo-only seeder was added without reopening the table: [DemoDiagnosisAccessSeeder](../../database/seeders/Diagnoses/DemoDiagnosisAccessSeeder.php), listed in `DemoDataSeeder` after `DemoRoleUsersSeeder`. It links the demo login `kabul_dentist` to the demo dentist's employee record, creates the clinic role `demo_diagnosing_dentist` (patient, examination, finding and the five diagnosis permissions; no system role or matrix change) and gives it to that login at the Kabul main branch, each with a signed console audit. It activates the three seeded diagnosis codes only when `DEMO_DIAGNOSIS_CODES_REVIEWED=true` is set in a local or testing environment; `config/diagnosis-codes.php` then lists them as reviewed. The flag stands in for clinical review in demos only and is off by default (a real clinic still needs a clinician's review). Tests: `DiagnosisDemoAccessSeederTest` (3 tests, 27 assertions; the demo login can open the options and record a diagnosis); with the other diagnosis tests 36 tests, 891 assertions pass; PHPStan and Pint pass. Run on a copy of the dev database (migrations, permission sync, role sync, full demo seed with the flag): codes active, 8 demo diagnoses, dentist linked, role with 8 permissions assigned once, foreign-key check clean; the copy was deleted and the real dev database is untouched.
