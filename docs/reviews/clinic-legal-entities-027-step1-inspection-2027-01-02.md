# 027 clinic_legal_entities | Step 1 inspection and Step 2 proposal | 2 January 2027

Sheet: tables 26 to 47 work sheet, second entry. Needs: clinics, countries. Requirements: separate legal-entity country and registrations, encrypted tax identifiers, preserve historical legal data; index clinic_id and country_code; secrets encrypted or hashed, never logged or exported; audited; tenant isolation. Previous table: 026 clinic_settings (closed 2 January 2027). Next on the sheet: 028 clinic_translations.

Status: Steps 1 and 2 accepted on 2 January 2027. Step 3 not started.

## Findings

**The table already exists and matches most of the sheet.** The Dental-MIS v5.1 inspection (5 December 2026) recorded the approved scope: keep the ten-column schema, the draft, registered, retired lifecycle, nullable tax identifier, platform read and write gates and immutable registered history; no clinic-admin workflow approved. The 7 December checkpoint reached 26 of 28 checkpoints on SQLite with PostgreSQL and owner acceptance open.

| Part | State |
| --- | --- |
| Migration `clinics/2026_11_29_040000_create_clinic_legal_entities_table.php` | `id` PK; `clinic_id` FK to `clinics` restrict; `country_code` CHAR(2) FK to `countries.iso2` restrict; `legal_name` 1 to 200; `registration_number` nullable 1 to 120; `tax_identifier_encrypted` TEXT nullable; `registration_status` draft, registered, retired (check); `registered_at` DATE nullable; timestamps. A non-draft row needs a registration number and date. Indexes `(clinic_id, registration_status)` and `(country_code)`; a later migration adds a unique `(clinic_id, id)` for composite tenant keys |
| History guards (triggers, SQLite and PostgreSQL branches) | id, clinic and created time never change; once registered or retired no detail can change; status moves only draft to registered to retired; rows cannot be deleted. Further triggers refuse retiring an entity with active branches or effective tax registrations |
| Model `ClinicLegalEntity` | Fillable: country, legal name, registration number, registration date; `tax_identifier_encrypted` is cast `encrypted` and hidden; no factory |
| Service `ClinicLegalEntityService` | `save` (draft only, clinic locked, closed clinic refused) and `transition` (register needs number and date; retire needs no effective tax registration and no active branch); transaction and audit per change |
| Request | Normalizes text, country must exist; `tax_identifier` optional, null clears it; `tax_identifier_encrypted`, `clinic_id`, `registration_status` refused |
| Routes, screen | Platform only: `platform/tenants/clinic-legal-entities` list plus create, update, register, retire under the clinic (`platform.clinic_legal_entities.view` and `.manage`). One page with search, clinic, country and status filters, sort, 10 to 50 per page, add and edit dialog, Register and Retire buttons, "Clear stored tax identifier" checkbox. No delete route, no clinic-side route |
| Tax registrations | Separate table 095 `legal_entity_tax_registrations` (closed 22 December 2026) holds effective-dated registrations; this table's identifier is the entity's own optional number |
| Audit | `clinic.legal_entity_created`, `_updated`, `_registered`, `_retired`: actor, clinic, entity id, signed, **no before and after detail** |
| Secrets | Identifier stored with Laravel encryption (tested: ciphertext differs, decrypts, absent from model output, list, flashed input, audit and the 200 response). Not searchable. Application log file contains no identifier values (only a method name). No export exists for legal entities |
| Development database (read only) | 2 entities, both registered, none with a tax identifier, both linked to branches; 8 schema objects present; no `clinic.legal_entity_*` audit events (rows were seeded, not created through the screen) |
| Tests | `ClinicLegalEntityTest` (2 tests) with `LegalEntityTaxRegistrationTest`: **9 pass, 235 assertions** (run now); frontend `clinic-legal-entities.test.tsx`: 3 pass. Covers access denial, wrong-clinic 404, validation, lifecycle, encryption and redaction, audit counts, and history triggers |

