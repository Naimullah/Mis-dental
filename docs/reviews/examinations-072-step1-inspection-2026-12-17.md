# 072 examinations | Step 1 inspection | 17 December 2026

Sheet: R1.6, S04 Examinations, findings & diagnoses, size M (2 days), **protected** lifecycle (no routine soft delete of signed or evidentiary rows; correction through approved actions; draft deletion only if explicitly approved). Needs: appointments, clinic_branches, clinics, dentists, locales, patients. Used later by: dental_findings (73), diagnoses, patient_tooth_events, prescriptions, patient_documents.

**This is not a catalog like 069 to 071.** It is clinical patient data with a signing workflow, so the design below follows the closest patient-clinical table I built (patient allergies, with its branch and patient authorization and "no clinical text in the audit log") and the protected-record style of appointments (065).

**Status of earlier tables:** 064 to 071 are closed. 060 and 062 stay open on a PostgreSQL blocker. The 101 old-path test failures from another session's migration-folder reorganisation are untouched.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `examinations`, and no `chief_complaint` or `clinical_notes` column anywhere. The only hits are two forward references that already expect this table: the appointment service lists `examinations.appointment_id` as a dependent (so an appointment with an examination cannot be archived, and the guard fails closed until this table exists), and the service catalog seed has an "EXAM" service (`Dental examination`, not a table).

**Legacy app (`D:\dental\dentalMIS`).** No examination table, model, migration or page. The only match is the legacy RBAC seeder (a permission name for the clinical roadmap). Nothing to carry over.

**Dependencies (all present in the new app):**
- `appointments` (065, closed): has `UNIQUE (clinic_id, id)` and `UNIQUE (clinic_id, branch_id, id)`, so an examination can reference its appointment with the same clinic and branch.
- `clinic_branches`: `UNIQUE (clinic_id, id)`. `patients`: `UNIQUE (clinic_id, id)` and clinic-scoped access rules (clinical patients per branch, closed patients refused). `dentists`: `UNIQUE (clinic_id, id)`, active status and dated branch assignments; an employee can be linked to a user, so "the signing user is the examining dentist" can be checked. `locales`: `code` is unique and already the target of other `…locale_code` foreign keys. `clinics`: present.
- I did not re-open the sign-off records of the tables before 064; the migrations, models and tests for all six exist and pass in the full suite.

**Gaps the sheet leaves open (these need your decisions):**
1. **Signing and amending need more columns.** The sheet has only `created_at`. A signed record needs who created it, who signed it and when, and an update time. Proposed additions below.
2. **"Original notes retained" cannot be met by one row.** Amending a signed note overwrites its text, and the audit trail must never hold clinical text. So a place for the earlier text is needed (decision D).
3. **Draft deletion.** The sheet allows it only if explicitly approved (decision E).
4. **The sheet's "update" permission is not enough.** Each state change is a named action, so signing and amending get their own permissions (decision B).
5. **Two lines in the sheet are for you:** confirm the 11 columns, and decide the optional `authored_locale_code`.

## Proposal

### Columns (the 11 sheet columns plus 4 additive ones; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key |
| `clinic_id` | BIGINT | required, FK clinics.id; fixed |
| `branch_id` | BIGINT | required, composite FK (clinic_id, branch_id) to clinic_branches; fixed |
| `patient_id` | BIGINT | required, composite FK (clinic_id, patient_id) to patients; fixed |
| `appointment_id` | BIGINT | optional, composite FK (clinic_id, branch_id, appointment_id) to appointments; fixed once signed |
| `dentist_id` | BIGINT | required, composite FK (clinic_id, dentist_id) to dentists; fixed once signed |
| `chief_complaint` | TEXT | required, 1 to 2000 characters, safe text; sensitive |
| `clinical_notes` | TEXT | required, 1 to 8000 characters, safe text; sensitive |
| `examined_at` | UTC text `Y-m-d H:i:s` (TIMESTAMPTZ on PostgreSQL) | required, not in the future |
| `status` | VARCHAR(40) | required: `draft`, `signed`, `amended` (CHECK and PHP enum) |
| `created_at` | UTC text | required, fixed |
| `authored_locale_code` | VARCHAR(20) | optional [v5.1], FK locales.code; language metadata of the note, text itself unchanged |
| **added** `created_by` | BIGINT | required, FK users; fixed |
| **added** `updated_at` | UTC text | required |
| **added** `signed_at`, `signed_by` | UTC text, BIGINT FK users | both empty while draft, both set once signed or amended |

No `deleted_at` (protected). Keys and indexes: primary key; unique (clinic_id, id), (clinic_id, branch_id, id) and (clinic_id, patient_id, id) so tables 73 onward can reference an examination with the same clinic, branch and patient; indexes on clinic, branch, patient, appointment, dentist, locale, and (clinic_id, branch_id, examined_at). Runs on in-memory SQLite and refuses other drivers, as for 064 to 071.

