# 070 diagnosis_codes | Step 1 inspection | 17 December 2026

Sheet: R1.6, S04 Examinations, findings & diagnoses, size S, **mutable** lifecycle (soft delete, with dependency, retention and protected-code checks). Needs nothing. Used later by `diagnoses.diagnosis_code` (a column of a later table). Next table after this one: 71 tooth_status_codes. The owner gave no extra instruction this time, but the sheet itself says "seed data" and "check code-set licence".

**Status of earlier tables:** 069 finding_codes is closed. **067 is still open at checkpoint 24** (its PostgreSQL waiver is unconfirmed), and the 101 old-path test failures from another session's migration-folder reorganisation are untouched. Nothing here changes either.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `diagnosis_codes`, and no `diagnoses` table or `diagnosis_code` column. The only matches for "diagnosis" are my own 069 note and unrelated words (a branch "diagnose" console command, clinic licence code). **The shape is identical to 069 finding_codes** (code, English name, active flag, global catalog), so I propose to reuse that closed pattern one-for-one: same migration style, model, factory, policy, request, catalog service, controller, page and tests.

**Legacy app (`D:\dental\dentalMIS`).** No table, migration, model, route or page for diagnoses or any code set (searched for diagnosis, ICD-10, SNOMED in app, database, routes, resources and config). Only permission-inventory documents appear for the clinical roadmap (`clinical.diagnoses.manage`). Nothing to carry over.

**Dependencies.** None.

**Code-set licence (the sheet asks us to check).** Nothing in the repository says which diagnosis code set the clinic will use, so I cannot confirm any licence from the project. What I found:
- No ICD, SNOMED CT or other published code set, code or name is in the code base, the legacy app or the seed data. I will not add any in this table.
- Published sets (for example ICD-10 or ICD-11 from WHO, SNOMED CT) come with their own licence or terms of use, and some need a national or paid licence; I have not checked which terms apply to a clinic in Afghanistan, so that stays an owner decision, not something I assume.
- So the table is built as a code catalog that holds whatever codes the platform adds. The three seeded codes are **our own plain names**, not copied from a licensed set. Before anyone imports or types in a published set, the owner confirms its licence and I record the answer.

**Points where the sheet needs a decision.**
1. **No `id` and no timestamps in the sheet.** The sheet lists only `code`, `english_name`, `is_active`; soft delete, routes and audit need `id`, `deleted_at`, `created_at`, `updated_at` (same as 069).
2. **Code characters.** Diagnosis code sets usually contain a dot (for example K02.1). The 069 rule (capital letters, digits, underscore) would refuse that. I recommend also allowing a dot inside the code, never at the start or end.
3. **Clinical review.** Diagnosis names are clinical terminology, so the same review rule applies as for 069.
4. **Translations.** The sheet has `english_name` only; screens still work in Dari and Pashto (same as 069).
5. **Seed data.** The sheet asks for seed data but not which rows (see question 1).

## Proposal (the 3 sheet columns plus `id` and standard fields; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key (added) |
| `code` | VARCHAR(40) | required, unique among all rows including archived, capital letters, digits, underscore and an inner dot; fixed after creation; later tables store this code |
| `english_name` | VARCHAR(160) | required, trimmed, 1 to 160 characters, no control characters |
| `is_active` | BOOLEAN | required, new rows start inactive |
| `created_at`, `updated_at`, `deleted_at` | DATETIME | standard (added) |

Constraints and triggers as 069: unique code; checks for the code pattern, name bounds and boolean; archived rows must be inactive and protected codes cannot be archived; id and code never change; no hard delete; no insert that replaces an existing id or code; an archived row cannot be made active. Runs on in-memory SQLite and refuses other drivers.

## Decisions I recommend (A to L)