**Legacy app (`D:\dental\dentalMIS`).** Migration `2026_10_14_042729_create_v4_clinic_legal_entities_and_branches_tables.php`: `clinic_id`, `country_iso2`, `legal_name` 200, `company_registration_no` 100, `tax_registration_no` 100 (plain text), `status` default `Active`, `created_at`. The new table keeps the same meaning with a lifecycle, an encrypted identifier and history protection, and moves effective-dated tax numbers to table 095.

## Where it differs from the sheet

1. **Audit carries no values.** The events name the action only; the sheet's "audited" and the later tables' practice record before and after for non-secret fields (and never the secret).
2. **No visible "identifier on file" flag.** The list and form never say whether an encrypted identifier is stored, so the user can only replace or clear blindly.
3. **No factory**; tests insert rows by hand.
4. **Tenant isolation is platform-only.** Another clinic cannot reach the screen at all and a wrong clinic id returns 404 (tested), but there is no signed-in clinic user path; the 5 December decision kept it that way.
5. **Tests missing:** no test that a clinic-scope user is denied every route, that clearing or changing the identifier is audited without its value, that a closed clinic refuses changes, or that nothing exports it.
6. **Encryption uses the application key** (not a separate key and not hashing); rotating the key would make stored identifiers unreadable. A hash would not let the value be shown back, so encryption is right for this use.
7. **Registered data cannot be corrected**; a change of legal name after registering needs a new entity (this is the "preserve historical legal data" rule).
8. PostgreSQL not run (no server on this machine).
9. The full PHP suite from table 026 had not reported when this note was written.

## Proposed design (needs your approval)

**Columns stay as they are** (the ten-column schema approved on 5 December); no migration, no new column.

1. **Schema:** unchanged. Add a `ClinicLegalEntityFactory` (synthetic drafts; states for registered and retired through the lifecycle, never raw status writes).
2. **Audit:** record before and after for country, legal name, registration number, registration date and status on every event (codes and names of the entity only). The tax identifier is recorded only as `tax_identifier` = `set`, `changed` or `cleared` (never any part of the value), in the same transaction and signed.
3. **List and form:** add a boolean `has_tax_identifier` to the list data (never the value or ciphertext) and a "Tax identifier on file" column (Yes or No), so the form can show the state. Existing search, filters, sort and paging stay.
4. **Tenant isolation:** keep it platform-only as approved; add tests that a clinic-scope user and a view-only platform user are denied, that each write on a wrong clinic id returns 404, and that nothing leaks across clinics.
5. **Secrets:** keep Laravel encryption; add tests that the identifier never appears in audit rows, responses, session flash, model arrays or the log, and that no export route or column carries it.
6. **Lifecycle:** keep draft, registered, retired with the named Register and Retire buttons; invalid changes stay refused by service and database.
7. **Delete and restore:** N/A (retained history; a trigger refuses delete). **Exports:** N/A (the sheet says secrets are never exported and none exists). Both need your written confirmation.
8. **Languages:** reuse existing keys where they exist; add only missing Dari and Pashto keys for the new column (machine drafted, need native review).
9. SQLite is the test target; PostgreSQL is not run.

**Alternative:** skip the list column (3) and keep audit values only.

## Step 2 approval recorded on 2 January 2027

The owner replied **"Approve as recommended"**: the ten columns as they are and all 9 decisions are approved (factory; audit before and after with the tax identifier only as set, changed or cleared; "Tax identifier on file" column; platform-only access kept; the isolation and secrets tests; lifecycle unchanged; delete/restore and exports N/A, ticked at close; new Dari and Pashto keys only where missing; SQLite only). 01 and 02 are accepted. Step 3 has not started.

## Step 3 evidence | 2 January 2027

**Built (no migration: the approved schema is unchanged, so the database and its triggers are untouched):**
- `Database\Factories\LegalEntities\ClinicLegalEntityFactory`: a synthetic draft by default (clinic through `forClinic()`, country `AF`); `registered()` and `retired()` insert finished fixture rows (they do not go through the audited lifecycle); `withTaxIdentifier()` stores a synthetic encrypted value.
- `ClinicLegalEntity` now uses `HasFactory`, lists its properties for static analysis, and types its two relations.

