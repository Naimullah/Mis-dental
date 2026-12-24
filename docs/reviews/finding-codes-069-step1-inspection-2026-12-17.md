# 069 finding_codes | Step 1 inspection | 17 December 2026

Sheet: R1.6, S04 Examinations, findings & diagnoses, size S, **mutable** lifecycle (soft delete, with dependency, retention and protected-code checks). Needs nothing. Used later by `dental_findings.finding_code` (a column, not a table named in the sheet). Next table after this one: 070 diagnosis_codes. The owner added: "make seeder and add tree record" (see open question 1).

**Status of earlier tables:** the owner opened 069 without answering whether to close 067 or fix the old test paths. **067 is still open at checkpoint 24** (its PostgreSQL waiver is unconfirmed), and the 114 old-path test failures from another session's migration-folder reorganisation are untouched. Nothing in this inspection changes either.

## Findings

**New app.** No migration, model, route, service, page, factory or seeder for `finding_codes`, and no `dental_findings` table or any `finding_code` column. The only mentions are in my own notes. The closest existing pattern is the **medical conditions catalog** (064-era reference master), which I propose to copy:
- a global table (no clinic): `code` (capital letters, digits, underscore, fixed after creation), a label, `is_active`, soft delete, no hard delete, restore only as inactive;
- platform permissions to view, create, update, archive and restore, plus one read-only branch permission so clinics can read the active entries;
- a Gate policy, a catalog service with a transaction and audit, a platform React page, and a read-only branch route;
- protected codes that can never be archived, a rule that a label becomes active only after clinical review (`config/medical-conditions.php`, today empty, so the seeded labels stay inactive candidates), and an archive guard on the tables that will use it.

**Legacy app (`D:\dental\dentalMIS`).** No table, migration, model or page for dental findings or finding codes. The only hits are documentation of the future dental chart (odontogram, `clinical.dental_chart.manage`) and one review artifact, none with fields to carry over.

**Dependencies.** None. `clinics` and `users` are not involved.

**Points where the sheet needs a decision.**
1. **No `id` and no timestamps in the sheet.** The sheet lists only `code`, `english_name`, `is_active`. Soft delete, routes and audit need an `id`, `deleted_at` and the usual `created_at`, `updated_at`.
2. **Who owns the catalog.** The table has no `clinic_id`, so it is one catalog for all clinics. "Used by: Staff & Clinical" means clinical staff read it.
3. **Clinical review.** Finding names are clinical terminology; the medical conditions precedent keeps machine-suggested labels inactive until a clinician reviews them.
4. **Translations.** The sheet has `english_name` only, but the screens must work in Dari and Pashto; medical conditions got a separate translations table, which this sheet does not list.
5. **"Add tree record".** Read as "three records", see question 1.

## Proposal (the 3 sheet columns plus `id` and standard fields; all [proposed] until you approve)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity | primary key (added) |
| `code` | VARCHAR(40) | required, unique among all rows including archived, capital letters, digits and underscore only, fixed after creation; later tables store this code |
| `english_name` | VARCHAR(160) | required, trimmed, 1 to 160 characters, no control characters |
| `is_active` | BOOLEAN | required, default off for new rows (see E) |
| `created_at`, `updated_at`, `deleted_at` | DATETIME | standard (added) |

Constraints and triggers (this table only): unique `code`; checks for the code pattern, name bounds and boolean; archived rows must be inactive and protected codes cannot be archived; the code and id never change; no hard delete; no replacing an existing id or code on insert; an archived row cannot be made active. Runs on in-memory SQLite and refuses other drivers, like the other 06x tables.

## Decisions I recommend (A to L)