- **A. Columns:** as above.
- **B. Scope:** one global catalog (no clinic column) managed by the platform; clinics read the reviewed, active entries at their branch only.
- **C. Permissions** (default deny): `platform.diagnosis_codes.view` (Low), `.create`, `.update`, `.delete` (archive), `.restore` (High); `clinic.diagnosis_codes.view` (Low, branch-scoped, active reviewed entries only).
- **D. Service and audit:** `DiagnosisCodeCatalog`, one transaction per action and one signed event each: `diagnosis_code.created|updated|archived|restored` (code, name, flag only).
- **E. Clinical review rule:** active, or renamed, only when the exact code and name pair is listed in a new `config/diagnosis-codes.php` (empty at first). Seeded rows are therefore **inactive candidates**.
- **F. Protected and archive rules:** the seeded codes are protected; other codes archive only when inactive and not used by `diagnoses.diagnosis_code` (guard checks the table when it exists and fails closed on an unexpected shape); restore returns the code inactive.
- **G. Translations:** not built now (same as 069); page text is localized, names stay English.
- **H. Screens:** platform page `platform/master-data/diagnosis-codes` (Inertia `diagnosis-codes/index`) with the same list, search, status filter, sorting, paging, create and edit forms, Dari and Pashto strings, right to left, and validation, empty, loading and access-denied states; a sidebar link; and the read-only branch JSON list `clinics/{clinic}/branches/{branch}/diagnosis-codes`.
- **I. Seeder:** `DiagnosisCodeSeeder` with three own-named candidates, idempotent including archived rows, signed console audit per insert, rolls back if audit fails, wired into the demo data seeder like 069.
- **J. Placement:** migration in `database/migrations/findings/` (the folder I created for 069, which covers examinations, findings and diagnoses).
- **K. PostgreSQL:** not built; waiver asked at close.
- **L. Licence:** no published code set is bundled; the owner confirms any set's licence before it is entered (see above).

**Proposed seed entries** (my suggestion, plain clinical terms, not taken from a published code set): `DENTAL_CARIES` "Dental caries", `PULPITIS` "Pulpitis", `GINGIVITIS` "Gingivitis".

## Open questions for you
1. Seed data: are these **three entries** right (or which ones, or how many)? They would start inactive.
2. Approve adding `id`, `created_at`, `updated_at`, `deleted_at` to the three sheet columns? (A)
3. Approve a global platform-managed catalog with a read-only branch view, and the same permission set as 069? (B, C)
4. Approve allowing a dot inside the code (for example K02.1)? (item 2)
5. Approve the same clinical review rule, so seeded entries stay inactive until reviewed? (E)
6. Licence: do you already know which code set the clinic will use? If yes, tell me its name and I will record it; either way nothing from a published set is added until you confirm its licence. (L)
7. Approve no translations table for now, and the folder `database/migrations/findings/`? (G, J)

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to L and questions 1 to 7 are approved as written, including the three own-named seed entries (`DENTAL_CARIES`, `PULPITIS`, `GINGIVITIS`, inactive), a dot inside the code, the 069 permission set and review rule, no translations table, the folder `database/migrations/findings/`, and no published code set bundled until a licence is confirmed. PostgreSQL (K) is confirmed at close. 067 remains open at checkpoint 24.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 Migration, 04 Model and 05 DB integrity.

## Step 3 evidence | 17 December 2026

