# 029 clinic_branches | Step 1 inspection and Step 2 proposal | 2 January 2027

Sheet: tables 26 to 47 work sheet, fourth entry (size L, reported partly done, inspect first). Requirements: partial unique index for the main branch, service guarantees at least one; audit_logs branch FK; same-tenant legal entity, exactly one main branch, valid country, IANA time zone, currency, language; composite tenant FK on `legal_entity_id`; unique code within the clinic; states planned, active, suspended, closed; invalid state change rejected; cross-clinic link rejected; indexes; list, form, search, pagination; create and update audited; another clinic cannot read or change rows. Previous table: 028 clinic_translations (closed 2 January 2027). Next on the sheet: 030 branch_translations.

Status: Steps 1 and 2 accepted on 2 January 2027. Step 3 not started.

## Findings

**Most of this table is built, tested and working.** What is there:

| Part | State |
| --- | --- |
| Table `clinic_branches` (`clinics/2026_11_28_090000_create_clinic_branches_table.php`) | `id` PK; `clinic_id` FK restrict; `code` 2 to 32 capitals, digits, hyphens; `name` 160 not blank; `country_iso2`, `currency_code`, `default_locale_code` FKs restrict; `time_zone` not blank; `status` draft, active, suspended, closed; `is_main_branch`; `opened_on`; check that an active branch has country, time zone, currency and language |
| Indexes | unique `(clinic_id, code)`; unique `(clinic_id, id)` (the tenant key other tables point at); **partial unique `(clinic_id) WHERE is_main_branch`** (one main branch per clinic); `(clinic_id, status)`; `(clinic_id, legal_entity_id, status)`; and, from a newer migration, `country_iso2`, `currency_code`, `default_locale_code` (see the last finding) |
| Legal entity (`clinics/2026_11_29_100000_link_clinic_branches_to_legal_entities.php`) | **composite tenant FK** `(clinic_id, legal_entity_id)` to `clinic_legal_entities (clinic_id, id)`; triggers: an active branch needs a registered same-clinic entity, and an entity cannot retire while an active branch uses it (SQLite and PostgreSQL branches) |
| Audit link (`audit/2027_01_02_000800_add_branch_to_audit_logs.php`) | `audit_logs.branch_id`, composite FK `(clinic_id, branch_id)` to the branch, and triggers that stop a branch being deleted or moved while audit events point at it. This is the sheet's "add audit_logs branch FK": **already done** |
| Model `ClinicBranch` | fillable list, property docs, enum and boolean casts, updating guard on `code` and `clinic_id` (model level only), deleting refused; no factory |
| Service `BranchService` | create (always draft, never main), update (details only; code, status, main flag and clinic refused), `changeStatus` (lifecycle draft to active, suspended, closed; closed final; activation needs configuration, an allowed language and a registered same-clinic entity; the main branch cannot leave active while the clinic is active), `makeMain` (active branch with a registered entity; the old main is cleared in the same step). Clinic row locked first, closed clinics frozen, everything in a transaction |
| Validation | name, country, currency, language must exist and be active; time zone must be in PHP's list of IANA names; entity must be registered and from the same clinic; text safety checks; messages in the interface language |
| Main branch | every new clinic gets a draft main branch (`ClinicService`), a remediation command backfills old clinics (`MainBranchRemediation`), a clinic can only be activated with an active main branch (`MainBranchCheck`) |
| Screen | `platform/tenants/clinics/{clinic}/branches`: list with code, name (localized), status, filter by status, search by code, name or localized name, sort (code, name, status, created), pages of 10, 25, 50, 100, create and edit dialog, named status actions, make-main action, permission-aware |
| Tests | `BranchTest` (about 20 tests: draft main on create, schema rules, entity rules, lifecycle, main swap, clinic activation rules, frozen closed clinic, model guards, access, screen, events carry clinic and branch), plus related suites for settings, translations, hours, memberships, and 6 frontend tests in `branches.test.tsx` |
| Development database (read only) | 2 branches (one active main branch per clinic, each with a registered entity); no `branch.created` or other branch audit events (rows were seeded), so the branch id on events is unexercised there |
| Legacy (`D:\dental\dentalMIS`) | a v4 legal-entities-and-branches migration and a completion note (`01.04-P4-clinic-branches-completion.md`); nothing the new app lacks on the points above |

## Where it differs from the sheet