- **A. Columns:** as above (`id`, timestamps and `deleted_at` added).
- **B. Scope:** one global catalog, no clinic column, managed by the platform; clinics read the active entries at their branch only.
- **C. Permissions** (default deny, Gate policy like medical conditions): `platform.finding_codes.view` (Low), `.create`, `.update`, `.delete` (archive) and `.restore` (High), and `clinic.finding_codes.view` (Low, branch-scoped, active entries only).
- **D. Service and audit:** `FindingCodeCatalog` with one transaction per action and one signed event each: `finding_code.created`, `updated`, `archived`, `restored`, recording the code, name and active flag (no free text beyond the name).
- **E. Clinical review rule, as for medical conditions:** a code can be active only when its exact code and English name pair is listed as reviewed in a new `config/finding-codes.php` (empty at first). Seeded entries are therefore **inactive candidates** and the platform page shows them as pending review; the owner activates them by adding reviewed pairs. If you prefer the three seeded entries to be active immediately, say so and I will mark them reviewed in the config.
- **F. Protected and archive rules:** the three seeded codes are protected (never archived); other codes can be archived only when inactive and not used by `dental_findings` (guard that checks the table when it exists and fails closed on an unexpected shape); restore returns the code inactive and checks the unique code.
- **G. Translations:** **not built now.** Page text is localized (English, Dari, Pashto, right to left), but finding names stay English until a `finding_code_translations` table is approved as its own item, like medical conditions had.
- **H. Screens:** platform list at `platform/master-data/finding-codes` with search (code or name), status filter (all, active, inactive, pending review, archived), sorting, paging, a form (code only on create, then read-only), archive and restore buttons, Dari and Pashto strings (machine-drafted, native review needed), right to left, and validation, empty, loading and access-denied states; a sidebar link; and a read-only branch list at `clinics/{clinic}/branches/{branch}/finding-codes` for the future dental chart (JSON of active entries).
- **I. Seeder:** `FindingCodeSeeder` creates the three candidate entries below, idempotent including archived rows, signed console audit per insert, rolls back if audit storage fails, runs everywhere (reference data, not demo-only, like medical conditions), and is wired into the reference seeding.
- **J. Placement:** migration in a domain folder (proposed `database/migrations/findings/`), because the migration files are now grouped by domain.
- **K. PostgreSQL:** not built; SQLite triggers, as for 064 to 068. Waiver asked at close.
- **L. Used later:** `dental_findings.finding_code` will reference this code; no foreign key now because the table does not exist.

**The three seed entries** (my suggestion, clinically generic, to be reviewed): `CARIES` "Caries", `MISSING_TOOTH` "Missing tooth", `RESTORATION` "Restoration".

## Open questions for you
1. "Add tree record": do you mean **three records** (my reading), and are the three suggested entries right, or which ones do you want?
2. Approve adding `id`, `created_at`, `updated_at`, `deleted_at` to the three sheet columns? (A)
3. Approve a global platform-managed catalog with a read-only branch view? (B, C)
4. Approve the clinical review rule, so the seeded entries are inactive until reviewed, or should they be active now? (E)
5. Approve no translations table for now? (G)
6. Approve the folder `database/migrations/findings/`, or should it go in another folder? (J)

## Step 2 approval recorded on 17 December 2026

The owner replied **"Approve as recommended"**: decisions A to L and questions 1 to 6 are approved as written. That includes reading "tree record" as three records (`CARIES`, `MISSING_TOOTH`, `RESTORATION`), the extra `id` and timestamp columns, a global platform-managed catalog with a read-only branch view, the clinical review rule (seeded entries inactive until reviewed), no translations table for now, and the folder `database/migrations/findings/`. PostgreSQL (K) is part of the approved recommendation; the waiver is still confirmed at close. 067 remains open at checkpoint 24.

## Step 3 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 Migration, 04 Model and 05 DB integrity.

## Step 3 evidence | 17 December 2026