Built (additive; the 069 files are unchanged, and the only shared file touched is the demo seeder list):
- [Migration](../../database/migrations/findings/2026_12_17_150000_create_diagnosis_codes_table.php): `id`, `code` (unique including archived rows; capital letters, digits, underscore and an inner dot such as K02.1; 1 to 40; no leading, trailing or double dot; no control characters), `english_name` (trimmed, 1 to 160, no control characters), `is_active` (integer 0 or 1, default off), `created_at`, `updated_at`, `deleted_at`. An archived row must be inactive and cannot be one of the three protected codes. Triggers: id and code never change; an archived row cannot be made active; no hard delete; no insert that replaces an existing id or code. Refuses PostgreSQL; `down()` refuses when rows exist.
- [Model](../../app/Models/DiagnosisCodes/DiagnosisCode.php) (soft delete, `PROTECTED_CODES`, boolean cast), [factory](../../database/factories/DiagnosisCodes/DiagnosisCodeFactory.php) (synthetic `TEST_...` codes, inactive), [config/diagnosis-codes.php](../../config/diagnosis-codes.php) with an empty `reviewed_labels` list.
- [DiagnosisCodeSeeder](../../database/seeders/DiagnosisCodes/DiagnosisCodeSeeder.php): `DENTAL_CARIES` "Dental caries", `PULPITIS` "Pulpitis", `GINGIVITIS` "Gingivitis", all **inactive**, own plain names (no published code set, no licence needed), idempotent including archived rows, never overwrites, signed console audit per insert, rolls back if audit fails; also listed in `DemoDataSeeder`.

Evidence:
- [DiagnosisCodeSchemaTest](../../tests/Feature/DiagnosisCodeSchemaTest.php): 7 tests pass (with the 069 schema tests: 14 tests, 159 assertions): replay, columns, defaults, factory and the populated-rollback refusal; 20 invalid inserts rejected (bad case, space, hyphen, comma, empty, too long, control character, non-ASCII, leading, trailing and double dots, bad names, bad flags) and valid ones accepted including `K02.1` and `A.B.C`; a code stays unique when archived and never changes; no hard delete or id replacement; archived rows inactive and protected codes cannot be archived; seeder gives three inactive rows once with three signed audit rows; never overwrites an edited row; audit failure rolls the batch back; seeder is in the demo list. PHPStan and Pint pass.
- Seeder run on a **copy** of the development database (migrations through 070 applied to the copy only): the three codes, all inactive, 3 audit rows after two runs; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 070, the permission sync and the seeders are still pending there).
- Not yet built: validation, permissions, policy, service, routes, screen (Steps 4 and 5).
- Note: Pint re-ordered an import in the shared `DemoDataSeeder.php`.

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 15 (validation, service, authorization, audit, HTTP, listing, search, sorting, filtering, pagination).

## Step 4 evidence | 17 December 2026

Built (no screen yet, that is Step 5); same design as the closed 069, with the dot rule:
- **Permissions** in `Permission.php` and `config/permissions.php`: `platform.diagnosis_codes.view` (Low), `.create`, `.update`, `.delete`, `.restore` (High), and `clinic.diagnosis_codes.view` (Low, branch). Default deny; granted only through roles.
- [DiagnosisCodePolicy](../../app/Policies/DiagnosisCodes/DiagnosisCodePolicy.php): every action also needs view.
- [DiagnosisCodeRequest](../../app/Http/Requests/DiagnosisCodes/DiagnosisCodeRequest.php): code trimmed, upper-cased, 1 to 40 of A-Z 0-9 _ with inner dots only (`K02.1` accepted; `.K02`, `K02.`, `K02..1`, spaces refused), unique among all rows including archived; name safe-text, trimmed, 1 to 160; `is_active` required; `id`, `deleted_at` and (on update) `code` refused.
- [DiagnosisCodeCatalog](../../app/Services/DiagnosisCodes/DiagnosisCodeCatalog.php): authorize, one transaction, locked row, the clinical review rule (active or renamed only when the exact code and name pair is in `config/diagnosis-codes.php`), no event when nothing changed, archive only for inactive, unprotected codes not used by the later `diagnoses.diagnosis_code` column (fails closed on an odd table shape), restore returns the code inactive. One signed audit event each: `diagnosis_code.created|updated|archived|restored`; a new row records code, name and flag; an audit failure rolls the change back.
- [DiagnosisCodeController](../../app/Http/Controllers/Platform/DiagnosisCodes/DiagnosisCodeController.php) and [routes/diagnosis-codes.php](../../routes/diagnosis-codes.php) (registered in `bootstrap/app.php`, forbidden-page lists extended): 5 platform routes (list, create, update, archive, restore) and one read-only branch route `clinics/{clinic}/branches/{branch}/diagnosis-codes` (reviewed, active codes only, no flags, `no-store`). The list supports search (code or name, wildcards escaped), status filter (all, active, inactive, pending review, archived), sorting, paging with allowed values only.
- Shared flag `can.viewDiagnosisCodes` added (HandleInertiaRequests and `global.d.ts`) for the Step 5 sidebar link.