**Runs:**
- New `ClinicLegalEntitySchemaTest` (3 tests): the factory makes a draft, a registered and a retired row with correct status, date and relations, and the identifier is ciphertext at rest, decrypts, is hidden from `toArray()` and not mass assignable; the indexes `clinic_legal_entities_clinic_status_idx`, `_country_idx` and `_clinic_identity_idx` exist and the database refuses an unknown clinic or country, a blank or 201-character name, a registered row without number or date, and an invalid status; registered and retired rows refuse name changes, status going back, a move to another clinic and deletion.
- With the existing legal entity, tax registration and branch suites (`ClinicLegalEntityTest`, `LegalEntityTaxRegistrationTest`, `BranchTest`): **31 pass, 500 assertions**. Pint and PHPStan clean on the three changed files.
- **Not run:** full PHP suite, frontend tests, a copy of the development database (no migration changed), PostgreSQL. The table 026 full suite did finish (see that note): 2545 of 2555 passed, the 4 errors are in the tax code seeder and an announcements trigger, not in legal entities.

Proposed for acceptance: 03 Migration (existing, unchanged), 04 Model, 05 DB integrity. Step 4 has not started.

## Step 3 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 3"**: 03 Migration (existing, unchanged), 04 Model and 05 DB integrity are accepted on the evidence above, with the full suite, frontend tests and PostgreSQL not run. Step 4 has not started.

## Step 4 evidence | 2 January 2027

**Built:**
- `ClinicLegalEntityService`: every create, update, register and retire now records before and after for country, legal name, registration number, registration date and status (only what changed on updates), signed, in the same transaction; a failed audit detail undoes the write. The tax identifier is recorded only as `tax_identifier`: `none to set`, `on_file to changed` or `on_file to cleared`, never any part of the value; sending the same identifier again changes nothing and writes no event.
- `ClinicLegalEntityQuery`: the list data now carries `has_tax_identifier` (true or false), computed in the database so the ciphertext is never selected or sent.
- Typing notes only (no behaviour): `Clinic::legalEntities()` relation docblock, array shapes in the service and query.
- No permission, route, schema or translation change; the screen column follows in Step 5.

**Behaviour changes to know about:** legal entity events now carry detail rows (an entity creation writes 6). The list rows are plain arrays with the extra `has_tax_identifier` flag.

**Runs:**
- New `ClinicLegalEntityAuditTest` (6 tests): audit values for all four events with the identifier shown only as set, changed or cleared, no event when nothing changed, every event and detail row verifies its signature, and neither synthetic secret appears in any audit table; a failing audit detail rolls the create back; the list says whether an identifier is on file and never carries it (HTML, JSON, search by the secret finds nothing); a wrong clinic id returns 404 on update, register and retire and changes nothing; a clinic-scope user and a platform user without permissions get 403 on all five routes and nothing is audited; a view-only role can list but not write; a closed clinic refuses create and update; no route exports or deletes legal entities.
- With the existing suites (`ClinicLegalEntityTest`, `ClinicLegalEntitySchemaTest`, `LegalEntityTaxRegistrationTest`, `BranchTest`, `ClinicAccessAcceptanceTest`, `AuditLogTest`): **52 pass, 797 assertions**. Pint clean; PHPStan clean on the service, query and new test (it still reports older missing relation types elsewhere in `Clinic.php`, not touched here).
- **Not run:** full PHP suite, frontend tests, a copy of the development database (no migration changed), PostgreSQL.

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (the list serves them as page data; the new column follows in Step 5). None N/A.

## Step 4 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 4"**: 06 to 15 are accepted on the evidence above, none N/A. The list is served as page data; the "Tax identifier on file" column follows in Step 5. Step 5 has not started.

## Step 5 evidence | 2 January 2027