Built (additive only; nothing outside 069 changed except the seeder list):
- [Migration](../../database/migrations/findings/2026_12_17_140000_create_finding_codes_table.php) in the new `database/migrations/findings/` folder: `id`, `code` (unique including archived rows, capital letters, digits and underscore, 1 to 40, no control characters), `english_name` (trimmed, 1 to 160, no control characters), `is_active` (integer 0 or 1, default off), `created_at`, `updated_at`, `deleted_at`. Checks: an archived row must be inactive and cannot be one of the three protected codes. Triggers: id and code never change; an archived row cannot be made active; no hard delete; no insert that replaces an existing id or code (clear message the service will turn into a validation error). Refuses PostgreSQL; `down()` refuses when rows exist.
- [Model](../../app/Models/FindingCodes/FindingCode.php) with soft delete, `PROTECTED_CODES` (`CARIES`, `MISSING_TOOTH`, `RESTORATION`) and a boolean cast; [factory](../../database/factories/FindingCodes/FindingCodeFactory.php) (synthetic `TEST_...` codes, inactive); [config/finding-codes.php](../../config/finding-codes.php) with an empty `reviewed_labels` list (the clinical review rule, used from Step 4).
- [FindingCodeSeeder](../../database/seeders/FindingCodes/FindingCodeSeeder.php): the three approved candidates, **inactive** pending clinical review, idempotent including archived rows, existing rows never overwritten, signed console audit per insert, rolls back if audit storage fails. It is reference data and runs anywhere; it is also in `DemoDataSeeder`.

Evidence:
- [FindingCodeSchemaTest](../../tests/Feature/FindingCodeSchemaTest.php): 7 tests, 77 assertions pass: replay, columns, default off, factory and the populated-rollback refusal; 15 invalid inserts rejected plus boundary-valid ones (including a Dari name); a code stays unique when archived and never changes, no hard delete, no id replacement; archived rows inactive and protected codes cannot be archived; the seeder gives three inactive rows once with three signed audit rows and an empty reviewed list; the seeder never overwrites an edited row; audit failure rolls the batch back; the seeder is in the demo list. PHPStan passes on the model, factory and seeder; Pint clean.
- Seeder run on a **copy** of the development database (migrations through 069 applied to the copy only): `CARIES`, `MISSING_TOOTH` and `RESTORATION`, all inactive, and 3 audit rows after two runs; the copy was then deleted. The real `database/database.sqlite` is untouched; migrations 062 to 069, the permission sync and the seeders are still Pending there.
- In the related run (finding codes, demo data, medical conditions) 31 of 33 tests pass; the 2 failures are the known old-path `MedicalCondition*SchemaTest` ones caused by another session's migration-folder reorganisation, not by 069.
- Not yet built: validation, permissions, policy, service, routes, screen (Steps 4 and 5).

## Step 4 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 15 (validation, service, authorization, audit, HTTP, listing, search, sorting, filtering, pagination).

## Step 4 evidence | 17 December 2026

Built (no screen yet, that is Step 5):
- **Permissions** in [Permission.php](../../app/Models/Permissions/Permission.php) and `config/permissions.php`: `platform.finding_codes.view` (Low), `.create`, `.update`, `.delete`, `.restore` (High), and `clinic.finding_codes.view` (Low, branch). Default deny; each is a Gate granted only through a role.
- [FindingCodePolicy](../../app/Policies/FindingCodes/FindingCodePolicy.php): every action also needs view.
- [FindingCodeRequest](../../app/Http/Requests/FindingCodes/FindingCodeRequest.php): the code is trimmed, upper-cased, 1 to 40 of A-Z 0-9 _, unique among all rows including archived; the name is safe-text, trimmed, 1 to 160; `is_active` is required; `id`, `deleted_at` and (on update) `code` are refused.
- [FindingCodeCatalog](../../app/Services/FindingCodes/FindingCodeCatalog.php): authorize, one transaction, locked row, the clinical review rule (active, or renamed, only when the exact code and name pair is in `config/finding-codes.php`), no event when nothing changed, archive only for inactive, unprotected, unused codes (checks `dental_findings.finding_code` when that table exists and fails closed on an odd shape), restore returns the code inactive. One signed audit event each: `finding_code.created|updated|archived|restored`, with code, name and flag changes only; an audit failure rolls the change back.
- [FindingCodeController](../../app/Http/Controllers/Platform/FindingCodes/FindingCodeController.php) and [routes/finding-codes.php](../../routes/finding-codes.php): 5 platform routes (list, create, update, archive, restore) and one read-only branch route `clinics/{clinic}/branches/{branch}/finding-codes` (reviewed, active codes only, no flags, `no-store`). The list supports search (code or name, wildcard characters escaped), status filter (all, active, inactive, pending review, archived), sorting, and paging with allowed values only.
- Shared flag `can.viewFindingCodes` added for the later sidebar link.