Evidence:
- [DiagnosisCodeAccessTest](../../tests/Feature/DiagnosisCodeAccessTest.php): 9 tests; with the schema tests and the 069 tests, **34 tests, 764 assertions pass**. They cover default deny and each permission alone, create, update, archive and restore with audit values and signatures, the review rule, duplicates, bad inputs including the dot cases, forbidden fields, the archive guard (in use, odd shape, protected seeded codes), the list filters, sorting, paging and flags, the branch list (reviewed and active only, label change withdraws a code, read-only, other clinic, no grant, platform user refused), audit-failure rollback and the permission sensitivities.
- `route:list` shows the 6 routes. PHPStan passes on the new app files; Pint applied.
- Related run (permission, role, Inertia, sidebar, shared, hardening and administrator tests): 235 tests, 233 pass; the 2 failures are the known old-path migration `require`s (CustomPermissionTest, PermissionCatalogGuardMigrationTest) from the other session's reorganisation.
- Notes: Pint also normalised formatting in the shared `Permission.php`, `AppServiceProvider.php` and `bootstrap/app.php` (spacing, import order). The browser page test and the Dari and Pashto check come with the screen in Step 5; the platform page itself renders `diagnosis-codes/index`, which Step 5 creates (the JSON list works now).

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 16 React UI, 17 Create, 18 Update, 19 Delete / restore and 20 Localization (Dari and Pashto strings remain machine-drafted and need native review).

## Step 5 evidence | 17 December 2026

Built (same screen design as the closed 069):
- [Page](../../resources/js/pages/diagnosis-codes/index.tsx) at `/platform/master-data/diagnosis-codes` (Inertia component `diagnosis-codes/index`): list with the code and English name always left to right inside a right-to-left page, status text (Active, Inactive, Pending clinical review, Archived, Protected code), search by code or name, status filter (all unarchived, active, inactive, pending clinical review, archived), sort (code, name, status) and order, rows per page, paging with Previous/Next and "Page x of y", Reset. Create form (code typed once, upper-cased, hint "Letters, digits, underscores and dots (for example K02.1). It cannot be changed later.") and edit form (code read-only and never sent). Activate only for reviewed labels, Deactivate for active ones, Archive only for inactive unprotected codes with a confirmation, Restore for archived ones. Actions the user may not do are hidden; a read-only note shows when nothing can be changed.
- States: validation errors next to the fields, empty ("No diagnosis codes found."), loading (status text and `aria-busy`), access denied (403 message; direct visits get the shared forbidden page), server errors above the list.
- Sidebar link "Diagnosis codes" in the Clinical group for `can.viewDiagnosisCodes`.
- Localization: 10 new Dari and Pashto strings (machine-drafted, native review needed) added to `lang/fa-AF.json` and `lang/ps-AF.json` (the files round-trip unchanged apart from the new keys); the other texts reuse the 069 strings. A PHP test checks that every text the page, request and service use has a Dari and a Pashto string.