### States and allowed changes (all named actions; every other move is rejected)

| From | Action | To | Rule |
|---|---|---|---|
| (new) | create | draft | text, date, dentist and patient valid |
| draft | update | draft | any editable field |
| draft | sign | signed | by the examining dentist (decision C); sets `signed_at` and `signed_by`; records note version 1 |
| signed | amend | amended | new text; the previous text stays in the version history; changes `updated_at` |
| amended | amend | amended | same again, one more version |

Not allowed: signed or amended back to draft, draft straight to amended, signing twice, any change of clinic, branch, patient, creator or creation time, any delete. Once signed, the examining dentist, appointment link and examination time change only by amending.

## Decisions I recommend (A to N)

- **A. Columns:** as above (the 11 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by`), including `authored_locale_code` (set from the author's screen language, shown as metadata).
- **B. Permissions** (all High, branch-scoped, default deny): `clinic.examinations.view`, `.create`, `.update` (draft edits), `.sign`, `.amend`. Every action also needs patient view access at the branch, as for allergies.
- **C. Who may sign:** only the examining dentist (the user linked to that dentist's employee record) with the sign permission. Amending needs the amend permission and the same dentist. A manager cannot sign for a dentist.
- **D. Keeping the original notes:** a small append-only companion table `examination_note_versions` (clinic, examination, version number, the two texts, status, author, time), written when an examination is signed and each time it is amended, with the same protection as the main table (no change, no delete). It is **an extra table not in the roadmap**, and without it the sheet's "original notes retained" cannot be met. It is built inside this checkpoint and covered by the same tests. If you refuse it, amending would have to be blocked.
- **E. Drafts are never deleted.** No row of this table can be deleted; a draft that is no longer wanted stays a draft. (If you want draft deletion, say so and I will add a draft-only delete action with its own permission and audit event; the sheet allows it only on your explicit approval.)
- **F. Rules that read other tables** live in the service (as for appointments), because triggers that read other tables break table rebuilds: the patient is visible at the branch and not closed; the dentist is active and assigned to the branch at the examination date; an appointment, when given, belongs to the same clinic, branch and patient and is `arrived`, `in_treatment` or `completed`; the locale is active; `examined_at` is not in the future. One examination per appointment (partial unique index, decision I below).
- **G. Sensitive text:** `chief_complaint` and `clinical_notes` are never written to the audit log, never put in error messages or URLs, never returned in list rows, and every response that carries them is `no-store`. The audit event records the patient, dentist, appointment, status, branch and **field names** that changed, never the text.
- **H. Service and audit:** `ExaminationService`, one transaction per action with the patient row locked; signed audit events `examination.created`, `.updated`, `.signed`, `.amended`.
- **I. One examination per appointment:** a partial unique index on (clinic_id, appointment_id) where an appointment is set. Say so if you want several examinations per appointment.
- **J. Visibility:** an examination is visible and editable only at its own branch, to users with that branch's membership, role and permission (the sheet's "user without that branch is denied"). A patient-wide history across branches is not built here.
- **K. Screens:** a branch workflow page `clinics/{clinic}/branches/{branch}/examinations`: filters (patient search, dentist, status, date range), sorting, paging, no clinical text in the list; a detail panel and form with one named button per action (Save draft, Sign, Amend), the version history, Dari and Pashto strings, right to left with text direction `auto` for notes, and validation, empty, loading and access-denied states; sidebar link under Clinical.
- **L. Seed data:** a **demo-only** seeder (local and testing) creating one draft, one signed and one amended example per demo clinic, with plainly synthetic text ("Demo ..."), through the service so audit and versions are written. No seed data in production.
- **M. Folder:** migration in `database/migrations/findings/` (the S04 folder).
- **N. PostgreSQL:** not built; SQLite triggers; waiver asked at close.

**Sheet tests (step 6), to be written:** valid create and update succeeds and is audited; linking another clinic's record is rejected (patient, dentist, appointment and branch from another clinic); an invalid state change is rejected; another clinic cannot read or change rows; a user without that branch is denied. I add: text never appears in the audit log, versions are kept and cannot be changed, only the examining dentist can sign.

## Open questions for you
1. Approve the 11 sheet columns and the 4 additive ones (`created_by`, `updated_at`, `signed_at`, `signed_by`)? (A)
2. Optional column `authored_locale_code`: include it? (A)
3. Approve the states and allowed changes in the table above? (states)
4. Approve the five permissions, and signing and amending only by the examining dentist? (B, C)
5. Approve the extra append-only table `examination_note_versions` to keep original notes? (D)
6. Drafts: no deletion at all (my recommendation), or add a draft-only delete? (E)
7. Approve one examination per appointment, and visibility only at the examination's own branch? (I, J)
8. Approve the demo-only seeder with synthetic text, and the folder `database/migrations/findings/`? (L, M)

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to N and questions 1 to 8 are approved as written, including the 11 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by`; the optional `authored_locale_code`; the states draft, signed, amended with the named actions; the five permissions with signing and amending only by the examining dentist; the extra append-only table `examination_note_versions`; no deletion of drafts; one examination per appointment; visibility only at the examination's own branch; the demo-only seeder with synthetic text; and the folder `database/migrations/findings/`. PostgreSQL (N) is confirmed at close.

## Step 3 evidence | 17 December 2026

Built (additive; the only shared file touched is the demo seeder list):
- [Migration](../../database/migrations/findings/2026_12_17_170000_create_examinations_table.php) with two tables, refusing PostgreSQL; `down()` refuses when either has rows.
  - **`examinations`**: the 11 sheet columns plus `created_by`, `updated_at`, `signed_at`, `signed_by`; no `deleted_at`. Composite tenant keys to branch, patient, appointment (clinic, branch and appointment together) and dentist; unique (clinic, id), (clinic, branch, id) and (clinic, patient, id) for tables 73 onward; one examination per appointment (partial unique index); indexes on every foreign key and (clinic, branch, examined_at). Checks: both texts non-blank, no control characters, at most 2000 and 8000 characters; UTC time format; status in draft, signed, amended; a draft has no signature and a signed or amended row has both. Triggers: starts only as a draft; clinic, branch, patient, creator and creation time fixed; status moves only draft to signed and signed to amended (amended may repeat); the signature is fixed once set; text, dentist, appointment link, examination time and locale change only when the new status is amended; no delete.
  - **`examination_note_versions`** (approved extra table): clinic, examination, version number, status, dentist, both texts, examination time, locale, saved by, saved at. Version 1 must be signed, later ones amended; numbers must follow in order; tied to the same clinic's examination and dentist; no update, no delete.
- [ExaminationStatus](../../app/Enums/ExaminationStatus.php) enum with the allowed moves; [Examination](../../app/Models/Examinations/Examination.php) and [ExaminationNoteVersion](../../app/Models/Examinations/ExaminationNoteVersion.php) models (the texts are hidden from serialization; no soft delete); [factory](../../database/factories/Examinations/ExaminationFactory.php) with plainly synthetic text and `signed` and `amended` states that keep the same note versions.
- [DemoExaminationSeeder](../../database/seeders/Examinations/DemoExaminationSeeder.php): demo-only (local and testing); three examinations (amended, signed, draft) per demo clinic main branch for the demo patients and dentist, linked to the demo appointments; text is "Demo ..." only; idempotent including every state; signed console audit per step without any clinical text; retained note versions; batch rolls back if audit fails; listed in `DemoDataSeeder`.

Evidence:
- [ExaminationSchemaTest](../../tests/Feature/ExaminationSchemaTest.php): 8 tests, 147 assertions pass: replay with the exact column lists, the unique and partial indexes, factory and populated-rollback refusal; about 35 invalid inserts rejected (blank, too long, NUL, bad timestamps, wrong or non-draft status, half-set signature, bad locale, duplicate appointment, patient, dentist, branch and appointment of another clinic, appointment of another branch, missing clinic or user) and valid boundary ones accepted (including a Dari text with a line break); every forbidden status move rejected and every allowed one accepted; signed rows reject each text, dentist, appointment, time, locale and signature change unless amending; identity and delete rejected; note versions ordered, tied to their clinic, append-only; factory states keep the same versions; demo seeder idempotent (6 examinations, versions, 6 + 4 + 2 audit events, all console, none holding demo text), skips missing data, rolls back on audit failure and is in the demo list. PHPStan and Pint pass.
- Run on a **copy** of the development database: all pending migrations through 072 applied to the copy only (clean), the demo seeder created 6 examinations and 6 note versions for the 2 demo clinics, and the foreign-key check found no violation; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 072, the permission sync and the seeders are still pending there).
- Not yet built: validation, permissions, policy, service (including the rules that read other tables and the examining-dentist signing rule), routes, screen (Steps 4 and 5).
- Note: Pint re-ordered an import in the shared `DemoDataSeeder.php`.