Evidence:
- [FindingCodeAccessTest](../../tests/Feature/FindingCodeAccessTest.php): 9 tests; with the schema tests 16 tests, 298 assertions pass. They cover default deny and each permission alone, create, update, archive and restore with audit values and signatures, the review rule, duplicates, 16 bad inputs and forbidden fields, the archive guard (in use, odd shape, protected), the list filters, sorting, paging and flags, the branch list (reviewed and active only, label change withdraws a code, read-only, other clinic, no grant, platform user refused) and audit-failure rollback.
- Fixed during the step: a new row did not audit its default inactive flag; it now records all three fields.
- Related run (permission, role, Inertia, sidebar, shared and finding code tests): 219 tests, 217 pass; the 2 failures are old-path migration `require`s (CustomPermissionTest, PermissionCatalogGuardMigrationTest) from the other session's folder reorganisation. A first run showed a transient missing-constant error while another session was editing `Permission.php`; the rerun was clean.
- `route:list` shows the 6 routes. PHPStan and Pint pass on my files.
- Note: the browser GET of the platform page renders `finding-codes/index`, which Step 5 creates; the JSON list works now.

## Step 5 owner acceptance recorded on 17 December 2026

The owner replied **"Accept Step 5"**, accepting checkpoints 16 React UI, 17 Create, 18 Update, 19 Delete / restore and 20 Localization (Dari and Pashto strings remain machine-drafted and need native review).

## Step 5 evidence | 17 December 2026

Built:
- [Page](../../resources/js/pages/finding-codes/index.tsx) at `/platform/master-data/finding-codes` (Inertia component `finding-codes/index`): list with the code and English name always left to right inside a right-to-left page, status text (Active, Inactive, Pending clinical review, Archived, Protected code), search by code or name, status filter (all unarchived, active, inactive, pending clinical review, archived), sort (code, name, status) and order, rows per page, paging with Previous/Next and "Page x of y", Reset. Create form (code typed once, upper-cased, with the "cannot be changed later" hint) and edit form (code shown read-only and never sent). Activate appears only for reviewed labels, Deactivate for active ones, Archive only for inactive unprotected codes and asks for confirmation, Restore for archived ones. Actions the user may not do are hidden; a read-only note shows when the user cannot change anything.
- States: validation errors next to the fields, empty ("No finding codes found."), loading (status text and `aria-busy`), access denied (403 message instead of a broken page; the server returns the shared forbidden page for a direct visit), and server errors shown above the list.
- Sidebar link "Finding codes" in the Clinical group for `can.viewFindingCodes`; the forbidden page now also covers this screen's paths and writes (`bootstrap/app.php`, 2 lists extended).
- Localization: 17 new Dari and Pashto strings (machine-drafted, native review needed) added to `lang/fa-AF.json` and `lang/ps-AF.json`; the files round-trip unchanged apart from the new keys. A PHP test checks that every text the page, request and service use has a Dari and a Pashto string.

