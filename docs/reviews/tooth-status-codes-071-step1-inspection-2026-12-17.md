# 071 tooth_status_codes | Step 1 inspection | 17 December 2026

Sheet: R1.6, S04 Examinations, findings & diagnoses, size S, **mutable** lifecycle (soft delete, with dependency, retention and protected-code checks). Needs nothing. Used later by `patient_tooth_events.tooth_status_code` (a column of a later table). Next table after this one: 72 examinations. The owner added: "with seeder".

**Status of earlier tables:** 064 to 070 are closed (067 closed this session on the owner's "Close 067", its PostgreSQL waiver recorded as for the others). 060 and 062 stay open on their PostgreSQL blocker. The 101 old-path test failures from another session's migration-folder reorganisation are untouched.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `tooth_status_codes`, and no `patient_tooth_events` table or `tooth_status_code` column. The only mention is my own 070 note. **The shape is identical to 069 finding_codes and 070 diagnosis_codes** (code, English name, active flag, global catalog), so I propose to reuse that closed pattern one-for-one.

**Legacy app (`D:\dental\dentalMIS`).** No table, migration, model, route or page for tooth status, tooth condition or an odontogram (searched app, database, routes, resources and config). Nothing to carry over.

**Dependencies.** None.

**Points where the sheet needs a decision.**
1. **No `id` and no timestamps in the sheet** (same as 069 and 070): soft delete, routes and audit need `id`, `created_at`, `updated_at`, `deleted_at`.
2. **Code characters.** There is no external code set for tooth status, so I recommend the 069 rule (capital letters, digits, underscore), without the dot that 070 added for ICD-style codes.
3. **Clinical review.** Status names are clinical terms, so the same review rule applies: a label is active only after review.
4. **Translations.** The sheet has `english_name` only; the screen still works in Dari and Pashto (same as 069 and 070).
5. **Seed data.** You asked for a seeder; the sheet gives no rows (see question 1).

## Proposal (the 3 sheet columns plus `id` and standard fields; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key (added) |
| `code` | VARCHAR(40) | required, unique among all rows including archived, capital letters, digits and underscore, fixed after creation; later tables store this code |
| `english_name` | VARCHAR(160) | required, trimmed, 1 to 160 characters, no control characters |
| `is_active` | BOOLEAN | required, new rows start inactive |
| `created_at`, `updated_at`, `deleted_at` | DATETIME | standard (added) |

Constraints and triggers as 069: unique code; checks for the code pattern, name bounds and boolean; archived rows must be inactive and protected codes cannot be archived; id and code never change; no hard delete; no insert that replaces an existing id or code; an archived row cannot be made active. Runs on in-memory SQLite and refuses other drivers.

## Decisions I recommend (A to L)

- **A. Columns:** as above.
- **B. Scope:** one global catalog (no clinic column) managed by the platform; clinics read the reviewed, active entries at their branch only.
- **C. Permissions** (default deny): `platform.tooth_status_codes.view` (Low), `.create`, `.update`, `.delete` (archive), `.restore` (High); `clinic.tooth_status_codes.view` (Low, branch-scoped, active reviewed entries only).
- **D. Service and audit:** `ToothStatusCodeCatalog`, one transaction per action and one signed event each: `tooth_status_code.created|updated|archived|restored` (code, name, flag only).
- **E. Clinical review rule:** active, or renamed, only when the exact code and name pair is listed in a new `config/tooth-status-codes.php` (empty at first). Seeded rows are therefore **inactive candidates**.
- **F. Protected and archive rules:** the seeded codes are protected; other codes archive only when inactive and not used by `patient_tooth_events.tooth_status_code` (guard checks the table when it exists and fails closed on an unexpected shape); restore returns the code inactive.
- **G. Translations:** not built now; page text is localized, names stay English.
- **H. Screens:** platform page `platform/master-data/tooth-status-codes` (Inertia `tooth-status-codes/index`) with the same list, search, status filter, sorting, paging, create and edit forms, Dari and Pashto strings, right to left, and validation, empty, loading and access-denied states; a sidebar link; and the read-only branch JSON list `clinics/{clinic}/branches/{branch}/tooth-status-codes`.
- **I. Seeder:** `ToothStatusCodeSeeder` with three own-named candidates, idempotent including archived rows, signed console audit per insert, rolls back if audit fails, wired into the demo data seeder like 069 and 070.
- **J. Placement:** migration in `database/migrations/findings/` (the S04 folder used for 069 and 070).
- **K. PostgreSQL:** not built; waiver asked at close.
- **L. Used later:** `patient_tooth_events.tooth_status_code` will reference this code; no foreign key now because that table does not exist.

**Proposed seed entries** (my suggestion, plain terms, to be reviewed): `PRESENT` "Present", `MISSING` "Missing", `IMPACTED` "Impacted".

## Open questions for you
1. Seed data: are these **three entries** right (or which ones, or how many)? They would start inactive.
2. Approve adding `id`, `created_at`, `updated_at`, `deleted_at` to the three sheet columns? (A)
3. Approve a global platform-managed catalog with a read-only branch view, and the same permission set as 069 and 070? (B, C)
4. Approve the 069 code rule (no dot) for this table? (item 2)
5. Approve the same clinical review rule, so seeded entries stay inactive until reviewed? (E)
6. Approve no translations table for now, and the folder `database/migrations/findings/`? (G, J)

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to L and questions 1 to 6 are approved as written, including the three seed entries (`PRESENT`, `MISSING`, `IMPACTED`, inactive), the 069 code rule (no dot), the 069 and 070 permission set and review rule, no translations table, and the folder `database/migrations/findings/`. PostgreSQL (K) is confirmed at close.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 Migration, 04 Model and 05 DB integrity.

## Step 3 evidence | 17 December 2026

Built (additive; the 069 and 070 files are unchanged, and the only shared file touched is the demo seeder list):
- [Migration](../../database/migrations/findings/2026_12_17_160000_create_tooth_status_codes_table.php): `id`, `code` (unique including archived rows; capital letters, digits and underscore; 1 to 40; no control characters), `english_name` (trimmed, 1 to 160, no control characters), `is_active` (integer 0 or 1, default off), `created_at`, `updated_at`, `deleted_at`. An archived row must be inactive and cannot be one of the three protected codes (`PRESENT`, `MISSING`, `IMPACTED`). Triggers: id and code never change; an archived row cannot be made active; no hard delete; no insert that replaces an existing id or code. Refuses PostgreSQL; `down()` refuses when rows exist.
- [Model](../../app/Models/ToothStatusCodes/ToothStatusCode.php) (soft delete, `PROTECTED_CODES`, boolean cast), [factory](../../database/factories/ToothStatusCodes/ToothStatusCodeFactory.php) (synthetic `TEST_...` codes, inactive), [config/tooth-status-codes.php](../../config/tooth-status-codes.php) with an empty `reviewed_labels` list.
- [ToothStatusCodeSeeder](../../database/seeders/ToothStatusCodes/ToothStatusCodeSeeder.php): `PRESENT` "Present", `MISSING` "Missing", `IMPACTED` "Impacted", all **inactive**, idempotent including archived rows, never overwrites, signed console audit per insert, rolls back if audit fails; also listed in `DemoDataSeeder`.

Evidence:
- [ToothStatusCodeSchemaTest](../../tests/Feature/ToothStatusCodeSchemaTest.php): 7 tests pass (with the 069 and 070 schema tests: 21 tests, 236 assertions): replay, columns, defaults, factory and the populated-rollback refusal; 15 invalid inserts rejected and valid boundary ones accepted (including a Dari name); a code stays unique when archived and never changes; no hard delete or id replacement; archived rows inactive and protected codes cannot be archived; seeder gives three inactive rows once with three signed audit rows; never overwrites an edited row; audit failure rolls the batch back; seeder is in the demo list. PHPStan and Pint pass.
- Seeder run on a **copy** of the development database (migrations through 071 applied to the copy only): `PRESENT`, `MISSING` and `IMPACTED`, all inactive, and 3 audit rows after two runs; the copy was deleted. The real `database/database.sqlite` is untouched (migrations 062 to 071, the permission sync and the seeders are still pending there).
- Not yet built: validation, permissions, policy, service, routes, screen (Steps 4 and 5).
- Note: Pint re-ordered an import in the shared `DemoDataSeeder.php`.

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 15 (validation, service, authorization, audit, HTTP, listing, search, sorting, filtering, pagination).

## Step 4 evidence | 17 December 2026

Built (no screen yet, that is Step 5); same design as the closed 069:
- **Permissions** in `Permission.php` and `config/permissions.php`: `platform.tooth_status_codes.view` (Low), `.create`, `.update`, `.delete`, `.restore` (High), and `clinic.tooth_status_codes.view` (Low, branch). Default deny; granted only through roles.
- [ToothStatusCodePolicy](../../app/Policies/ToothStatusCodes/ToothStatusCodePolicy.php): every action also needs view.
- [ToothStatusCodeRequest](../../app/Http/Requests/ToothStatusCodes/ToothStatusCodeRequest.php): code trimmed, upper-cased, 1 to 40 of A-Z 0-9 _, unique among all rows including archived; name safe-text, trimmed, 1 to 160; `is_active` required; `id`, `deleted_at` and (on update) `code` refused.
- [ToothStatusCodeCatalog](../../app/Services/ToothStatusCodes/ToothStatusCodeCatalog.php): authorize, one transaction, locked row, the clinical review rule (active or renamed only when the exact code and name pair is in `config/tooth-status-codes.php`), no event when nothing changed, archive only for inactive, unprotected codes not used by the later `patient_tooth_events.tooth_status_code` column (fails closed on an odd table shape), restore returns the code inactive. One signed audit event each: `tooth_status_code.created|updated|archived|restored`; a new row records code, name and flag; an audit failure rolls the change back.
- [ToothStatusCodeController](../../app/Http/Controllers/Platform/ToothStatusCodes/ToothStatusCodeController.php) and [routes/tooth-status-codes.php](../../routes/tooth-status-codes.php) (registered in `bootstrap/app.php`, forbidden-page lists extended): 5 platform routes (list, create, update, archive, restore) and one read-only branch route `clinics/{clinic}/branches/{branch}/tooth-status-codes` (reviewed, active codes only, no flags, `no-store`). The list supports search (code or name, wildcards escaped), status filter (all, active, inactive, pending review, archived), sorting, paging with allowed values only.
- Shared flag `can.viewToothStatusCodes` added (HandleInertiaRequests and `global.d.ts`) for the Step 5 sidebar link.

Evidence:
- [ToothStatusCodeAccessTest](../../tests/Feature/ToothStatusCodeAccessTest.php): 9 tests; with the schema tests and the 069 and 070 tests, **52 tests, 1217 assertions pass**. They cover default deny and each permission alone, create, update, archive and restore with audit values and signatures, the review rule, duplicates, bad inputs and forbidden fields, the archive guard (in use, odd shape, protected seeded codes), the list filters, sorting, paging and flags, the branch list (reviewed and active only, label change withdraws a code, read-only, other clinic, no grant, platform user refused), audit-failure rollback and the permission sensitivities.
- `route:list` shows the 6 routes. PHPStan passes on the new app files; Pint applied.
- Related run (permission, role, Inertia, sidebar, shared, hardening and administrator tests): 238 tests, 236 pass; the 2 failures are the known old-path migration `require`s (CustomPermissionTest, PermissionCatalogGuardMigrationTest).
- Notes: Pint also normalised formatting in the shared `AppServiceProvider.php` and in my new files. The browser page test and the Dari and Pashto check come with the screen in Step 5; the platform page renders `tooth-status-codes/index`, which Step 5 creates (the JSON list works now).

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 16 React UI, 17 Create, 18 Update, 19 Delete / restore and 20 Localization (Dari and Pashto strings remain machine-drafted and need native review).

## Step 5 evidence | 17 December 2026

Built (same screen design as the closed 069):
- [Page](../../resources/js/pages/tooth-status-codes/index.tsx) at `/platform/master-data/tooth-status-codes` (Inertia component `tooth-status-codes/index`): list with the code and English name always left to right inside a right-to-left page, status text (Active, Inactive, Pending clinical review, Archived, Protected code), search by code or name, status filter (all unarchived, active, inactive, pending clinical review, archived), sort (code, name, status) and order, rows per page, paging with Previous/Next and "Page x of y", Reset. Create form (code typed once, upper-cased, hint "Letters, digits and underscores. It cannot be changed later.") and edit form (code read-only and never sent). Activate only for reviewed labels, Deactivate for active ones, Archive only for inactive unprotected codes with a confirmation, Restore for archived ones. Actions the user may not do are hidden; a read-only note shows when nothing can be changed.
- States: validation errors next to the fields, empty ("No tooth status codes found."), loading (status text and `aria-busy`), access denied (403 message; direct visits get the shared forbidden page), server errors above the list.
- Sidebar link "Tooth status codes" in the Clinical group for `can.viewToothStatusCodes`.
- Localization: 9 new Dari and Pashto strings (machine-drafted, native review needed) added to `lang/fa-AF.json` and `lang/ps-AF.json` (the files round-trip unchanged apart from the new keys); the other texts reuse the 069 strings. A PHP test checks that every text the page, request and service use has a Dari and a Pashto string.

Evidence:
- [Frontend test](../../tests/frontend/tooth-status-codes.test.tsx): 8 tests pass (right-to-left layout with left-to-right codes; buttons per state and the exact requests; declined confirmation sends nothing; read-only and restore-only users; create form with a code input and edit form without it, code not sent; server validation errors shown; search, paging and reset requests; empty, loading and access-denied states).
- PHP page tests added to `ToothStatusCodeAccessTest`: shared forbidden page for a user without access; component, filters, abilities, flags and `can.viewToothStatusCodes` for a viewer and for a full manager; the Dari and Pashto string check. Tooth status, diagnosis and finding code PHP tests together: **54 tests, 1368 assertions pass**.
- Whole frontend suite: 74 files, 313 tests pass. `tsc --noEmit` clean. `npm run build` succeeded (run before the page tests). PHPStan and Pint pass on my PHP files; Prettier applied to the page, test and sidebar.
- Not done here: a live browser walk-through on the development database (it still lacks migrations 062 to 071, the permission sync and the seeders; needs your backup-and-word step).

## Step 6 owner acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 21 Exports is **N/A** (the sheet lists no export; reference data, not patient data), and checkpoints 22 Automated tests and 23 Acceptance tests are accepted.

## Step 6 evidence | 17 December 2026

**Full runs**
- Full PHP suite: **1398 tests, 1297 pass, 101 fail, 0 other**. All 101 are the old-path `require database_path('migrations/<file>.php')` errors ("Failed to open stream") caused by another session's migration-folder reorganisation (the same 101 as in the 069 and 070 runs; mine in 065 and 066 included). No failure comes from 071, and the 069 and 070 tests still pass. The old-path tests are untouched and still await your decision.
- Full frontend suite: 74 files, 313 tests pass. `tsc --noEmit` clean. `npm run build` succeeded.
- 071 tests alone: 18 PHP tests (7 schema, 11 access and page), plus 8 frontend tests, all pass (with the 069 and 070 tests: 54 PHP tests, 1368 assertions). PHPStan and Pint clean on my files.

**Sheet test mapped to evidence** ("valid create and update succeeds and is audited")
- Create: `test_lifecycle_is_audited_and_the_clinical_review_rule_guards_activation_and_renaming` creates a code through the HTTP route, checks one `tooth_status_code.created` event with the actor, entity id, a valid signature and the recorded code, name and flag; a duplicate adds nothing.
- Update: the same test updates the reviewed label and activates it, checks one `tooth_status_code.updated` event with the changed name and flag values, and that repeating the same values writes no event; archive and restore each write one event.
- Access, validation, listing, branch list and screen: the other tests listed in Steps 3 to 5.

**Checkpoint 21 Exports: proposed N/A.** Reason: the sheet lists no export for tooth status codes (the screen is list, form, search and pagination only), and the catalog is reference data, not patient data. Needs your "Confirm N/A".

**Checkpoint 22 Automated tests** and **23 Acceptance tests**: evidence above; both wait for your acceptance.

## Step 7 close recorded on 17 December 2026

The owner replied **"Approve and close"**. **071 tooth_status_codes is closed.** The PostgreSQL waiver is recorded as the owner's decision: the table, triggers and seeder run on SQLite only and the migration refuses other databases. Checkpoint 21 Exports is N/A as confirmed. Dari and Pashto strings remain machine-drafted and need native review. The three seeded codes stay inactive until a clinician lists their reviewed labels in `config/tooth-status-codes.php`. The development database still lacks migrations 062 to 071, the permission sync and the seeders (needs a backup and the owner's word). Next table: 72 examinations (not opened). The old-path test failures (101) remain untouched.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Step 2 approved. Step 3 accepted (03 to 05). Step 4 accepted (06 to 15). Step 5 accepted (16 to 20). Step 6 accepted (21 N/A, 22, 23). CLOSED.