1. **State name.** The sheet says `planned`; the code stores and shows `draft`. Table 108 met the same word and kept the stored value, showing "Planned" on screen.
2. **Audit carries no values.** `branch.created`, `updated`, `activated`, `suspended`, `closed` and `main_changed` record who and when, but not what changed (the branch settings table already records before and after values).
3. **The new clinic's main branch event has no branch id.** `ClinicService::createMainBranch` records `branch.created` with the clinic but without the branch, so that event is not tied to the branch through the new audit foreign key (every event from `BranchService` does carry it, and `BranchTest` covers only those).
4. **Lifecycle and identity are guarded in PHP only.** A raw update could change a branch's `code`, jump a status (for example reopen a closed branch) or skip the allowed moves; only the model hook and the service stop it. The tables that repeat this guard elsewhere (clinic translations, legal entities) use a database trigger.
5. **"At least one main branch" is a service rule.** The partial unique index gives at most one; at least one comes from the create step and the remediation command. In a draft clinic the main branch can be closed, leaving a closed main branch (an active clinic is protected). No database rule can demand "at least one" without deferred constraints.
6. **No `ClinicBranch` factory**; tests build branches through the service.
7. **Newer lookup indexes are not applied to the real development database** (its list stops at the older indexes); they migrate cleanly on a copy.
8. **Time zone** is validated against PHP's list of IANA names by the service; the database only checks it is not blank.
9. PostgreSQL not run (existing PostgreSQL trigger branches never run).

## Proposed design (needs your approval)

1. **Schema:** no column or table change. One new migration adds a **branch guard trigger** (SQLite and PostgreSQL branches, PostgreSQL never run): `code` and `clinic_id` cannot change, and status may only move along the existing lifecycle (closed is final). Existing rows are valid, so nothing needs rewriting.
2. **State name:** keep `draft` stored and show **"Planned"** on screen (label only; "Planned" already exists in Dari and Pashto). No data change. Alternative: rename the stored value to `planned` (rebuilds the table in SQLite, touches every test and several other tables that copy the word).
3. **Audit:** record before and after values for name, country, time zone, currency, language, opened on, legal entity and status, on create, update, status changes and main changes, in the same transaction; add the branch id to the new clinic's main-branch event.
4. **Model:** `ClinicBranchFactory` (draft by default, with states for active, suspended, closed and main), typed relations.
5. **Main branch:** keep the index plus service guarantee; add tests for: clinic creation always has exactly one main, the swap never leaves zero or two, and the closed-main-in-draft-clinic case is documented rather than changed.
6. **Tests to add:** tenant isolation at the web level (another clinic's branch in the path is 404 and unchanged, listing shows only the clinic's own rows), cross-clinic legal entity link refused at service and database, invalid state changes refused at the database, time zone and active-country checks, audit values and branch id, the factory.
7. **Screen:** keep as is; add the "Planned" label and a loading and empty-state check.
8. **N/A (needs your confirmation at Step 7):** 21 Exports (the sheet asks for none), and 19 Delete / restore (branches are never deleted; closing is the end, enforced by the new guard).
9. **Real development database:** apply the newer lookup indexes and this migration only after you say so, on your word; both are tested on a copy first.
10. SQLite is the test target; PostgreSQL is not run.

## Step 2 approval recorded on 2 January 2027

The owner replied **"Approve as recommended"**: all 10 decisions are approved (no column change and one guard-trigger migration; `draft` stays stored and shows as "Planned"; audit before and after values plus the missing branch id on the new clinic's main-branch event; factory; main-branch tests; the added isolation, cross-clinic and state-change tests; screen label; 19 and 21 N/A, ticked at close; the real development database changed only on the owner's word; SQLite only). 01 and 02 are accepted. Step 3 has not started.

## Step 3 evidence | 2 January 2027 (03 Migration, 04 Model, 05 DB integrity)

**03 Migration.** New `database/migrations/clinics/2027_01_02_001300_guard_branch_identity_and_lifecycle.php` (no column, index or data change):
- SQLite: two triggers, `clinic_branches_identity` (a branch keeps its id, clinic and code) and `clinic_branches_lifecycle` (status only moves draft to active or closed, active to suspended or closed, suspended to active or closed; closed is final; staying in the same status is fine).
- PostgreSQL: the same two rules in one function and one trigger (`guard_clinic_branches`, error code 23514). **Written, never run** (no server on this machine).
- **Scratch copy of the development database:** every pending migration ran clean; the two triggers are there; the 2 seeded branches are untouched; a raw move back to draft is refused while a rename works; the migration rolled back (triggers gone) and applied again (triggers back). The copy is deleted. The real database was not touched and still lacks this migration and the newer lookup indexes until you say so.
- Side note: rolling back by path on the copy printed "Migration not found" for about 30 other sessions' migrations that are already in its list (a quirk of path rollback), and the development database lists `2026_12_31_200000_create_patient_refunds_table` although only one file of that name exists in `patients`' folder; I did not look further.