## Step 3 owner acceptance, restated on 17 December 2026

The owner replied **"Accept Step 3"** to the Step 3 evidence above, accepting checkpoints 03 Migration, 04 Model and 05 DB integrity. They were already ticked from the owner's earlier "yes" (see the next section); this restates the acceptance in the owner's own words. Nothing else changes here: 19, 21, 22, 23 and 24 stay open.

## Step 6 owner acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 19 Delete / restore is **N/A** (protected records have no approved deletion or restore action; drafts are never deleted) and checkpoint 21 Exports is **N/A** (the approved workflow excludes exports). Checkpoints 22 Automated tests and 23 Acceptance tests are accepted. Only 24 Close remains; it needs the owner's "Approve and close" and the PostgreSQL waiver. The dentist dependency note ("dentist sign-off unconfirmed") is not closed by this acceptance.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

## Step 3 acceptance and Step 4 evidence | 17 December 2026

The owner replied “yes” to accepting 03–05 and continuing to Step 4 with the approved schema despite unconfirmed dentist sign-off. This does not close the dentists dependency.

- [Request](../../app/Http/Requests/Examinations/ExaminationRequest.php) validates action-specific fields. Times are UTC in YYYY-MM-DD HH:mm:ss format. The two clinical text fields preserve whitespace and are excluded from flashed input.
- [Policy](../../app/Policies/ExaminationPolicy.php) and [service](../../app/Services/Examinations/ExaminationService.php) enforce patient and examination permissions, branch visibility, active assignments on the branch-local examination date and appointment eligibility. Only the examining dentist can sign. The original signer must also be the examining dentist to amend. The signature, append-only snapshots and signed audit are transactional.
- [Routes](../../routes/examinations.php) expose six JSON endpoints for listing, detail, creation, draft edits, signing and amendment. Listing supports patient-number search, filters, sorting and pagination. Detail includes note history and is private with no-store. There is no deletion route.
- [Access tests](../../tests/Feature/ExaminationAccessTest.php) and schema tests passed together on in-memory SQLite. 13 tests, 239 assertions. Scoped PHPStan passed with a 768 MB process limit. Pint applied. Verification included cross-clinic and branch denial, mismatched patient appointments, repeated amendments, text privacy and forced audit rollback.
- 06–12 await owner review. The React workflow, localization, browser verification and final acceptance remain open. No persistent migration, permission sync, role grant or seeding was performed. Development migration 072 is pending. Table 073 was not started.

