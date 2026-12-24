# 073 dental_findings | Step 1 inspection | 17 December 2026

Sheet: R1.6, S04 Examinations, findings & diagnoses, size M (2 days), **protected** lifecycle (no routine soft delete of signed or evidentiary rows; correction through approved actions; draft deletion only if explicitly approved). Needs: clinics, examinations, patients, teeth. Used later by: dental_finding_surfaces (074).

**Status of earlier tables:** 064 to 072 are closed. 060 and 062 stay open on a PostgreSQL blocker. The 101 old-path test failures from another session's migration-folder reorganisation are untouched. Dentist sign-off is still carried forward as unconfirmed.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `dental_findings`. The only hits are the forward reference in `FindingCodeCatalog::inUse()` (069): it expects a `dental_findings.finding_code` column, treats an unexpected table shape as "in use", and so blocks archiving of any code that a finding uses. My column name must keep that contract.

**Legacy app (`D:\dental\dentalMIS`).** No findings, odontogram or examination table, model or migration. Nothing to carry over.

**Dependencies:**
- `examinations` (072, closed): `UNIQUE (clinic_id, id)`, `(clinic_id, branch_id, id)` and `(clinic_id, patient_id, id)` exist, built for this table. States draft, signed, amended; no row is deleted; versions of signed text are kept.
- `teeth` (global master data, no clinic column): `id`, `tooth_code` (2 digits, FDI), `dentition_type` (permanent or primary), `tooth_name`; identity immutable, deletion protected, seeded by migration (32 permanent and 20 primary teeth).
- `patients`: `UNIQUE (clinic_id, id)` and the clinical access rules used by 072. `clinics`: present.
- `finding_codes` (069, closed): platform catalog; `code` is unique; seeded codes are **inactive** until a clinician reviews them.
- I did not re-open the sign-off records of the tables before 064.

**Gaps the sheet leaves open (these need your decisions):**
1. The sheet has no `branch_id`, but access is branch-scoped. Tying each finding to its examination with the clinic, branch and patient together gives the branch and the same patient for free (no extra trust in the service).
2. The sheet has only `recorded_at`. Who recorded it and when it last changed need `created_by` and `updated_at`.
3. `finding_code` and `severity` have no allowed values in the sheet.
4. "Signed findings retention" means a finding of a signed examination must never silently change or disappear; the sheet does not say how a mistake is corrected (decision D).
5. Draft deletion is allowed "only if explicitly approved" (decision E).
6. `notes` is sensitive and optional; its size is not given.

## Proposal

### Columns (the 9 sheet columns plus 5 additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, FK clinics.id; fixed |
| `examination_id` | BIGINT | required; fixed |
| `patient_id` | BIGINT | required; fixed; same patient as the examination |
| `branch_id` (**added**) | BIGINT | required; fixed; same branch as the examination |
| `tooth_id` | BIGINT | optional, FK teeth.id; fixed. Empty means a whole-mouth finding. |
| `finding_code` | VARCHAR(40) | required, FK finding_codes.code; fixed |
| `severity` | VARCHAR(40) | required; one of mild, moderate, severe (CHECK and PHP enum) |
| `notes` | TEXT | optional, 1 to 2000 characters, safe text; **sensitive** |
| `recorded_at` | TIMESTAMPTZ (UTC text `Y-m-d H:i:s`) | required; not in the future (checked in the service) |
| `status` (**added**) | VARCHAR(40) | recorded or withdrawn |
| `created_by` (**added**) | BIGINT | required, FK users; fixed |
| `updated_at` (**added**) | UTC text | required |
| `withdrawn_at`, `withdrawn_by` (**added**) | UTC text, BIGINT FK users | both empty while recorded; both set when withdrawn; fixed after |

(`withdrawn_at` and `withdrawn_by` count as one addition; there is no `deleted_at`.)