Evidence:
- [Frontend test](../../tests/frontend/finding-codes.test.tsx): 8 tests pass: right-to-left layout with left-to-right codes; the buttons per state and the exact requests they send (activate, deactivate, archive, restore); declined confirmation sends nothing; read-only and restore-only users; create form (code input present) and edit form (no code input, code not sent); server validation errors shown; search, paging and reset requests; empty, loading and access-denied states.
- PHP page tests added to `FindingCodeAccessTest`: the shared forbidden page for a user without access; component, filters, abilities, flags and `can.viewFindingCodes` for a viewer and for a full manager; and the Dari and Pashto string check. Finding code PHP tests now: 18 tests, 449 assertions pass.
- Whole frontend suite: 72 files, 297 tests pass. `tsc --noEmit` is clean. `npm run build` succeeded (run before the page tests). PHPStan and Pint pass on my PHP files; Prettier applied to the page, test and sidebar.
- Not done here: a live browser walk-through on the development database (it still lacks migrations 062 to 069, the permission sync and the seeders; that needs your backup-and-word step).
- Note: Pint also reformatted two spacing and import-order details in the shared `bootstrap/app.php` when I ran it on that file.

## Step 6 owner acceptance recorded on 17 December 2026

The owner replied **"Confirm N/A and accept"**: checkpoint 21 Exports is **N/A** (the sheet lists no export; reference data, not patient data), and checkpoints 22 Automated tests and 23 Acceptance tests are accepted.

## Step 6 evidence | 17 December 2026

**Full runs**
- Full PHP suite: **1362 tests, 1261 pass, 101 fail, 0 other**. All 101 are the old-path `require database_path('migrations/<file>.php')` errors ("Failed to open stream") caused by another session's migration-folder reorganisation (mine in 065 and 066 included). No failure comes from 069. The 14 patient failures seen earlier no longer appear in this run (not changed by me). The old-path tests are untouched and still await your decision.
- Full frontend suite: 72 files, 297 tests pass. `tsc --noEmit` clean. `npm run build` succeeded.
- 069 tests alone: 18 PHP tests (7 schema, 11 access and page), 449 assertions, plus 8 frontend tests, all pass. PHPStan and Pint clean on my files.

**Sheet test mapped to evidence** ("valid create and update succeeds and is audited")
- Create: `test_lifecycle_is_audited_and_the_clinical_review_rule_guards_activation_and_renaming` creates a code through the HTTP route, checks one `finding_code.created` event with the actor, entity id, a valid signature and the recorded code, name and flag; a duplicate adds nothing.
- Update: the same test updates the reviewed label and activates it, checks one `finding_code.updated` event with the changed name and flag values, and that repeating the same values writes no event; archive and restore each write one event.
- Access, validation, listing and screen: the other tests listed in Steps 3 to 5.

**Checkpoint 21 Exports: proposed N/A.** Reason: the sheet lists no export for finding codes (the screen is list, form, search and pagination only), and the catalog is reference data, not patient data. Needs your "Confirm N/A".

**Checkpoint 22 Automated tests** and **23 Acceptance tests**: evidence above; both wait for your acceptance.

## Step 7 close recorded on 17 December 2026

The owner replied **"Approve and close"**. **069 finding_codes is closed.** The PostgreSQL waiver is recorded as the owner's decision: the table, triggers and seeder run on SQLite only and the migration refuses other databases. Checkpoint 21 Exports is N/A as confirmed. Dari and Pashto strings remain machine-drafted and need native review. The three seeded codes stay inactive until a clinician lists their reviewed labels in `config/finding-codes.php`. The development database still lacks migrations 062 to 069, the permission sync and the seeders (needs a backup and the owner's word). Next table: 070 diagnosis_codes (not opened). 067 remains open at checkpoint 24; the old-path test failures remain untouched.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization

[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Step 2 approved. Step 3 accepted (03 to 05). Step 4 accepted (06 to 15). Step 5 accepted (16 to 20). Step 6 accepted (21 N/A, 22, 23). CLOSED. 067 remains open at checkpoint 24.