Evidence:
- [Frontend test](../../tests/frontend/diagnosis-codes.test.tsx): 8 tests pass (right-to-left layout with left-to-right codes; buttons per state and the exact requests; declined confirmation sends nothing; read-only and restore-only users; create form with a code input and edit form without it, code not sent; server validation errors shown; search, paging and reset requests; empty, loading and access-denied states).
- PHP page tests added to `DiagnosisCodeAccessTest`: shared forbidden page for a user without access; component, filters, abilities, flags and `can.viewDiagnosisCodes` for a viewer and for a full manager; the Dari and Pashto string check. Diagnosis and finding code PHP tests together: **36 tests, 919 assertions pass**.
- Whole frontend suite: 73 files, 305 tests pass. `tsc --noEmit` clean. `npm run build` succeeded (run before the page tests). PHPStan and Pint pass on my PHP files; Prettier applied to the page, test and sidebar.
- Not done here: a live browser walk-through on the development database (it still lacks migrations 062 to 070, the permission sync and the seeders; needs your backup-and-word step).

## Step 6 owner acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 21 Exports is **N/A** (the sheet lists no export; reference data, not patient data), and checkpoints 22 Automated tests and 23 Acceptance tests are accepted.

## Step 6 evidence | 17 December 2026

**Full runs**
- Full PHP suite: **1380 tests, 1279 pass, 101 fail, 0 other**. All 101 are the old-path `require database_path('migrations/<file>.php')` errors ("Failed to open stream") caused by another session's migration-folder reorganisation (the same 101 as in the 069 run; mine in 065 and 066 included). No failure comes from 070, and the 069 tests still pass. The old-path tests are untouched and still await your decision.
- Full frontend suite: 73 files, 305 tests pass. `tsc --noEmit` clean. `npm run build` succeeded.
- 070 tests alone: 18 PHP tests (7 schema, 11 access and page), plus 8 frontend tests, all pass (with the 069 tests: 36 PHP tests, 919 assertions). PHPStan and Pint clean on my files.

**Sheet test mapped to evidence** ("valid create and update succeeds and is audited")
- Create: `test_lifecycle_is_audited_and_the_clinical_review_rule_guards_activation_and_renaming` creates a code through the HTTP route, checks one `diagnosis_code.created` event with the actor, entity id, a valid signature and the recorded code, name and flag; a duplicate adds nothing.
- Update: the same test updates the reviewed label and activates it, checks one `diagnosis_code.updated` event with the changed name and flag values, and that repeating the same values writes no event; archive and restore each write one event.
- Access, validation (including `K02.1` and the bad dot cases), listing, branch list and screen: the other tests listed in Steps 3 to 5.

**Code-set licence (sheet item in step 4):** no published code set is bundled; the three seeded codes are our own plain names. Nothing from ICD, SNOMED or any other set is entered until the owner confirms that set's licence.

**Checkpoint 21 Exports: proposed N/A.** Reason: the sheet lists no export for diagnosis codes (the screen is list, form, search and pagination only), and the catalog is reference data, not patient data. Needs your "Confirm N/A".

**Checkpoint 22 Automated tests** and **23 Acceptance tests**: evidence above; both wait for your acceptance.

## Step 7 close recorded on 17 December 2026

The owner replied **"Approve and close"**. **070 diagnosis_codes is closed.** The PostgreSQL waiver is recorded as the owner's decision: the table, triggers and seeder run on SQLite only and the migration refuses other databases. Checkpoint 21 Exports is N/A as confirmed. Dari and Pashto strings remain machine-drafted and need native review. The three seeded codes stay inactive until a clinician lists their reviewed labels in `config/diagnosis-codes.php`. No published code set (ICD, SNOMED) is bundled; its licence must be confirmed by the owner before any import. The development database still lacks migrations 062 to 070, the permission sync and the seeders (needs a backup and the owner's word). Next table: 71 tooth_status_codes (not opened). 067 remains open at checkpoint 24; the 101 old-path test failures remain untouched.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Step 2 approved. Step 3 accepted (03 to 05). Step 4 accepted (06 to 15). Step 5 accepted (16 to 20). Step 6 accepted (21 N/A, 22, 23). CLOSED. 067 remains open at checkpoint 24.