### Keys, indexes, checks
- Primary key `id`. Unique (clinic_id, id), (clinic_id, examination_id, id) and (clinic_id, patient_id, id) for table 74 onward.
- Composite tenant FKs (the sheet asks for examination_id and patient_id): (clinic_id, branch_id, examination_id) to examinations(clinic_id, branch_id, id), and (clinic_id, patient_id, examination_id) to examinations(clinic_id, patient_id, id). Together they force the clinic, branch and patient of a finding to match its examination. Also (clinic_id, branch_id) to clinic_branches and (clinic_id, patient_id) to patients.
- Plain FKs: tooth_id to teeth(id), finding_code to finding_codes(code), created_by and withdrawn_by to users. All RESTRICT.
- Indexes: clinic_id, examination_id, patient_id, tooth_id (as the sheet), plus branch, finding_code, and (clinic_id, branch_id, recorded_at).
- One recorded finding per examination, tooth and code: partial unique index on (examination_id, COALESCE(tooth_id, 0), finding_code) where status = 'recorded'. Several surfaces of a tooth go in table 74, not as repeated findings.
- Checks: notes length and no control characters; severity and status lists; UTC format; withdrawn pair consistent with status.
- Triggers: insert only as recorded; identity fixed (id, clinic, branch, examination, patient, tooth, code, created_by); status moves only recorded to withdrawn; a withdrawn row is frozen; no delete.
- Rules that read other tables stay in the service (as in 072): examination state, examining dentist, patient not closed, finding code active and reviewed, recorded_at not in the future.
- The migration refuses non-SQLite and `down()` refuses when rows exist.

### Decisions to approve

- **A. Columns** as above; `branch_id` is added so branch access is checked directly and the database itself guarantees it matches the examination; no `deleted_at`.
- **B. Permissions** (High, branch-scoped, default deny): `clinic.dental_findings.view`, `.create`, `.update` (edit severity, notes and time while the examination is a draft), `.withdraw`. Every action also needs examination view access at the branch (and so patient view access).
- **C. Who may do what.** While the examination is a **draft**: users with create, update or withdraw permission at the branch. After it is **signed or amended**: only the examining dentist with that permission, and only by adding a new finding or withdrawing one; existing text, severity and time never change. A manager cannot change a signed examination's findings.
- **D. Correction of a signed finding = withdraw it and add a new one.** The withdrawn row stays visible in history with who and when; its notes are never rewritten or deleted. This gives "preserve historical visibility" and "signed findings retention".
- **E. No draft deletion.** Same as 072: a mistaken finding on a draft is withdrawn, not deleted. (If you want true draft deletion it must be service-only, because the database cannot read the examination state.)
- **F. Code rules** (service): the finding code must be active and clinically reviewed (069) when recorded; archiving a code later does not touch existing findings (the 069 guard already blocks archiving a code in use). Tooth, when given, must exist; the sheet does not require the tooth to match the patient's age or dentition.
- **G. Privacy:** notes are never in the audit log, errors, URLs or list rows; detail responses carrying notes are `no-store`; audit records examination, patient, tooth, code, severity, status and field names only.
- **H. Service** `DentalFindingService`: one transaction per action with the examination row locked; signed audit events `dental_finding.created|updated|withdrawn`.
- **I. Screen:** branch page `clinics/{clinic}/branches/{branch}/dental-findings`: list with search (patient number), filters (tooth, code, severity, status, date range), sorting and paging, no notes in the list; a form to add a finding to a chosen examination; edit while draft; Withdraw button; Dari and Pashto; validation, empty, loading and access-denied states; sidebar link under Clinical.
- **J. Demo-only seeder** (local/testing): plainly synthetic notes ("Demo ..."), one to two findings on each demo examination (draft, signed, amended), one withdrawn. The three seeded finding codes are inactive until reviewed; the demo seeder inserts rows that reference them directly, and the real screen will refuse inactive codes.
- **K. Migration folder** `database/migrations/findings/`. **L.** PostgreSQL not built; waiver asked at close.
- **M. Tests (Step 6):** valid create and update audited; another clinic's examination, patient or branch rejected; another clinic cannot read or change rows; user without the branch denied; invalid state change rejected; notes never in the audit log; only the examining dentist changes a signed examination's findings; withdrawn rows frozen.

