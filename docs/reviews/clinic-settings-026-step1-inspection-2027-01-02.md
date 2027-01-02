# 026 clinic_settings | Step 1 inspection and Step 2 proposal | 2 January 2027

Sheet: tables 26 to 47 work sheet, first entry. Needs: clinics, tooth_numbering_systems. Requirements: list, form, search, pagination; the cross-branch patient-sharing switch never bypasses grants or clinical permissions; PK id; index clinic_id and default_dental_numbering_code; create and update audited; another clinic cannot read or change it. Next table on the sheet: 027 clinic_legal_entities.

Status: Steps 1 and 2 accepted on 2 January 2027. Step 3 not started.

## Findings

**The table already exists and is largely complete.** The Dental-MIS v5.1 inspection (5 December 2026) records it as "Partial, 20 of 28 verified"; 02 was accepted then (11 columns, platform-only gates, deferred presentation defaults) and the Table 050 closure on 8 December approved the additive cross-branch migration. Numbering-catalog acceptance was the open dependency then.

| Part | State |
| --- | --- |
| Migration `clinics/2026_11_29_020000_create_clinic_settings_table.php` | `id` PK; `clinic_id` NOT NULL UNIQUE, FK to `clinics.id` restrict; `online_booking_enabled`, `patient_portal_enabled` booleans (SQLite check); `cross_branch_patient_access_enabled`; `require_patient_grant` (check = TRUE); `appointment_buffer_minutes` 0 to 120; `default_dental_numbering_code` VARCHAR(32) default `fdi`, FK to `tooth_numbering_systems.code` restrict; `default_paper_size` A4 or Letter; timestamps. Index `clinic_settings_dental_numbering_idx`; the `clinic_id` unique constraint is its index. Backfills a row per clinic |
| Migration `clinics/2026_11_29_030000_protect_clinic_settings_identity.php` | Triggers: id and clinic_id cannot change, row cannot be deleted (SQLite and PostgreSQL branches) |
| Migration `patients/2026_12_08_040000_allow_clinic_cross_branch_patient_access.php` | Allows the sharing switch to be TRUE; SQLite rebuild keeps indexes, triggers and sequence; rollback refused while any clinic has it on |
| Model `ClinicSetting` | Fillable excludes `clinic_id` and `require_patient_grant`; boolean and integer casts; relations to clinic and numbering system. No factory (tests and seeders insert directly) |
| Service `ClinicSettingsService` | `update` (platform, permission `platform.clinic_settings.manage`) and `updateScoped` (clinic, permission `clinic.settings.update` via `ClinicManagementAccess`). One transaction, clinic row locked, closed clinic refused, numbering system must be active and fully mapped, portal activation refused in the clinic scope. No-change saves write nothing |
| Request `UpdateClinicSettingsRequest` | `clinic_id` and `require_patient_grant` must be missing; others validated; Dari and Pashto field labels present |
| Routes and screens | Platform: `/platform/tenants/clinic-settings` (list of clinics with search, status filter, sort, 10 to 100 per page) and `/{clinic}` (form); view needs `platform.clinic_settings.view`, update needs `manage`; no create or delete route. Clinic side: `/clinic/{clinic}/settings` show and update with `clinic.settings.view` and `update` |
| Access | Separate view and manage gates; a view-only user cannot write; clinic users cannot use the platform routes; the clinic routes are bound to the user's own clinic (another clinic gives 403) |
| Audit | Update records event `clinic.settings_updated` (signed, with clinic id), and the before and after of the sharing switch as a detail row. Creation happens inside clinic creation (`ClinicService::create`) and is audited only as `clinic.created` on the clinic |
| Sharing rule in code | `PatientBranchAccessPolicy::clinicalPatients` needs: switch on, clinic active, branch active, an effective grant for the exact patient and branch, and the caller's branch and clinical permissions first. `require_patient_grant` is locked TRUE. Used by `PatientBranchRequestService` and controller too |
| Readers of the settings | Appointment slots (buffer), invoice, laboratory, treatment plan and patient tooth services (numbering code) |
| Development database (read only) | 2 clinics, 2 settings rows, both `fdi`, sharing off for both, no clinic without a row, no foreign key violations, all 5 schema objects present. No `clinic.settings_*` audit events yet |
| Tests | Today: `ClinicSettingsTest`, `ClinicSettingsAccessTest`, `ClinicCrossBranchSettingTest`, `ClinicManagementSelfServiceTest`, `ClinicFormLabelsTest`: **12 pass, 233 assertions** (run now, in-memory SQLite, 13 seconds). Frontend: `clinic-settings.test.tsx`, `clinic-cross-branch-setting.test.tsx` (not re-run in this step). Grant and permission interplay is covered by the patient branch access suites |

