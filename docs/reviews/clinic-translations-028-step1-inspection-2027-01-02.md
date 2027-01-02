# 028 clinic_translations | Step 1 inspection and Step 2 proposal | 2 January 2027

Sheet: tables 26 to 47 work sheet, third entry. Requirements: edited inside the parent form; PK locale_code (with the clinic); one row per parent and language; fallback to the default language; duplicate language rejected; tenant isolation; valid create and update succeed and are audited. Previous table: 027 clinic_legal_entities (closed 2 January 2027). Next on the sheet: 029 clinic_branches.

Status: Steps 1 and 2 accepted on 2 January 2027. Step 3 not started.

## Findings

**The table already exists and works; it is a small, complete piece.** The v5.1 inspection had it as "no migration found" on 5 December; the migration, guard, model, service, screen and tests were added after that.

| Part | State |
| --- | --- |
| Migration `clinics/2026_11_29_090000_create_clinic_translations_table.php` | `clinic_id` FK to `clinics` restrict; `locale_code` VARCHAR(20) FK to `locales.code` restrict; `display_name` 1 to 160 (trimmed, not blank); `public_description` nullable up to 4000; **PK `(clinic_id, locale_code)`** (this is the sheet's "one row per parent and language"; the primary key covers `clinic_id`); index on `locale_code` |
| Migration `clinics/2026_12_07_000000_guard_clinic_translation_identity.php` | Trigger: a translation's clinic or language can never change (SQLite and PostgreSQL branches) |
| Migration `core/2026_12_08_000000_add_soft_delete_to_removable_records.php` | Adds `deleted_at`: removal is a soft removal, history kept |
| Model `ClinicTranslation` | Keyless model, `HidesRemoved` scope, a `locale` relation; no fillable list, no casts, no factory, no property docs; written through the query builder by the service |
| Service `ClinicTranslations` | `save` and `remove`: permission `platform.clinics.translations.manage` plus view clinics, clinic row locked, closed clinic refused, the language must exist and be enabled, upsert on the key so a second save of a language updates the one row (and revives a removed one), nothing written when nothing changed; transaction |
| Request `SaveClinicTranslationRequest` | Text normalized and checked for unsafe characters, name required up to 160, description up to 4000, `clinic_id` and `locale_code` refused; Dari and Pashto labels present |
| Routes and screen | `PUT` and `DELETE platform/tenants/clinics/{clinic}/translations/{locale}` (manage permission). Edited in a **Translations dialog on the Clinics page** (`clinic-translation-dialog.tsx`), not a page of its own: language, display name, public description, Save and Remove |
| Fallback | In `ClinicQuery`: the interface language's translation, else the translation in the clinic's default language, else the clinic name; only enabled languages and not-removed rows count. Tested |
| Audit | `clinic.translation_created`, `_updated`, `_removed`: actor, clinic, entity `clinic:locale`, signed; **no before and after values** |
| Tenant scope | Platform only. A user without the manage permission cannot write, and a viewer sees only the localized name of each clinic, not the full set (tested). No clinic-scoped user path exists |
| Development database (read only) | 6 rows (clinics 1 and 2, each in English, Dari and Pashto), none removed; indexes and trigger present; no `clinic.translation_*` audit events (rows were seeded) |
| Tests | `ClinicTranslationTest` (4 tests): fallback chain and audit of create, update and remove; viewers cannot edit or read the full set; the database refuses a duplicate language, unknown clinic or language, a blank name and an oversize description; the database refuses moving a translation. No frontend test of the dialog |

**Legacy app (`D:\dental\dentalMIS`).** No `clinic_translations` migration or model; the legacy clinics model note says so. Nothing to compare.

## Where it differs from the sheet

1. **Audit carries no values** (name and description changes are not recorded), unlike the approach used for tables 26 and 27.
2. **No model hygiene**: no factory, no property docs, no fillable list.
3. **No dialog test** on the frontend.
4. **Tests missing** for: a clinic-scope user denied, a save for one clinic never touching another, the fallback when the default-language row is removed or its language disabled, a second save of a language leaving one row, and re-saving a removed language.
5. **No list of its own**: the clinics list (search, sort, paging) already searches by the localized name; a separate list, search, sort, filter and paging for translations is not part of an edited-inside-parent table.
6. PostgreSQL not run.
7. The full PHP suite from table 27 has not reported (the note for 027 says so).

## Proposed design (needs your approval)

**Columns stay as they are** (clinic, language, name, description; PK `(clinic_id, locale_code)`); no migration.

1. **Schema:** unchanged.
2. **Model:** add property documentation and a `ClinicTranslationFactory` (clinic and language passed in, existing and enabled).
3. **Audit:** record before and after for `display_name` and `public_description` on created, updated and removed events (these are public texts, not secrets), signed, in the same transaction.
4. **Fallback:** keep the current chain; add tests for the missing cases (default-language row removed or language disabled, removed rows ignored, interface language first).
5. **Duplicate language:** keep the upsert (a second save edits the same row, never a second one) and the database key; add tests for both, and for re-saving a removed language.
6. **Tenant isolation and access:** keep platform-only; add tests that a clinic-scope user and an unprivileged platform user are denied both routes, and that saving for one clinic never touches another clinic's rows.
7. **Screen:** keep the dialog inside the parent Clinics page; add a frontend test for the dialog in English, Dari and Pashto (right to left). No new translation keys expected.
8. **N/A (needs your confirmation):** 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (the rows are edited inside the parent clinic dialog; the clinics list already searches and sorts by localized name, tested) and 21 Exports (the sheet asks for none). 19 Delete / restore is **not** N/A: removal is soft, and re-saving the language restores it (to be tested).
9. SQLite is the test target; PostgreSQL is not run.

**Alternative:** add a standalone read-only "Clinic translations" list page with search by language and name (then 11 to 15 apply instead of N/A).

## Step 2 approval recorded on 2 January 2027

The owner replied **"Approve as recommended"**: the columns as they are and all 9 decisions are approved (model docs and factory; audit before and after for name and description; fallback, duplicate-language, removal and restore tests; isolation tests; dialog test in English, Dari and Pashto; 11 to 15 and 21 N/A, ticked at close; 19 stays applicable; SQLite only). 01 and 02 are accepted. Step 3 has not started.

## Step 3 evidence | 2 January 2027 (03 Migration, 04 Model, 05 DB integrity)

**03 Migration.** No migration was added or changed: the approved design keeps the table as it is (PK `(clinic_id, locale_code)`, restrictive foreign keys to `clinics` and `locales`, name 1 to 160 and description up to 4000 checks, `locale_code` index, identity trigger, soft removal column). Because nothing in `database/migrations` changed, no development database copy was migrated for this step. The real database was not touched.

**04 Model.** `app/Models/Clinics/ClinicTranslation.php`: property docblock (clinic, language, name, description, removal time), `HasFactory` with the factory generic, typed `locale` relation. No fillable or guarded list was added: the service writes through the query builder and the factory fixtures run unguarded. New `database/factories/Clinics/ClinicTranslationFactory.php`: a synthetic name, no description; `forClinic(clinicId, localeCode)` and `removed()` for a soft-removed row.

**05 DB integrity.** New `tests/Feature/ClinicTranslationSchemaTest.php` (5 tests, on in-memory SQLite):
- factory rows are keyed by clinic and language, removed rows are hidden from the model, and the language relation resolves;
- the key columns in order, the `locale_code` index, the identity trigger and the removal column are present;
- a second row for the same clinic and language is refused, **also when the first row is soft-removed** (so a removed language is restored by updating its row, never by adding one), while the same language for another clinic is accepted;
- the database refuses an unknown clinic, an unknown language, a blank (spaces) name, a 161 character name and a 4001 character description, and accepts 160 and 4000;
- a clinic or language cannot be deleted while a translation uses it.

**Results.** `ClinicTranslationSchemaTest` + `ClinicTranslationTest` + `ClinicTest`: 22 tests pass, 328 assertions. Pint passes and PHPStan reports no errors on the three files.

**Finding (not changed).** The database name check trims spaces only, so a name made only of a tab or other whitespace passes the database (found while writing the test). The application layer stops it (the request normalizes the text and requires it), so no wrong data can come in through the screen. Closing it at the database would need a migration, which the approved design excludes; it is left as is and listed for your decision.

**Not done.** PostgreSQL not run (the table's SQL has no PostgreSQL-only part beyond the existing trigger branch); the development database was not migrated (no migration changed).

## Step 3 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 3"**: 03 Migration (no migration needed), 04 Model and 05 DB integrity are accepted on the evidence above. The whitespace-only name finding stays as it is (no database change, the screen already stops it). Step 4 has not started.

## Step 4 evidence | 2 January 2027 (06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP)

**Changed.** `app/Services/Clinics/ClinicTranslations.php` only: created, updated and removed events now record before and after values of the display name and the public description (signed, in the same transaction as the write, so a failed detail undoes the change). Created shows nothing to the new texts; removed shows the last texts to nothing. Saving the same texts again, and removing an already removed language, write nothing. Array-shape doc added for the saved data. The request, controller, routes, permissions and the database are unchanged.

**New tests.** `tests/Feature/ClinicTranslationAuditTest.php` (7 tests, 103 assertions):
- **09 Audit:** values for create, update (name only, description cleared), no event for identical saves, removed shows the last texts, remove twice records one event; every event and detail verifies its signature, with entity `50:fa-AF` and the actor; a failed detail leaves no row and no event.
- **07 Service / duplicate language:** two saves of a language leave one row; after removal the same row is restored by the next save (one row, removal mark cleared, a new created event).
- **Fallback:** interface language, then the clinic's default language, then the clinic name, skipping removed rows and disabled languages.
- **08 Authorization / tenant isolation:** saving or removing for clinic 50 never touches clinic 51's rows or events; an unknown clinic is 404; a clinic-scope user and a platform user without the permission get 403 on both routes with nothing written; a closed clinic refuses both changes with a status error.
- **06 Validation:** empty and blank names, 161 characters, 4001 characters in the description, an unsafe (direction-control) character, and `clinic_id` or `locale_code` in the body are refused; an unknown language in the path is 404; nothing is written.
- **10 HTTP:** the two routes (`PUT` and `DELETE`) and the 302, 403, 404, 422 answers above; no other route exists for this table.

**Results.** `ClinicTranslationAuditTest`, `ClinicTranslationSchemaTest`, `ClinicTranslationTest`, `ClinicTest`, `AuditLogTest`, `ClinicAccessAcceptanceTest`: 44 tests pass, 617 assertions (the audit test has since dropped to 103 assertions in a tidy-up, 7 tests still pass). Pint passes. PHPStan reports no errors on the service and the audit test.

**N/A proposed, for Step 7.** 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination: the rows are edited inside the parent Clinics dialog, and the clinics list that shows the localized name already searches, sorts, filters and pages (tested in `ClinicTranslationTest`).

**Not done.** PostgreSQL not run; no browser check (Step 5 and 6).

## Step 4 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 4"**: 06 Validation, 07 Service, 08 Authorization, 09 Audit and 10 HTTP are accepted on the evidence above. 11 to 15 stay unticked (proposed N/A, decided at Step 7). Step 5 has not started.

## Step 5 evidence | 2 January 2027 (16 React UI, 20 Localization)

**Screen.** The Translations dialog on the Clinics page (`resources/js/components/clinics/clinic-translation-dialog.tsx`) is unchanged: language picker (enabled languages, plus a disabled language only while the clinic still has a row in it), display name (160), public description (4000), server errors shown under the fields, Save, and Remove after a confirmation. A disabled language's fields and Save are locked; only Remove works. Text fields follow the text's own direction (`dir="auto"`); the dialog follows the interface direction. No new translation key was needed, so no language file changed.

**New test.** `tests/frontend/clinic-translation-dialog.test.tsx` (7 tests, happy-dom, real dialog mounted and clicked):
- opens on the first language with its saved texts, the language list as `native name (code)`, the clinic name, and a Remove button;
- Save goes to `/platform/tenants/clinics/50/translations/fa-AF` and closes on success;
- Remove asks first and deletes only after yes, to the same address;
- switching to a language with no row loads empty fields and hides Remove;
- a disabled language cannot be saved (Save and the fields disabled, no request) but can be removed;
- **Dari and Pashto**: every label the dialog uses (title, language, display name, public description, Remove, Save, and the remove question) exists in the real `lang/fa-AF.json` and `lang/ps-AF.json`, is shown, and the dialog is right to left.

**Results.** New test 7 pass; full frontend suite 167 files, 942 tests pass; `tsc --noEmit` reports nothing; Prettier and Oxlint clean on the new file; `ClinicFormLabelsTest` passes (1 test, 16 assertions).

**Not done.** No browser check by me (that is 23 Acceptance tests, for you); the Dari and Pashto strings are machine drafted (older strings, not changed here); no layout check at 360 pixels.

## Step 5 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 5"**: 16 React UI and 20 Localization are accepted on the evidence above, with no browser check, no 360 pixel layout check and the Dari and Pashto strings still machine drafted. Step 6 has not started.

## Step 6 evidence | 2 January 2027 (17 Create, 18 Update, 19 Delete / restore, 22 Automated tests)

- **Table 28 backend tests, re-run now:** `ClinicTranslationAuditTest` (7), `ClinicTranslationSchemaTest` (5) and `ClinicTranslationTest` (4): 16 pass, 212 assertions.
  - **Create:** a first save of a language adds one row and one audited `created` event with the new texts (audit test, existing test).
  - **Update:** a second save edits the same row and records only the changed texts; identical saves write nothing.
  - **Delete / restore:** removal is soft and audited with the last texts; removing twice records one event; saving the language again restores the same row (no second row) with a new `created` event. 19 stays applicable and is evidenced by these tests.
- **Frontend:** `clinic-translation-dialog.test.tsx` 7 pass now; the full suite passed at Step 5 (167 files, 942 tests) and no frontend file changed since. `tsc --noEmit` reports nothing.
- **Copy of the development database:** every pending migration ran clean on a scratch copy (now deleted); the 6 seeded translations are there, none removed, foreign key check empty. The real database was not written by this work (file time 14:13, changed by something else as on the earlier check; I did not inspect why).
- **Full PHP suite:** started in the background on a folder with no file changed in the previous 3 minutes; **still running, result not yet in.** It will be appended to this note when it ends.
- **Not covered:** the browser check (23 Acceptance tests, yours), PostgreSQL, 360 pixel layout.

## Step 6 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 6"**: 17 Create, 18 Update, 19 Delete / restore and 22 Automated tests are accepted on the evidence above. **23 Acceptance tests stays open** (browser check). The full PHP suite was still running when the owner accepted; its result will be appended here. Step 7 has not started.

## Step 7 close-out check | 2 January 2027

**Files this table changed:** `app/Models/Clinics/ClinicTranslation.php` (docs, factory hook, typed relation), `app/Services/Clinics/ClinicTranslations.php` (audit before and after values), `database/factories/Clinics/ClinicTranslationFactory.php` (new); tests `tests/Feature/ClinicTranslationAuditTest.php` (7) and `ClinicTranslationSchemaTest.php` (5) and `tests/frontend/clinic-translation-dialog.test.tsx` (7), all new; this note. No migration, route, permission, request, controller, screen or language file change. Nothing committed.

**What each sheet requirement rests on:** edited inside the parent form: the Translations dialog on the Clinics page, tested; PK with the clinic and language, one row per clinic and language: `ClinicTranslationSchemaTest`; duplicate language rejected: database key (also for a removed row) and the one-row save, tested; fallback to the default language: `ClinicTranslationTest` and the fallback test in `ClinicTranslationAuditTest`; valid create and update succeed and are audited: `ClinicTranslationAuditTest`; another clinic cannot read or change rows: the isolation and access tests.

**Still open, not ticked:**
- **11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination:** proposed N/A. The rows are edited inside the parent Clinics dialog; the clinics list that shows the localized name already has search, sorting, filters and paging (tested in `ClinicTranslationTest`), and a separate list was not chosen at Step 2.
- **21 Exports:** proposed N/A. The sheet asks for no export and none exists for these rows.
- **Together these need your "Confirm N/A and accept".**
- **23 Acceptance tests:** needs your browser check of the Translations dialog (Clinics page, row action), or your written N/A with a reason.
- **Full PHP suite:** still running, result not yet in.
- **24 Close.**
- **Carried risks:** PostgreSQL not run; Dari and Pashto strings machine drafted; a whitespace-only (tab) name passes the database check but not the screen (no database change made).

## Step 7 acceptance recorded on 2 January 2027

The owner replied **"Confirm N/A and accept"**: **11 Listing, 12 Search, 13 Sorting, 14 Filtering and 15 Pagination are N/A** (the rows are edited inside the parent Clinics dialog; the clinics list already searches, sorts, filters and pages by the localized name, tested) and **21 Exports is N/A** (the sheet asks for none and none exists). Step 7 is accepted. **Open:** 23 Acceptance tests (browser check, or a written N/A), the full PHP suite result (still running), and 24 Close, which waits for "Approve and close".

## Acceptance 23 recorded on 2 January 2027

The owner said they would check the Translations dialog in a browser and then replied **"Accept 23"**: 23 Acceptance tests is accepted on the owner's own browser check (no findings were sent with it). The full PHP suite result is still pending; 24 Close waits for "Approve and close".

## Closed on 2 January 2027

The owner replied **"Approve and close"**: 24 Close is accepted and table 028 `clinic_translations` is closed (11 to 15 and 21 N/A). **Recorded at close:** the full PHP suite had not reported (still running); PostgreSQL not run; Dari and Pashto strings machine drafted; a whitespace-only (tab) name passes the database check but not the screen. Nothing was committed. Table 029 `clinic_branches` was not opened by this session.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing (N/A) | [x] 12 Search (N/A)
[x] 13 Sorting (N/A) | [x] 14 Filtering (N/A) | [x] 15 Pagination (N/A) | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Proposed N/A (pending your confirmation): 11, 12, 13, 14, 15 and 21.

## Full PHP suite result (appended 2 January 2027, after close)

The full PHP suite started at Step 6 has finished: **2581 tests, 2560 passed, 6 skipped, 15 failed** (about 37 minutes). None of the 15 is in a clinic translation test: 10 are payroll, payroll payment and doctor commission tests ("The payment could not be saved") and 5 are stock transfer tests (not a valid page, a 500). The run covered a moving folder: other sessions were editing payroll payment and stock files while it ran, and this session added table 29 files during it. **All 42 tests in those four files pass when run again now** (`DoctorCommissionEntryTest`, `PayrollPaymentTest`, `PayrollTest`, `StockTransferTest`), so the failures came from files changed mid-run. Nothing was changed in this table as a result. A clean run on a quiet folder has not been done since.

## Correction (2 January 2027): formatter check

The notes above say "Prettier clean" for the screen files and frontend tests of this table. The project formats with `vp fmt` (Oxfmt, single quotes, see `vite.config.ts`), not plain Prettier, and plain Prettier accepted files that `vp fmt --check` does not. While working on table 029 I found this, ran `vp fmt --write` on the table 026, 027 and 028 frontend files I had changed or added (`clinic-settings-index.test.tsx`, `clinic-settings/index.tsx`, `clinic-legal-entities.test.tsx`, `clinic-legal-entities/index.tsx`, `clinic-translation-dialog.test.tsx`; formatting only, and the changed lines in files that were clean at HEAD are now back to their real changes). `vp fmt --check` now passes on all of them and their tests still pass.