### Questions for you (answer "Approve as recommended" to accept all)
1. Approve the 9 sheet columns plus `branch_id`, `status`, `created_by`, `updated_at`, `withdrawn_at`, `withdrawn_by`? (A)
2. Approve severity values mild, moderate, severe? (If you want others, say which.)
3. Approve the four permissions and the draft versus signed rules? (B, C)
4. Approve withdraw-and-add as the correction method, with no deletion at all? (D, E)
5. Approve the service rules for finding codes and teeth? (F)
6. Approve the branch page and the demo-only seeder with synthetic text? (I, J)

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to L and questions 1 to 6 are approved as written, including the 9 sheet columns plus `branch_id`, `status`, `created_by`, `updated_at`, `withdrawn_at`, `withdrawn_by`; severity mild, moderate, severe; the four permissions (view, create, update, withdraw) with draft versus signed rules; withdraw-and-add correction with no deletion; the service rules for codes and teeth; the branch page; the demo-only seeder; and the folder `database/migrations/findings/`. PostgreSQL (L) is confirmed at close.

## Step 3 evidence | 17 December 2026

Built (additive; the only shared file touched is the demo seeder list):
- [Migration](../../database/migrations/findings/2026_12_17_180000_create_dental_findings_table.php), refusing PostgreSQL; `down()` refuses when rows exist.
  - Columns: the 9 sheet columns plus `branch_id`, `status`, `created_by`, `updated_at`, `withdrawn_at`, `withdrawn_by`; no `deleted_at`.
  - Keys: composite tenant keys (clinic, branch, examination) and (clinic, patient, examination) to `examinations`, so a finding's clinic, branch and patient must match its examination; (clinic, branch) to branches and (clinic, patient) to patients; plain keys to `teeth.id`, `finding_codes.code` and users, all RESTRICT. Unique (clinic, id), (clinic, examination, id), (clinic, patient, id) for table 74. Indexes on clinic, examination, patient, tooth, plus branch with recorded time, code and both user columns. One recorded finding per examination, tooth (or whole mouth) and code; a withdrawn one does not block re-recording.
  - Checks: severity mild, moderate or severe; status recorded or withdrawn; notes 1 to 2000 characters, non-blank, no NUL; UTC format on all three times; recorded rows have no withdrawal, withdrawn rows have both.
  - Triggers: starts only as recorded; clinic, branch, examination, patient, tooth, code, recording time and creator fixed; status moves only recorded to withdrawn; a withdrawn row is frozen entirely; no delete.
  - Rules that read other tables (examination state, examining dentist, active reviewed code, closed patient, time not in the future, who may edit while draft) are left to the service in Step 4, as in 072.
- Enums [DentalFindingSeverity](../../app/Enums/DentalFindingSeverity.php) and [DentalFindingStatus](../../app/Enums/DentalFindingStatus.php); [DentalFinding](../../app/Models/DentalFindings/DentalFinding.php) model (notes hidden from serialization, no soft delete, no created_at column); [factory](../../database/factories/DentalFindings/DentalFindingFactory.php) with synthetic notes and a `withdrawn` state.
- [DemoDentalFindingSeeder](../../database/seeders/DentalFindings/DemoDentalFindingSeeder.php): demo-only; four findings on the demo examinations of each demo clinic (one withdrawn), "Demo ..." notes only; idempotent including withdrawn rows; signed console audit per step without any note text; rolls back if audit fails; skips when demo examinations or codes are missing; listed in `DemoDataSeeder` after `ToothStatusCodeSeeder` (the finding codes must exist first). It refers directly to the three seeded finding codes, which are still inactive until a clinician reviews them.

Evidence:
- [DentalFindingSchemaTest](../../tests/Feature/DentalFindingSchemaTest.php): 7 tests, 124 assertions pass. They cover: replay with exact column list, unique and plain indexes, factory, populated-rollback refusal; about 40 invalid inserts rejected (severity, notes blank, too long or NUL, bad timestamps, wrong or half-set status and withdrawal, unknown tooth or code, examination, patient, branch, clinic or creator of another clinic or mismatched with the examination) and boundary values accepted (including a Dari note with a line break and a 2000-character note); duplicate recorded finding for the same tooth and code rejected, whole-mouth duplicate rejected, a withdrawn one does not block; identity, status transitions, frozen withdrawn rows and delete rejected; seeder idempotent (8 findings, 8 + 2 audit events, all console, no note text), skips missing data, rolls back on audit failure, and is in the demo list. PHPStan (own files) and Pint pass; Pint re-ordered an import in the shared `DemoDataSeeder.php`.
- Run on a **copy** of the development database: all pending migrations through 073 applied to the copy only (clean) and the full demo seeder run; 8 findings (6 recorded, 2 withdrawn) beside 6 examinations and 52 teeth; the foreign-key check found no violation; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 073, the permission sync and the seeders are still pending there).
- Not yet built: validation, permissions, policy, service, routes, screen (Steps 4 and 5).