**Built:** on `resources/js/pages/platform/tenants/clinic-legal-entities/index.tsx`:
- a **Tax identifier on file** column (Yes or No) from `has_tax_identifier`, with the empty row spanning the new column;
- in the edit dialog, a line under the tax identifier field: "A tax identifier is stored. Leave the field empty to keep it." or "No tax identifier is stored." (the field stays a password input and is never pre-filled; the clear checkbox is unchanged).
Search, filters, sort, paging and the Register and Retire buttons are unchanged.

**Languages:** three new keys added to `lang/fa-AF.json` and `lang/ps-AF.json` (Dari and Pashto, machine drafted, need native review), added by JSON round-trip to the current files; each file changed by exactly those three lines (3672 to 3675 entries). "Yes" and "No" reuse existing keys.

**Runs:**
- `clinic-legal-entities.test.tsx` updated (3 tests, English, Dari and Pashto): the column heading is present, two Yes and one No cells, and no password field appears in the list. The old assertion that the words "Tax identifier" never appear was replaced because the new heading contains them; it now checks that no secret input is rendered.
- Full frontend suite: 166 files, 935 tests pass. `tsc --noEmit`, Prettier and Oxlint clean for these files; `ClinicFormLabelsTest` passes.
- **Not done:** no browser check (signing in needs credentials I do not enter), so 360 and 1280 pixel layouts, loading state and the dialog line are unchecked; the dialog line has no test of its own because the dialog opens only on a click (static render cannot reach it); full PHP suite not run.

Proposed for acceptance: 16 React UI and 20 Localization.

## Step 5 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 5"**: 16 React UI and 20 Localization are accepted on the evidence above, with no browser check done, the dialog line untested and the Dari and Pashto strings still machine drafted. Step 6 has not started.

## Step 6 evidence | 2 January 2027

- **Table 27 backend tests:** `ClinicLegalEntitySchemaTest` (3), `ClinicLegalEntityAuditTest` (6), `ClinicLegalEntityTest` (2), `LegalEntityTaxRegistrationTest`, with `BranchTest`, `ClinicAccessAcceptanceTest` and `AuditLogTest`: 52 pass, 797 assertions (run in Step 4). Create: the factory rows, the audited create with its six detail rows and the encrypted identifier. Update: audit of changed values and the identifier state, register and retire, history triggers, closed clinic, wrong clinic, and denial for clinic-scope, unprivileged and view-only users.
- **Frontend:** full suite re-run now, 166 files, 935 tests pass; `tsc --noEmit` reports nothing.
- **Copy of the development database:** every pending migration ran clean on a scratch copy (now deleted); the list query returned both demo entities (`has_tax_identifier` false), 2 entities, foreign key check empty. The real database was not written by this work; its file time changed to 13:09 (it was 10:27 earlier) through something else, and I did not inspect why.
- **Full PHP suite:** started on a folder with no file changed in the last 3 minutes; **still running when the owner accepted, result not yet in.** It will be appended to this note when it ends and any failure reported. The previous full run (table 026) had 4 errors outside this table (tax code seeder, an announcements trigger).
- **Not covered:** browser check of the list page and dialog (360 and 1280 pixels, loading state, the dialog line), PostgreSQL.

## Step 6 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 6"**. Ticked on the evidence above: 17 Create, 18 Update, 22 Automated tests. **23 Acceptance tests stays open** (it needs the browser check), and the full PHP suite result is pending. Step 7 has not started.

## Step 7 close-out check | 2 January 2027