**04 Model.** `ClinicBranch` now uses a factory and its relations are typed. New `database/factories/Branches/ClinicBranchFactory.php`: a draft branch in Afghanistan (Asia/Kabul, AFN, English) with states `forClinic`, `withLegalEntity`, `active`, `suspended`, `closed`, `main`; fixtures are inserted directly and do not walk the lifecycle.

**05 DB integrity.** New `tests/Feature/ClinicBranchSchemaTest.php` (6 tests, in-memory SQLite):
- factory rows (draft, active with entity, suspended, closed main) and their clinic and entity links;
- the database refuses an active branch without a registered entity of its own clinic (none, another clinic's, an entity from another clinic even on a draft, and a missing time zone);
- code unique within a clinic (same code fine in another clinic) and one main branch per clinic;
- the id, clinic and code cannot change, while name and main flag can;
- **all 16 status pairs**: every allowed move works, every other move is refused with the guard's message, and a refused move leaves the status unchanged;
- the tenant key, partial main index, status index, entity index, the three lookup indexes and the triggers exist.

**Other tests touched (fixtures only, found by running the related suites).** Seven existing tests in other tables' files set a branch's status straight in the database in ways the lifecycle never allows (for example draft to suspended, suspended back to draft). New helper `tests/Concerns/BypassesBranchLifecycle.php` drops the lifecycle trigger for that one test only (the test transaction rolls it back); it is now used in `BranchMembershipTest`, `ClinicAccessAcceptanceTest`, `ClinicRoomAccessTest`, `DentistScheduleAccessTest`, `PatientAccessEventSchemaTest`, `PatientPaymentAccessTest` and `PayrollPeriodTest`, one test each, with no other change to those files. These files belong to other tables; tell me if you would rather handle them another way.

**Results.** `ClinicBranchSchemaTest` + `BranchTest`: 25 pass, 293 assertions. The branch, audit, clinic and seeder suites (319 tests) and every test file that changes a branch's status (22 files, 210 tests) pass after the fixture changes; 3 and then 4 tests had failed for the reason above before. Pint passes. PHPStan reports no errors on the model, factory, migration, trait and schema test (one generic on the supported-languages relation and a callback type were fixed on the way).

**Not done.** Full PHP suite (Step 6); PostgreSQL not run; other tests that change status in ways I did not search for would show in the full suite; the real development database is unchanged. **Heads-up for Step 4:** when the new clinic's main-branch event gets its branch id (approved), `BranchTest` setUp, which deletes the automatic branch straight from the table, will be refused by the audit protection; that setUp will be adjusted then.

## Step 3 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, including the lifecycle-bypass helper used by the seven other tests. PostgreSQL branch never run; the real development database still lacks the new migration and the lookup indexes. Step 4 has not started.

## Step 4 evidence | 2 January 2027 (06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 to 15 listing)

**Changed.**
- New `app/Services/Clinics/BranchAudit.php`: writes a branch event with the clinic and branch id and the before and after values of code, name, country, time zone, currency, language, opened on, legal entity, status and main flag (signed, same transaction as the write, so a failed detail undoes the change). Branch details are not secrets, so values are kept.
- `BranchService`: create, update, status changes (activated, suspended, closed) and main changes now use it; a main change also records `main_branch` (previous main id to new id). Saving identical details, or making the current main branch main again, still writes nothing. The service no longer holds an unused audit dependency.
- `ClinicService` (the automatic main branch of a new clinic) and `MainBranchRemediation` (the console backfill, source `console`) now use it: **their `branch.created` event carries the branch id and the values** (it carried neither before).
- Routes, request rules, controller, permissions, screen and the database are unchanged in this step.

**Existing test adjusted.** `BranchTest` deleted the automatic main branch straight from the table in its setup; with the branch id on that event the audit protection (correctly) refuses that. Its setup now writes the clinic row and its settings directly, without the automatic branch (creating one is still tested by `test_new_clinic_gets_one_draft_main_branch`). No assertion changed.

**New tests.** `tests/Feature/ClinicBranchAuditTest.php` (10 tests):
- **09 Audit:** values and branch id for created, updated (only changed fields, opened on cleared), activated, suspended and closed; unchanged save writes nothing; every event and detail verifies its signature.
- **Main branch:** a change records both ids, exactly one main branch remains after a swap, repeating does nothing; a new clinic has exactly one main branch whose event has its branch id and values; the backfill event has source `console` and its branch id.
- A failed audit detail leaves no branch and no event.
- **07 Service, invalid state changes:** draft to suspended, active to draft, an unknown or array status, and every move out of closed are refused with a status error, and edits of a closed branch are refused; nothing changes.
- **06 Validation:** time zones that are not IANA names (`Mars/Phobos`, `UTC+3`, `Kabul`, wrong case or trailing space) are refused, `Asia/Kabul`, `UTC` and `America/New_York` accepted; a retired country, unknown currency and unknown language are refused.
- **Cross-clinic link:** a legal entity of another clinic is refused on create and on update, at the service (the database already refuses it, Step 3).
- **08 Authorization / tenant isolation:** another clinic's branch in the path is 404 for edit, status and main and stays unchanged; the list shows only the clinic's own branches; a clinic-scope user and a platform user without permission get 403 on list, create, edit, status and main.
- **Documented, not changed:** the main branch of a draft clinic can still be closed (an active clinic is protected and refuses it).
- **10 HTTP and 11 to 15:** the existing `BranchTest::test_screen_access_listing_and_writes` already covers the list, status filter, search, sorting, page size, 404, 405 and validation errors; this step added nothing new there and changed nothing.

**Results.** `ClinicBranchAuditTest`, `ClinicBranchSchemaTest`, `BranchTest`, `MainBranchRemediationTest`, `P05RulesTest`, `ClinicTest`, `AuditLogBranchTest`, `AuditLogTest`, `ClinicAccessAcceptanceTest`: 75 pass, 906 assertions. Sixteen more files that create clinics or branches through these services (seeder, addresses, licenses, settings, supported languages, services catalog, invoice items and others): 118 pass. Pint passes. PHPStan reports no errors on the service, audit, remediation, clinic service and new test files (`BranchTest` still has one older typing note on a `collect` call that I did not touch).

**Not done.** Full PHP suite (Step 6); PostgreSQL; no screen change yet (Step 5: "Planned" label); the real development database is unchanged.

## Step 4 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 4"**: 06 Validation, 07 Service, 08 Authorization, 09 Audit and 10 HTTP are accepted on the evidence above. **11 Listing, 12 Search, 13 Sorting, 14 Filtering and 15 Pagination stay unticked**: they are real for this table (not N/A) and rest on the existing `BranchTest` screen test; they are put to the owner with the screen step (Step 5), where the list page is looked at. Step 5 has not started.

## Step 5 evidence | 2 January 2027 (16 React UI, 20 Localization, and the screen items 11 to 15)

**Screen.** The branches page (`platform/tenants/clinics/{clinic}/branches`) keeps its layout, list columns, search, status filter, sorting, page size, create and edit dialog, named status actions and make-main action. What changed: a draft branch now shows as **"Planned"** everywhere the server names a status (table, status filter, status messages). The stored value, the routes and the filter value stay `draft`. The change is one line in `App\Enums\BranchStatus::label()`; the screen already shows the server's label.

**Localization.** "Planned" already exists in both language files (Dari برنامه‌ریزی‌شده, Pashto پلان شوی, both machine drafted, from an earlier table), so no language file changed. One backend test checks the label in English, Dari and Pashto.

**Tests.**
- `tests/frontend/branches.test.tsx`: the fixture label is now Planned, plus one new test (a draft row shows Planned, never Draft, and keeps its Activate action); 7 tests pass. The other 6 (details and actions, read-only view, frozen closed clinic, empty state, escaped names and descriptions, awaiting legal entity) already covered the empty state, loading of rows and read-only view.
- `ClinicBranchAuditTest` gained one test (11 in all): the label in three languages, the stored value staying `draft`, and the page data (`statusOptions`, row status).
- **11 to 15 evidence:** the existing `BranchTest::test_screen_access_listing_and_writes` covers the list, status filter, search (including a wildcard character), sorting both ways, page size and validation.

**Results.** Frontend suite: 167 files, 946 tests pass; `tsc --noEmit` reports nothing; `vp fmt --check` passes on the changed frontend test; Oxlint reports nothing. Backend: `BranchTest`, `BranchFormLabelsTest` and `ClinicBranchAuditTest` 31 pass, 346 assertions.

**Correction found on the way.** The project formats frontend files with `vp fmt`, not plain Prettier, and my earlier "Prettier clean" statements for tables 026, 027 and 028 used plain Prettier. I ran `vp fmt --write` on the five frontend files I had changed or added for those tables (formatting only, tests still pass) and added a correction to those three notes.

**Not done.** No browser check by me (23 Acceptance tests, for you); no 360 pixel layout check; the unused "Reset to draft" action text remains in the page (no such move exists, so it never shows); PostgreSQL.

## Step 5 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 5"**: 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI and 20 Localization are accepted on the evidence above, with no browser check, no 360 pixel layout check and the Dari and Pashto strings still machine drafted. Step 6 has not started.

## Step 6 evidence | 2 January 2027 (17 Create, 18 Update, 19 Delete / restore, 22 Automated tests)

- **Table 29 backend tests, re-run now:** `ClinicBranchAuditTest` (11), `ClinicBranchSchemaTest` (6), `BranchTest` (19), `BranchFormLabelsTest`, `MainBranchRemediationTest`, `P05RulesTest`, `AuditLogBranchTest`: 49 pass, 522 assertions.
  - **Create:** a branch is always created as draft and never main, with all values audited and the branch id on the event (service, HTTP and audit tests); a new clinic gets exactly one draft main branch.
  - **Update:** details change, code, status, main flag and clinic are refused, unchanged saves write nothing, changed values are audited.
  - **Status changes and main branch:** every lifecycle move and every refused move, in the service and in the database; the main swap leaves exactly one main.
  - **19 Delete / restore:** branches are never deleted (model hook, audit protection and no delete route, tested); closing is final (database guard tested over all 16 status pairs). Proposed N/A for Step 7.
- **Frontend:** `branches.test.tsx` 7 pass now; the full suite passed at Step 5 (167 files, 946 tests) and no frontend file changed since; `tsc --noEmit` clean.
- **Copy of the development database (checked again today):** every pending migration ran clean; the two guard triggers are there; the 2 seeded branches are untouched and the foreign key check is empty; a raw code change is refused. The copy is deleted. The real database (`database/database.sqlite`, changed by other sessions at 15:06) is not written by this work and still lacks the guard migration and the newer lookup indexes until you say so.
- **Full PHP suite:** the folder was not quiet when I checked (other sessions were editing stock, permission and publication files within the last 3 minutes). I started a background run that waits up to 20 minutes for a 3-minute quiet spell and then runs the suite, or runs anyway and says so. **Result not yet in**; it will be appended here with whether the folder was quiet.
- **Not covered:** the browser check (23 Acceptance tests, yours), PostgreSQL, 360 pixel layout.

## Step 6 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 6"**: 17 Create, 18 Update and 22 Automated tests are accepted on the evidence above, **without waiting for the full PHP suite**, whose result is still to be appended here. 19 Delete / restore is not ticked: it is put to the owner as N/A at Step 7. 23 Acceptance tests waits for the owner's browser check.

## Step 7 close-out check | 2 January 2027

**Ticked (21 of 24 are real or pending):** 01 to 18, 20 and 22 are ticked with evidence and your acceptance. Open: 19, 21, 23, 24.

**N/A proposed, for your confirmation (written reasons):**
- **19 Delete / restore:** a branch is never deleted or restored. Its history (audit events, rooms, invoices, schedules) must stay readable, so the model refuses deletion, audit protection blocks removing a branch that has events, there is no delete route (the verb answers 405, tested), and closing is a final status. "Restore" does not exist because closed is final by rule (database guard tested over all 16 status pairs).
- **21 Exports:** the sheet asks for no branch export and none exists; the branch list is an on-screen management list. An export would be a new feature needing its own permission and audit design.

**23 Acceptance tests:** waits for your own browser check of the branches page (`/platform/tenants/clinics/{clinic}/branches`): see "Planned" for a draft branch, add a branch, edit it, activate, suspend, make another branch main, and try a clinic without permission.

**Files of this table touched by other sessions, not by me:** `BranchClosureService.php`, `app/Support/BranchLocalTime.php`, `ClinicCrossBranchSettingTest.php`, and the lookup-index migration `2027_01_02_001200_index_branch_and_dentist_lookups.php`. They are outside this table's evidence except as noted at Step 1.

**Still open, stated plainly:**
- The full PHP suite for this table has **no result yet** (background run waiting for a quiet folder, started by me, still pending at 15:07). Table 28's full run had 15 failures from other sessions' moving files, all passing on rerun; a clean run is still missing.
- PostgreSQL branches (guard function and trigger) were written, never run.
- Dari and Pashto strings are machine drafted.
- The real development database does not yet have the guard migration or the lookup indexes; applying them needs your word and a backup first.
- Nothing is committed (git ownership problem; many uncommitted files).

## Step 7 acceptance recorded on 2 January 2027

The owner replied **"Confirm N/A and accept"**: 19 Delete / restore and 21 Exports are confirmed N/A with the written reasons above, and the close-out check is accepted. 23 Acceptance tests (owner's browser check) and 24 Close remain open.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [ ] 23 Acceptance tests | [ ] 24 Close

Proposed N/A (pending your confirmation): 19 and 21.