## Step 3 acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**: checkpoints 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above. Step 4 (validation, permissions, policy, service, audit, HTTP, listing) has not started and waits for the owner's "Start Step 4".

## Step 4 evidence | 17 December 2026

Built (validation, permissions, policy, service, audit, HTTP and listing; the screen is Step 5):
- **Permissions** (High, default deny): `clinic.dental_findings.view`, `.create`, `.update`, `.withdraw`, added to [Permission.php](../../app/Models/Permissions/Permission.php) and [config/permissions.php](../../config/permissions.php). No role is granted them by this step; no permission sync was run.
- [DentalFindingPolicy](../../app/Policies/DentalFindingPolicy.php): every action needs patient view, examination view, finding view and its own permission at the branch.
- [Request](../../app/Http/Requests/DentalFindings/DentalFindingRequest.php): create takes examination, optional tooth (must exist), finding code (upper-case pattern), severity (mild, moderate, severe), optional notes (1 to 2000 characters, no NUL), optional UTC time `Y-m-d H:i:s`; update takes severity and notes only; withdraw takes nothing; any other field or query string is refused. Surrounding spaces in notes are trimmed by the framework, and a notes value of only spaces becomes empty. `notes` was added to the "never flash" list in `bootstrap/app.php` (shared file).
- [Service](../../app/Services/DentalFindings/DentalFindingService.php): one transaction per action; the branch, the examination and the patient rows are locked; the finding must belong to the signed-in clinic, the branch and a patient the user may see clinically; a closed patient (deceased or merged) is refused. Finding code must be active, not archived and listed as clinically reviewed in `config/finding-codes.php` (the list is empty today, so no code can be recorded on a real clinic until a clinician reviews one); time may not be in the future; one recorded finding per tooth and code. On a **draft** examination users with the permission add, edit severity and notes, and withdraw; on a **signed or amended** examination only its examining dentist may add or withdraw, and nobody may edit. A withdrawn finding cannot change. Nothing is deleted. A save that changes nothing is not audited. SQL errors are replaced by a generic error so clinical text never leaks.
- **Audit:** signed events `dental_finding.created|updated|withdrawn` with the field names, status, examination, patient, tooth, code and severity only; notes appear only as the word "changed" and are never stored in the audit. Audit failure rolls the write back.
- [Routes](../../routes/dental-findings.php) (registered in `bootstrap/app.php`) and [controller](../../app/Http/Controllers/Clinic/DentalFindings/DentalFindingController.php): `GET /clinics/{clinic}/branches/{branch}/dental-findings` (list), `/options` (examinations the user may add to, the 52 teeth, reviewed active codes), `/{finding}` (detail with notes and what the user may do, `no-store`), `POST` create, `PUT` update, `PATCH .../withdraw`. No delete route. The list supports patient-number search, filters (examination, patient, tooth, code, severity, status, dates), sorting, and paging of 10, 25, 50 or 100; it never contains notes.

Evidence:
- [DentalFindingAccessTest](../../tests/Feature/DentalFindingAccessTest.php): 6 tests, 142 assertions pass. They cover: create, update and withdraw audited with no notes in any audit table (Latin and Dari text); an unchanged save not audited; every bad input refused (inactive, unknown, unreviewed or lower-case code, unknown tooth, bad severity, long notes, future or malformed time, unexpected fields); duplicates refused; list search, filters, sorting, paging and no notes in the list; another clinic's examination refused (404) in both directions; another clinic and a same-clinic user without the branch cannot read or change a row (403 or 404) and the row is unchanged; missing permissions deny only the matching action; signed examinations: a manager cannot add or withdraw, the examining dentist can, nobody can edit, the original finding is kept; closed patient refused; audit failure rolls back both create and withdraw.
- The 069 test that stands in a fake `dental_findings` table now drops the real table first (my own earlier test; one line added). With 069, 072 and 073 suites together: 46 tests, 1021 assertions pass.
- Full PHP suite: 1426 tests, 1325 passed, 101 errors, **all 101 are the known old-path failures** from the migration-folder reorganisation (older tests requiring files from the old `database/migrations/` path); none are in 073. PHPStan and Pint pass on my files.
- Not done: the React screen, sidebar link and Dari/Pashto text (Step 5). No role was granted the new permissions and the development database was not touched.
- Shared files touched: `Permission.php`, `config/permissions.php`, `bootstrap/app.php` (route file, `notes` flash exclusion).