**Files this table changed:** `app/Models/LegalEntities/ClinicLegalEntity.php`, `app/Services/Clinics/ClinicLegalEntityService.php`, `app/Services/Clinics/ClinicLegalEntityQuery.php`, `database/factories/LegalEntities/ClinicLegalEntityFactory.php` (new), `app/Models/Clinics/Clinic.php` (one relation docblock), `resources/js/pages/platform/tenants/clinic-legal-entities/index.tsx`, `lang/fa-AF.json` and `lang/ps-AF.json` (3 keys each); tests `ClinicLegalEntitySchemaTest` and `ClinicLegalEntityAuditTest` (new), `tests/frontend/clinic-legal-entities.test.tsx`; this note. No migration, permission or route change. Nothing committed. (`Clinic.php` and the two language files also carry other sessions' uncommitted changes.)

**What each sheet requirement rests on:** separate country and registrations: existing columns and table 095; encrypted identifiers: encrypted cast, `ClinicLegalEntitySchemaTest` and `ClinicLegalEntityAuditTest`; preserve historical legal data: history triggers, `ClinicLegalEntitySchemaTest`; indexes on `clinic_id` (with status) and `country_code`: `ClinicLegalEntitySchemaTest`; secrets never logged or exported: audit and list tests, no export route test, the application log holds no identifier values (checked in Step 1); audited: `ClinicLegalEntityAuditTest`; tenant isolation: wrong-clinic 404 tests and denial tests.

**Still open, not ticked:**
- **19 Delete / restore** and **21 Exports:** proposed N/A. 19: legal entities are retained history; a trigger refuses deletion and no delete route exists (tested). 21: the sheet says secrets are never exported and there is no export (tested). Needs your "Confirm N/A and accept".
- **23 Acceptance tests:** needs a browser check of the list page and edit dialog (360 and 1280 pixels, loading state, the dialog line), or your written N/A with a reason.
- **Full PHP suite:** still running, no result yet.
- **24 Close.**
- Carried risks: PostgreSQL not run; Dari and Pashto strings machine drafted; the encryption uses the application key (rotating it would make stored identifiers unreadable); `Clinic.php` keeps older untyped relations.

## Step 7 acceptance recorded on 2 January 2027

The owner replied **"Confirm N/A and accept"**: **19 Delete / restore is N/A** (legal entities are retained history; a trigger refuses deletion and there is no delete route) and **21 Exports is N/A** (secrets are never exported and there is no export). Step 7 is accepted. **Open:** 23 Acceptance tests (browser check, or a written N/A), the full PHP suite result (still running), and 24 Close, which waits for "Approve and close".

## Acceptance 23 recorded on 2 January 2027

The owner said they would check the list page and dialog in a browser and then replied **"Accept 23"**: 23 Acceptance tests is accepted on the owner's own browser check (no findings were sent with it). The full PHP suite result is still pending; 24 Close waits for "Approve and close".

## Closed on 2 January 2027

The owner replied **"Approve and close"**: 24 Close is accepted and table 027 `clinic_legal_entities` is closed (19 and 21 N/A). **Recorded at close:** the full PHP suite had not reported (still running); PostgreSQL not run; Dari and Pashto strings machine drafted; encryption uses the application key. Nothing was committed. Table 028 `clinic_translations` was not opened by this session.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

The owner confirmed that checkpoints 19 (delete and restore) and 21 (exports) do not apply. The earlier request for confirmation records the proposal before acceptance.

## Full PHP suite result (appended 2 January 2027, after close)

The full PHP suite that was running at close has finished: **2569 tests, 2563 passed, 6 skipped, 0 failures, 0 errors** (53,822 assertions, about 45 minutes). It started with no file changed in the previous 3 minutes, but other sessions kept editing the folder while it ran, and this session added table 28 files during the run (a factory, a model docblock, a service change and tests), so the run covers a moving tree. The 4 errors seen in the table 26 run did not appear this time. Nothing was changed in this table as a result.

## Correction (2 January 2027): formatter check

The notes above say "Prettier clean" for the screen files and frontend tests of this table. The project formats with `vp fmt` (Oxfmt, single quotes, see `vite.config.ts`), not plain Prettier, and plain Prettier accepted files that `vp fmt --check` does not. While working on table 029 I found this, ran `vp fmt --write` on the table 026, 027 and 028 frontend files I had changed or added (`clinic-settings-index.test.tsx`, `clinic-settings/index.tsx`, `clinic-legal-entities.test.tsx`, `clinic-legal-entities/index.tsx`, `clinic-translation-dialog.test.tsx`; formatting only, and the changed lines in files that were clean at HEAD are now back to their real changes). `vp fmt --check` now passes on all of them and their tests still pass.