## Step 4 acceptance and Step 5 evidence | 17 December 2026

The owner approved Step 4 and requested Step 5. Checkpoints 06–12 are accepted.

- The [React screen](../../resources/js/pages/clinic/examinations/index.tsx) opens from Clinical for eligible branch members. It supports patient-number search, filters, sorting, pagination, draft creation and editing, signing, amendment and note history. Clinical text loads only on detail requests. The screen includes loading, validation, empty and denied states.
- Headless Edge used a disposable SQLite database and three test accounts at 390 × 850. Draft creation passed in English, Dari and Pashto. Both RTL dialogs measured 356 pixels for client and scroll width. English signing and amendment retained the original text in history.
- The examination suite passed on in-memory SQLite with 14 tests and 273 assertions, including screen permissions, scoped choices and list privacy. Eight sidebar tests passed. Production build, TypeScript, scoped PHPStan, Pint and frontend lint passed.
- Step 5 awaits owner acceptance. Checkpoints 13 onward remain open. Protected deletion and export are outside the implemented workflow. Dentist sign-off remains unconfirmed. No persistent database or role changes were made. Migration 072 remains pending in development.

## Step 5 acceptance and Step 6 evidence | 17 December 2026

The owner approved Step 5 and requested testing and acceptance. Checkpoints 13–18 and 20 are accepted.

- PHPUnit passed all 15 examination tests with 306 assertions on in-memory SQLite. Scoped PHPStan and Pint passed.
- The suite verifies audited creation and editing, rejection of foreign links and invalid transitions, signed history, rollback on audit failure and clinical text privacy. New assertions cover denied edits through both clinic URLs, denied signing and editing from another branch, unchanged notes and audit count after denial, and ordered results across two filtered pages.
- In mobile Edge with disposable test data, expanding the signed version revealed the original note after amendment. A future examination date produced a validation error. Correcting the date allowed draft creation and editing. Another clinic's URL returned HTTP 403 with the access-denied page.
- Checkpoints 22 and 23 await owner acceptance. Proposed N/A for 19 because protected records have no approved deletion or restore action, and 21 because the approved workflow excludes exports. Checkpoint 24 remains open. No development data or grants changed.

## Step 7 close recorded on 17 December 2026

The owner replied **"Approve and close"**. Table 072 `examinations` is closed: checkpoints 01 to 24 are done (19 and 21 N/A as confirmed). **PostgreSQL waiver:** the examinations and note-versions migration refuses non-SQLite and no PostgreSQL version was built; this is recorded as the owner's decision on closing, as for earlier tables. Carried forward, not closed by this: dentist sign-off unconfirmed; development database still lacks migrations 062 to 072, the permission sync and the demo seeders (needs backup and the owner's word); the 101 old-path tests from the migration-folder move. The next table is 73 dental_findings, not started; it opens only on the owner's "Open 73".