## Step 4 acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**: checkpoints 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing and 12 Search are accepted on the evidence above. Step 5 (React screen, sidebar link, Dari and Pashto text, frontend tests) has not started and waits for the owner's "Start Step 5". Open point carried forward: the reviewed finding-code list is empty, so no code can be recorded on a real clinic until a clinician reviews one.

## Step 5 evidence | 17 December 2026

Built (the screen; no change to rules or the database):
- [React page](../../resources/js/pages/clinic/dental-findings/index.tsx) at `clinics/{clinic}/branches/{branch}/dental-findings`: search by patient number; filters for tooth, finding code, severity, status and dates (UTC); sorting; rows per page; previous and next. Rows show patient number, tooth (or "Whole mouth"), code name, severity and status, never notes. A dialog opens the detail (notes loaded only then, `no-store`), with one named button per action: **New finding** (search by patient number, pick an examination, tooth or whole mouth, a reviewed code, severity, notes), **Edit finding** (severity and notes, draft examinations only), **Withdraw** (asks for confirmation, keeps the row as withdrawn). A signed examination's finding shows a plain explanation that it can only be withdrawn. States: loading, empty ("No findings found."), validation errors from the server, "No reviewed finding codes are available yet.", and an access-denied page when the server answers 401, 403, 404 or 419.
- The controller index now answers JSON or the Inertia page ([controller](../../app/Http/Controllers/Clinic/DentalFindings/DentalFindingController.php)); the page receives the branch name, the paged list (no notes), filters, the 52 teeth and the code names, and whether the user may create.
- Sidebar: "Dental findings" under **Clinical**, offered only to users whose branch role has patient, examination and finding view access (`dentalFindingsUrl` shared in `HandleInertiaRequests`, type added to `global.d.ts`). The access-denied page for this screen is added to the list in `bootstrap/app.php` (shared file). The build generated the route helpers under `resources/js/routes/clinic/dental_findings` and `resources/js/actions`.
- Localization: 18 new English keys added to `lang/fa-AF.json` (Dari) and `lang/ps-AF.json` (Pashto); both files round-trip unchanged and no key from the page is missing. **The Dari and Pashto text is machine-drafted and needs native review.** The page sets text direction from the language, keeps codes, numbers and times left to right with `bdi`, and uses `dir="auto"` for notes.

Evidence:
- [Frontend tests](../../tests/frontend/dental-findings.test.tsx): 8 tests pass (list right to left with no notes, create button only with permission, empty state, search, reset and paging through the server, open and withdraw with confirmation, signed-examination explanation, create from server choices with the exact request body, no-reviewed-codes message, validation error and access-denied page). One sidebar test added to [app-sidebar.test.tsx](../../tests/frontend/app-sidebar.test.tsx). Full frontend run: 75 files, 322 tests pass. TypeScript clean; production build succeeds.
- [PHP page test](../../tests/Feature/DentalFindingAccessTest.php) (7 tests, 196 assertions in the file now pass): the page renders for permitted staff with the right props and no notes, `canCreate` follows the permission, and a user without the finding permission or from another clinic gets the access-denied page with status 403. PHPStan and Pint pass on my files.
- Full PHP suite: 1427 tests, 1329 passed, 96 old-path errors (the known migration-folder failures; down from 101 because another session fixed some), and 2 errors in `RolePermissionConcurrencyTest`, which spawns separate processes and waits on temporary files; it failed under full-suite load and **passes alone (3 tests, 27 assertions)**, so I treat it as timing and not related to 073.
- **Not done:** I did not open the screen in a real browser (no Edge run with disposable data as in 072), so mobile layout, the actual Dari and Pashto rendering and the dialog behaviour are checked only by the component tests. Checkpoints 19 Delete / restore and 21 Exports have no feature: proposed N/A for 19 (findings are never deleted; withdrawing is the correction) and for 21 (the approved workflow has no export). No development data, roles or permission grants changed.

## Step 5 acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**: checkpoints 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update and 20 Localization are accepted on the evidence above. Not yet verified in a real browser, and the Dari and Pashto text still needs native review. Step 6 (full test runs, sheet-test mapping, N/A decisions for 19 and 21, acceptance) has not started and waits for the owner's "Start Step 6".