**Legacy app (`D:\dental\dentalMIS`).** No `clinic_settings` migration or model there; it appears only in that project's planning documents and `ClinicActivationReadinessService`. No legacy columns to compare.

## Where it differs from the sheet

1. **List shows clinics, not settings.** The list has code, name and status only; the sheet's "list, form, search, pagination" is met for clinics, but the settings values (numbering, sharing, portal, booking) are not visible or searchable or filterable from the list.
2. **Audit is thin.** Only the sharing switch has before and after detail; the other six fields (booking, portal, buffer, numbering, paper) change with no recorded values. Creating the row is audited only as part of `clinic.created`, not as its own settings event.
3. **No factory.** Tests insert rows by hand.
4. **Sharing-switch change is not a separate permission.** Anyone who may update settings (platform manage, or the clinic's `clinic.settings.update`) can turn sharing on. The grant and clinical-permission requirements still hold after it is on.
5. **Tenant-isolation and "never bypasses" tests are spread out**: there is no single test that turns sharing on and shows that a user without the clinical permission, or without a grant, still gets nothing (the suites for Tables 49 and 50 cover parts).
6. **Numbering dependency** (`tooth_numbering_systems`, table 25) was waiting on SQLite acceptance as of December; not re-checked here beyond the service rule that only active, fully mapped systems can be chosen.
7. **PostgreSQL not run** (no server on this machine); the migrations have PostgreSQL branches.
8. Index on `clinic_id` is satisfied by the unique constraint; no extra index needed.

## Proposed design (needs your approval)

**Columns stay as they are** (all 11 of the approved contract); no new columns, no new migration for the schema.

1. **Schema:** keep as is. Optional: add a `ClinicSettingFactory`. No table rebuild.
2. **Audit (service only):** record before and after for every changed field (booleans as true/false, numbers and codes only, never names) on `clinic.settings_updated`, in the same transaction; and write a `clinic.settings_created` event with the defaults when the row is created in clinic creation. Existing events keep their meaning.
3. **Sharing switch:** keep it on the same update permission (no new permission), keep the grant and clinical-permission rules unchanged, and add one test proving the switch alone opens nothing.
4. **List screen:** keep the platform clinics list and add read-only columns for numbering system, sharing, portal and booking, plus filters for numbering system and sharing on/off; search and paging as now. English, Dari, Pashto, RTL.
5. **Form:** keep the existing platform and clinic forms; no change beyond labels for any new list text.
6. **Tests:** add a focused suite for the missing audit detail, creation event, the sharing-does-not-bypass case, another clinic unable to read or change (platform route by id and the clinic route), and list filters; re-run the 12 existing tests and the two frontend files.
7. **Exports:** N/A (none on the sheet).
8. **Delete or restore:** N/A, by design (settings belong to the clinic for life; the trigger blocks deletion). Needs your written reason approval.
9. **Numbering dependency:** proceed on the accepted numbering rules (active and fully mapped only); table 25's own sign-off stays with that table.
10. SQLite is the test target; PostgreSQL is not run.

**Alternative:** skip the list columns (4) and keep the clinics-only list, marking Listing, Search, Sorting, Filtering as met by the clinics list.

## Step 2 approval recorded on 2 January 2027

The owner replied **"Approve as recommended"**: the 11 columns as they are and all 10 decisions are approved (audit detail and creation event, sharing switch on the existing permission, list columns and filters, new tests and factory, exports N/A, delete/restore N/A by design, PostgreSQL not run). 01 and 02 are accepted. 19 and 21 are ticked only at close. Step 3 has not started.

## Step 3 evidence | 2 January 2027

**Built (no migration: the approved schema is unchanged, so the database and its triggers are untouched):**
- `Database\Factories\Clinics\ClinicSettingFactory` (defaults equal the database defaults; `forClinic()` and `sharingAcrossBranches()` states; clinic id is passed in because it is not mass assignable).
- `ClinicSetting` now uses `HasFactory`, and its property docblock lists all columns (it was after the attribute, where static analysis ignored it; now above it).

**Runs:**
- New `ClinicSettingSchemaTest` (2 tests): the factory row has the database defaults, casts and both relations; a second row for the same clinic, an unknown clinic, `require_patient_grant` false, an unknown numbering code, a buffer of 121 and paper size A3 are all refused by the database and leave the row count unchanged; sharing can be on for one clinic without touching another.
- With the existing settings suites (`ClinicSettingsTest`, `ClinicSettingsAccessTest`, `ClinicCrossBranchSettingTest`, `ClinicManagementSelfServiceTest`): 13 pass, 234 assertions. Pint and PHPStan clean on the three changed files; PHPStan also clean on `ClinicSettingsService`.
- The existing tests already cover the identity and no-delete triggers, the SQLite rebuild and rollback of the sharing migration, and the 8 constraint refusals.
- Full PHP suite, frontend tests, a copy of the development database and PostgreSQL were **not** run in this step (no migration changed; PostgreSQL not available).

Proposed for acceptance: 03 Migration (existing, unchanged), 04 Model, 05 DB integrity. Step 4 has not started.

## Step 3 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 3"**: 03 Migration (existing, unchanged), 04 Model and 05 DB integrity are accepted on the evidence above, with the full suite, frontend tests and PostgreSQL not run. Step 4 has not started.

## Step 4 evidence | 2 January 2027

**Built:**
- `ClinicSettingsService`: every update now records before and after for every setting that changed (seven audited settings: booking, portal, sharing, grant required, buffer, numbering code, paper size; flags as true/false, codes and numbers only), signed like the event, in the same transaction. A save with nothing changed writes nothing. If the row did not exist yet, the event is `clinic.settings_created` with every starting value instead of `clinic.settings_updated`.
- `ClinicService::create` writes `clinic.settings_created` (actor, clinic, all seven starting values) in the clinic's creation transaction; a failed audit detail undoes the whole clinic.
- New `ClinicSettingsListing` (read only): the clinic list with each clinic's settings and two new filters, `numbering` (an existing numbering code) and `sharing` (`on` or `off`); unknown values fall back to all; search, status, sort and paging unchanged. The platform list page now receives the numbering code, sharing, portal and booking flags per clinic (real booleans) and the list of active numbering systems.
- No permission, route or schema change; sharing stays on the existing update permission.

**Behaviour changes to know about:**
- Clinic creation now writes one more audit event (`clinic.settings_created`) with seven detail rows.
- `ClinicCrossBranchSettingTest` was updated: its fixture now inserts the settings row for clinic 60 first, so the save is an update (before, a missing row was silently created and logged as an update).

**Runs:**
- New `ClinicSettingsAuditTest` (5 tests, 123 assertions): creation event and detail, signed update detail with only the changed fields, no event for an unchanged save, a failed audit detail rolling the clinic back; sharing switched on with no membership, with a membership and permission but no grant, and with a grant but no clinical permission all stay denied, allowed only with all three, and denied again the moment sharing is switched off; a clinic user of another clinic cannot read or change either the platform or the clinic settings routes and nothing is audited; list shows settings, filters by numbering and sharing, combined filters, search, sort, paging and bad values.
- 261 clinic, branch, patient branch access and audit tests: all pass (5176 assertions) after the one fixture change above. Pint clean on all changed files; PHPStan clean on all except `ClinicCrossBranchSettingTest`, which reports 2 older array-shape typing notes around `verifyChange` in lines this step did not touch.
- **Not run:** the full PHP suite (other sessions were editing), a copy of the development database (no migration changed), frontend tests, PostgreSQL. The new list columns and filters are not on the page yet (Step 5).

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (the list serves them as page data now; the screen follows in Step 5). 17 Create and 18 Update follow at Step 5 and 6. None N/A.

## Step 4 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 4"**: 06 to 15 are accepted on the evidence above, none N/A. The list is served as page data; the screen follows in Step 5. Step 5 has not started.

## Step 5 evidence | 2 January 2027

**Built:** the platform list page `resources/js/pages/platform/tenants/clinic-settings/index.tsx` now shows four settings columns per clinic (default dental numbering system, cross-branch patient access, patient portal, online booking; Yes or No) and two new filters, **Default dental numbering system** (all or one active system, localized name) and **Cross-branch patient access** (All, Enabled, Disabled), beside the existing search, status, sort, direction and rows per page. The empty row spans all 7 columns; paging and the clinic link to the form are unchanged. The settings form page is unchanged.

**Languages:** no new translation keys were needed. Every label reuses a key that already exists in `lang/fa-AF.json` and `lang/ps-AF.json` (these stay machine drafted and need native review). Dari and Pashto render right to left with codes kept left to right.

**Runs:**
- New `tests/frontend/clinic-settings-index.test.tsx` (4 tests): English, Dari and Pashto render with the new filters, column headings, localized numbering names, Yes and No and left-to-right codes; empty state across 7 columns and the chosen sharing filter kept.
- With the two existing settings frontend files: 12 frontend tests pass. `tsc --noEmit` reports nothing for these files, Prettier and Oxlint clean. The backend `ClinicSettingsAuditTest` still passes (5 tests, 123 assertions).
- **Not done:** no browser check (signing in to the app needs credentials I do not enter), so 360 and 1280 pixel layouts and the loading state are unchecked; full frontend suite not run. Loading, validation and access-denied states of the form page are as accepted on 5 December and were not re-checked here.

Proposed for acceptance: 16 React UI and 20 Localization. The owner's browser check of the page is the open item to mention when accepting.

## Step 5 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 5"**: 16 React UI and 20 Localization are accepted on the evidence above, with no browser check done (360 and 1280 pixel layouts and the loading state unchecked) and the Dari and Pashto strings still machine drafted. Step 6 has not started.

## Step 6 evidence | 2 January 2027

- **Table 26 tests:** `ClinicSettingSchemaTest` (2), `ClinicSettingsAuditTest` (5, 123 assertions), `ClinicSettingsTest`, `ClinicSettingsAccessTest`, `ClinicCrossBranchSettingTest` (2), `ClinicManagementSelfServiceTest`, `ClinicFormLabelsTest`; with the wider clinic, branch, patient branch access and audit suites, 261 pass (5176 assertions, run in Step 4). Create: the factory row, clinic creation and its audit event. Update: signed before and after detail, no-change save, closed clinic, platform and clinic routes.
- **Frontend:** full suite 166 files, 935 tests pass; `tsc --noEmit` reports nothing.
- **Copy of the development database:** every pending migration ran clean on a scratch copy (now deleted); 2 settings rows, the new list query and sharing filter return both demo clinics, foreign key check empty. The real database was not touched (last modified 10:27, before this work).
- **Full PHP suite:** started on a folder with no foreign files changed in the last 3 minutes; **still running when the owner accepted, result not yet in.** It will be appended to this note when it ends; any failure will be reported.
- **Not covered:** browser check of the list page (360 and 1280 pixels, loading state), PostgreSQL.

## Step 6 acceptance recorded on 2 January 2027

The owner replied **"Accept Step 6"**. Ticked on the evidence above: 17 Create, 18 Update, 22 Automated tests. **23 Acceptance tests stays open** because it needs the browser check that was not done, and the full PHP suite result is still pending. Step 7 has not started.

## Step 7 close-out check | 2 January 2027

**Files this table changed:** `app/Models/Clinics/ClinicSetting.php`, `app/Services/Clinics/ClinicSettingsService.php`, `app/Services/Clinics/ClinicSettingsListing.php` (new), `app/Services/Clinics/ClinicService.php` (settings-created event), `app/Http/Controllers/Platform/Clinics/ClinicSettingsController.php`, `database/factories/Clinics/ClinicSettingFactory.php` (new), `resources/js/pages/platform/tenants/clinic-settings/index.tsx`; tests `ClinicSettingSchemaTest`, `ClinicSettingsAuditTest` (new), `ClinicCrossBranchSettingTest` (fixture), `tests/frontend/clinic-settings-index.test.tsx` (new); this note. No migration, permission, route, translation file or real-database change. Nothing committed.

**What each sheet requirement rests on:** list, search, sort, filter and pagination: Step 4 and 5 tests; the sharing switch never bypasses grants or clinical permissions: `test_the_sharing_switch_alone_opens_nothing`; PK `id` and the indexes on `clinic_id` (unique) and `default_dental_numbering_code`: the existing schema, `ClinicSettingSchemaTest`; create and update audited: `ClinicSettingsAuditTest`; another clinic cannot read or change: `test_another_clinic_cannot_read_or_change_the_settings` and the existing self-service tests.

**Still open, not ticked:**
- **19 Delete / restore** and **21 Exports:** proposed N/A. 19: settings belong to the clinic for life; a trigger refuses delete and the routes have none. 21: the sheet asks for no export. Needs your "Confirm N/A and accept".
- **23 Acceptance tests:** needs a browser check of the list page (360 and 1280 pixels, loading state), or your written N/A with a reason.
- **Full PHP suite:** still running, no result yet.
- **24 Close.**
- Carried risks: PostgreSQL not run; Dari and Pashto strings machine drafted; `ClinicCrossBranchSettingTest` has 2 older PHPStan typing notes.

## Step 7 acceptance recorded on 2 January 2027

The owner replied **"Confirm N/A and accept"**: **19 Delete / restore is N/A** (settings belong to the clinic for life; a trigger refuses deletion and there are no delete routes) and **21 Exports is N/A** (the sheet asks for no export). Step 7 is accepted. **Open:** 23 Acceptance tests (browser check of the list page, or a written N/A), the full PHP suite result (still running), and 24 Close, which waits for the owner's "Approve and close".

## Acceptance 23 recorded on 2 January 2027

The owner said they would check the list page in a browser and then replied **"Accept 23"**: 23 Acceptance tests is accepted on the owner's own browser check (no findings were sent with it). The full PHP suite result is still pending; 24 Close waits for "Approve and close".

## Closed on 2 January 2027

The owner replied **"Approve and close"**: 24 Close is accepted and table 026 `clinic_settings` is closed (19 and 21 N/A). **Recorded at close:** the full PHP suite had not reported (still running); PostgreSQL not run; Dari and Pashto strings machine drafted; `ClinicCrossBranchSettingTest` keeps 2 older PHPStan typing notes. Nothing was committed. Table 027 `clinic_legal_entities` was not opened by this session.

## Full PHP suite result, appended on 2 January 2027 (after close)

The full suite finished: **2555 tests, 2545 passed, 6 skipped, 4 errors** (53570 assertions, 33 minutes). None of the four touches clinic settings. Three seeder tests (`AnnouncementTest::test_demo_announcement_replay_preserves_ids_and_translations`, `DemoRoleUsersSeederTest::test_clinic_users_cover_the_catalog_and_preserve_credentials_on_repeat`, `PatientContactSeederTest::test_demo_contacts_are_tenant_scoped_separate_from_patient_phones_and_repeatable`) fail inside `TaxCodeSeeder` with "Invalid or overlapping tax period" (the tax code tables and seeder were changed by other sessions). `SoftDeleteTest::test_the_migration_reverses_without_losing_contacts_and_refuses_to_revive_removed_rows` fails on a trigger left referencing `NEW.deleted_at` after dropping the column on `announcement_translations` (announcements work, not this table). Not caused by this table's changes; reported here and not fixed.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (N/A) | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Proposed N/A (pending your confirmation): 19 Delete / restore, 21 Exports.

## Correction (2 January 2027): formatter check

The notes above say "Prettier clean" for the screen files and frontend tests of this table. The project formats with `vp fmt` (Oxfmt, single quotes, see `vite.config.ts`), not plain Prettier, and plain Prettier accepted files that `vp fmt --check` does not. While working on table 029 I found this, ran `vp fmt --write` on the table 026, 027 and 028 frontend files I had changed or added (`clinic-settings-index.test.tsx`, `clinic-settings/index.tsx`, `clinic-legal-entities.test.tsx`, `clinic-legal-entities/index.tsx`, `clinic-translation-dialog.test.tsx`; formatting only, and the changed lines in files that were clean at HEAD are now back to their real changes). `vp fmt --check` now passes on all of them and their tests still pass.