## Step 6 evidence | 17 December 2026

Runs (after the Step 5 acceptance):
- 069 + 072 + 073 suites together: 47 tests, 1075 assertions pass.
- Full PHP suite: 1427 tests, 1331 passed, 26113 assertions, **96 errors, all the known old-path failures** (older tests that require files from the old `database/migrations/` path; none in 073). No other failure; this time the process-timing test `RolePermissionConcurrencyTest` also passed.
- Frontend: 75 files, 322 tests pass. TypeScript clean. Production build succeeds.
- PHPStan and Pint (check only) pass on all 073 files.

The sheet's three tests, mapped to the suite:
1. **"Valid create and update succeeds and is audited"** — `DentalFindingAccessTest::test_create_update_withdraw_are_audited_without_notes_and_withdrawn_rows_stay` (create, update and withdraw each write one signed audit event; notes appear in no audit table; an unchanged save is not audited), plus `DentalFindingSchemaTest` for the database rules and `test_demo_seeder_is_idempotent_audited_without_notes_and_skips_missing_data`.
2. **"Linking another clinic's record is rejected"** — `DentalFindingSchemaTest::test_invalid_values_and_foreign_links_are_rejected` (database refuses another clinic's examination, patient, branch, tooth-less links, and a patient or branch that does not match the examination) and `DentalFindingAccessTest::test_other_clinics_and_branches_cannot_read_or_change_or_link_records` (404 for another clinic's examination through either clinic's URL).
3. **"Another clinic cannot read or change rows"** — the same access test: another clinic, and a same-clinic user without the branch, get 404 or 403 on list, detail, create, update and withdraw, and the stored row is unchanged.

Also covered beyond the sheet: bad input and inactive or unreviewed codes, duplicates, list search, filters, sorting and paging without notes, signed-examination rules (only the examining dentist adds or withdraws, nobody edits, the original is kept), closed patients, audit rollback, frozen withdrawn rows, the page and its access-denied state, and the frontend behaviour.

Not covered, said plainly: the screen was not opened in a real browser (mobile layout, real Dari and Pashto rendering); the Dari and Pashto text is machine-drafted and awaits native review; no finding code can be recorded on a real clinic until a clinician lists a reviewed code in `config/finding-codes.php`; PostgreSQL is not built (waiver at close).

**Proposed N/A (needs the owner's "Confirm N/A"):**
- **19 Delete / restore:** findings are protected evidence. There is no deletion route, no restore, and the database refuses deletes; a mistake is corrected by withdrawing the finding and recording a new one (approved decisions D and E).
- **21 Exports:** the approved workflow has no export of findings, and notes are sensitive clinical text that must not leave the screen.

Checkpoints 22 Automated tests and 23 Acceptance tests await the owner's acceptance; 24 Close remains open. No development data, roles or permission grants changed.

## Step 6 owner acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 19 Delete / restore is **N/A** (findings are protected evidence: no delete or restore route, the database refuses deletes, and a mistake is corrected by withdrawing and recording a new finding) and checkpoint 21 Exports is **N/A** (the approved workflow has no export; notes are sensitive clinical text). Checkpoints 22 Automated tests and 23 Acceptance tests are accepted. Only 24 Close remains; it needs the owner's "Approve and close" and the PostgreSQL waiver.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Status: Closed on 17 December 2026. 01 to 24 done.

## Step 7 close recorded on 17 December 2026

The owner replied **"Approve and close"**. Table 073 `dental_findings` is closed: checkpoints 01 to 24 are done (19 and 21 N/A as confirmed). **PostgreSQL waiver:** the migration refuses non-SQLite and no PostgreSQL version was built; this is recorded as the owner's decision on closing, as for earlier tables. Carried forward, not closed by this: no real-browser check of the screen; Dari and Pashto text awaits native review; no finding code can be recorded on a real clinic until a clinician lists a reviewed code in `config/finding-codes.php`; dentist sign-off unconfirmed; the development database still lacks migrations 062 to 073, the permission sync and the demo seeders (needs backup and the owner's word); about 96 old-path tests from the migration-folder move. The next table is 74 dental_finding_surfaces, not started; it opens only on the owner's "Open 74".
