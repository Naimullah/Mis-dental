# 060 consent_template_versions | T09 | 16 December 2026

## Step 1 inspection

**New app.** No migration, model, factory, seeder, route, service, policy or page exists for `consent_template_versions`. The only trace is a guard in the 059 [service](../../app/Services/ConsentTemplates/ConsentTemplateService.php) that already refuses to archive a template when a versions table exists with a template reference (see finding 3).

**Legacy.** `D:\dental\dentalMIS` has no consent version table in its source, migrations or the SQLite files. Its only consent mentions are a permission controller and security documents. The legacy PostgreSQL endpoint was unreachable when 059 was inspected, so legacy fields are unverified, and no legacy data is imported.

**Prerequisites asked to be signed off.**

- `locales`: exists and is seeded (`en`, `fa-AF`, `ps-AF`, all active). Primary key is `code`. Accepted earlier.
- `consent_templates` (059): migration, model, policy, service, routes and tests exist, with checkpoints 01 to 05 accepted. Checkpoints 06 to 24 are not accepted, the React screen is not built, and its migration is Pending in the development database. Table 059 is not closed. Per your written word the build can proceed, but 060 cannot be applied to the development database before 059's migration.
- `clinics`, `users`: accepted earlier.

## Findings

1. **No tenant column in the sheet.** The seven proposed columns have no `clinic_id`. Tenant isolation would rest on `template_id` alone, and the 059 table is clinic-owned. Every other clinic child table here carries `clinic_id` with a composite key. 059 already provides the unique key `(clinic_id, id)`.
2. **No end date column, but the rules ask for one.** The access step says "check end date is not before start" and "block overlapping active periods", yet only `effective_from` is proposed.
3. **059 guard names different columns.** The 059 archive guard fails closed unless the versions table has `clinic_id` and `consent_template_id`. The sheet calls the column `template_id`. Without a change, archiving any template would be refused for ever once this table exists.
4. **Nothing stores or serves the legal text.** `content_storage_key` points at text held elsewhere; no storage convention for consent text exists in the app. `text_hash` is the only integrity link.
5. **Lifecycle is protected.** Signed consents (061) must keep the exact wording they were signed under, so a published version cannot be edited or deleted.
6. **PostgreSQL rule.** Step 6 requires a test on an approved disposable PostgreSQL database, and the table stays open until it passes. No such database is available now, and the 059 migration is SQLite-only by design.

## Proposal (additive, for your approval)

**Columns** (the seven proposed, plus additive ones marked +):

| Column | Definition |
|---|---|
| id | integer identity, PK |
| + clinic_id | required, FK clinics.id, restrictive |
| template_id | required; with clinic_id a composite FK to consent_templates(clinic_id, id), restrictive |
| locale_code | VARCHAR(20) required, FK locales.code, restrictive |
| version_code | VARCHAR(40) required, uppercase ASCII letters, digits, `_`, `-`, `.` |
| text_hash | CHAR(64) required, lowercase hex SHA-256 of the exact stored text |
| content_storage_key | TEXT required, 1 to 500 characters, relative key only (no `..`, no leading slash, no URL scheme, no NUL) |
| effective_from | DATE required, real calendar date |
| + effective_to | DATE optional, not before effective_from |
| + created_by | required, FK users.id |
| + created_at, updated_at, updated_by | audit facts |

**Keys and checks.** Unique (clinic_id, template_id, locale_code, version_code); unique (clinic_id, id) for later references; index (clinic_id, template_id, locale_code) as the sheet's index plus tenant; index (locale_code). Triggers: no delete, no replace, every column immutable after creation except `effective_to` (set once while empty, and never before `effective_from`), no new version for an archived template, and **no overlapping periods** for the same template and locale (an open-ended version blocks a later one until it is ended).

**Decisions for you:**

- **A. Tenant column.** Add `clinic_id` and the composite key (recommended), and change the 059 guard to match `template_id`. The alternative, renaming my column to `consent_template_id`, departs from the sheet.
- **B. Periods.** Add the optional `effective_to` (recommended): a new version is published by ending the previous one, then adding the next. The alternative is no end column and an implied end at the next start.
- **C. Updates.** A version's wording, hash, key, locale, code and start date never change; the correction is a new version. "Update" means only setting `effective_to`. A version entered by mistake before it takes effect is withdrawn by setting `effective_to` equal to `effective_from`, so it never applies. There is no delete route and no draft state. Say if you want draft deletion approved instead.
- **D. Storage key.** Never returned to the browser, logged or audited. The server reads the text for authorized users; audit records carry field names only. Keys follow a private-disk layout `consent-templates/{clinic}/{template}/{locale}/{version}.txt`.
- **E. Permissions.** `clinic.consent_template_versions.view`, `.create`, `.update`, High sensitivity, default deny, clinic-admin grant checks as 059 does, and each also requires `clinic.consent_templates.view`.
- **F. PostgreSQL.** The table stays open at Step 7 until the PostgreSQL test passes. Please supply or approve a disposable PostgreSQL database, or tell me to leave that checkpoint open.
- **G. 059 guard.** Edit the 059 archive guard and its simulated test to the real column names (the same fix I made for 054).

**Seed proposal (opt-in).** A seeder for one selected clinic, local and testing only, like the 059 seeder: for each existing template it adds one version `V1` per active locale (`en`, `fa-AF`, `ps-AF`) effective 1 January 2026, with the **text a synthetic placeholder, not legal wording**, written to the private disk with its real hash. Idempotent, a signed audit per insert without text, rolled back as a batch on audit or storage failure, and it does nothing when no templates exist. It would be tested on a database copy and run on the development database only after a backup and your word, after the 059 and 060 migrations.

## Table 060 kept open on 16 December 2026

The owner replied **"Keep 060 open"** to the PostgreSQL question. Checkpoints 22 Automated tests, 23 Acceptance tests and 24 Close stay unticked until the PostgreSQL rule test passes on an approved disposable database. Nothing else blocks the close except the open items listed at Step 6. Next table after this one: 061 patient_consents, not opened.

## N/A confirmation recorded on 16 December 2026

The owner replied **"Confirm N/A"**. Checkpoint 19 Delete / restore is N/A because versions are ended or withdrawn and never removed, so signed consents can always cite them. Checkpoint 21 Exports is N/A because exports are outside the scope.

## Step 5 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 5"**. Checkpoints 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update and 20 Localization are accepted. Checkpoint 19 Delete / restore has no delete or restore route by the approved design (versions are ended or withdrawn, never removed), and 21 Exports is outside the scope. Both are proposed N/A and wait for the owner to confirm.

## Step 6 evidence | 16 December 2026

- **Valid create and update succeed and are audited:** `test_publish_and_end_are_audited_without_wording_hash_or_key_and_the_list_hides_them` (signed events; no wording, key or hash in audit or list).
- **Overlapping period is rejected:** in the service, `test_periods_codes_end_dates_and_archived_templates_are_enforced`; in the database, `test_periods_of_one_template_and_locale_never_overlap` (boundaries, other locales, other clinics, empty periods).
- **Also covered:** fixed wording, hash, key and creation facts with no delete or replace; ending once and never rewriting the past; tenant-safe and restrictive references; real dates and bounds; archived templates; default-deny matrix; revocation on the next request; another clinic by either clinic's URL; listing, search, filter, sort and paging; the versions page and its hidden controls; failed-audit rollback with file removal; the seeder (idempotent, audited, no text or key); 7 page tests.
- **Results:** 33 consent PHP tests, 736 assertions; frontend 235 tests; full PHP suite at Step 4 was 1200 of 1204 with failures outside this table (054 versus 056 collision, patient branch access, and two administrator baseline tests).
- **PostgreSQL rule not met:** no approved disposable PostgreSQL database is available and the 059 and 060 migrations are SQLite-only by design, so this test has not run. **Table 060 stays open until it passes.**
- **Not done:** no browser check of right-to-left layout; production build blocked by the missing 056 patient component; development database not migrated.

## Step 5 evidence | 16 December 2026

- **Versions page** [versions.tsx](../../resources/js/pages/clinic/consent-templates/versions.tsx) at `.../consent-templates/{template}/versions`, linked from each row of the template list by a Versions link that appears only to users who may view versions (a small change to the 059 [list page](../../resources/js/pages/clinic/consent-templates/index.tsx) and [controller](../../app/Http/Controllers/Clinic/ConsentTemplates/ConsentTemplateController.php): one new `versions` ability). The JSON list from Step 4 remains.
- **Screen:** header with template code and type and a back link; a Publish version form (language, version code, start date, consent text with automatic text direction and a note that it cannot change after publishing); search by version code, language filter, sort (start, end, code, language), order, rows per page, reset and previous and next with page count; each row shows code, language, status (Scheduled, Current, Ended, Withdrawn), dates and only the first 12 characters of the hash. **Wording and storage key are never sent to the browser.** An End version button (date not before the start or today) appears on current and scheduled versions, and a confirmed Withdraw button on scheduled ones only. States: loading, empty, error text, archived notice, disabled buttons while busy, and no write controls without permission.
- **Localization:** 23 new English, Dari and Pashto strings (machine-drafted, needing a native reviewer); the page follows the user's text direction.
- **Tests:** 7 page tests (header and rows, empty and archived states, which buttons appear per status, end date minimum and withdraw confirmation, read-only user and paging, publish and cancel, search payload) and one backend page test (props, filters, sort, paging, read-only user, a user without version view 403, another clinic 403, the Versions ability on the template list, archived template). 33 consent tests pass (736 assertions). Frontend: 235 tests pass. TypeScript is clean for these pages, and Pint and PHPStan pass.
- **Blocked by other work:** `npm run build` and `tests/frontend/patients.test.tsx` fail because `@/components/patients/patient-medical-conditions` (the 056 patient screen, in progress elsewhere) does not exist yet; this affects `clinic/patients/show.tsx`, not these pages. The build output was therefore not refreshed, so the new page is not in the production bundle yet.
- **Not verified visually:** the browser pane is not signed in, so right-to-left layout was checked by attribute tests only. Viewing the stored wording is not part of this step.
- **Checkpoints 19 Delete / restore and 21 Exports** are proposed N/A: versions have no delete or restore route by the approved design, and exports are outside the scope.

## Step 4 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 4"**, accepting checkpoints 06 to 10.

## Step 4 evidence | 16 December 2026

- **Permissions (default deny):** `clinic.consent_template_versions.view`, `.create` and `.update`, High sensitivity, added to the permission catalog (sync needed before use; no role grants made). The [policy](../../app/Policies/ConsentTemplates/ConsentTemplateVersionPolicy.php) uses the same rule as 059: explicit `clinic_admin` grants on one effective membership of the clinic, never the generic shortcut; every ability also needs `clinic.consent_templates.view`, and the actor must be an active clinic user.
- **Routes** in [consent-template-versions.php](../../routes/consent-template-versions.php) under `clinic/{clinic}/consent-templates/{template}/versions`: GET (list, search by version code, locale filter, sort, 10 to 100 per page, JSON until Step 5), POST publish, PATCH `{version}/end`. There is no update-in-place and no delete route.
- **Validation:** the [publish request](../../app/Http/Requests/ConsentTemplates/ConsentTemplateVersionRequest.php) takes active locale, version code (uppercased), start date and `content` (1 to 50,000 characters, no NUL). Hash, storage key, tenant, template, creator and end-date fields are rejected. The [end request](../../app/Http/Requests/ConsentTemplates/EndConsentTemplateVersionRequest.php) takes only a real end date.
- **Service:** [ConsentTemplateVersionService](../../app/Services/ConsentTemplates/ConsentTemplateVersionService.php) works in one locked transaction, scopes every lookup to the clinic and template, refuses archived templates, derives the hash and key itself, writes the wording to the private disk after the row is saved and removes the file if anything later fails. Database refusals become messages: overlapping period, duplicate version code, archived template, past end date. Ending needs a date not before the start and not in the past; a version never applied is withdrawn by ending it on its own start date, and a version can end only once.
- **List:** never returns wording or storage key, only code, locale, hash, dates and a derived status (scheduled, current, ended, withdrawn).
- **Audit:** a signed event per publish and end with ids, locale, version code and dates only; no wording, key or hash. A failed audit rolls back the row and removes the file.
- **Tests:** [access tests](../../tests/Feature/ConsentTemplateVersionAccessTest.php) 8 tests, 150 assertions: audited publish and end with no wording, hash or key in audit or list; validation and forbidden fields; periods, codes, end dates, withdrawal and archived templates; a permission matrix (none, versions without template view, template view only, view only, create only, update only, non-admin role, inactive user, signed out); revocation on the next request; another clinic by either clinic's URL; listing, search, locale filter, sort and paging; failed-audit rollback and file removal. Pint and PHPStan pass. With the 059 and 060 schema tests, 32 consent tests pass.
- **Full PHP suite:** 1200 of 1204. Failures: the known 054 versus 056 collision; `PatientBranchAccessAuthorizationTest` (reported at Step 3, reproduced without 060); and two new ones, `AdministratorBaselineTest` and `AdministratorSeederTest`, which count clinic and platform permissions for baseline users. Their diffs show `platform.announcements.*` and other permissions that were not in the expected sets, which looks like other work in progress on platform access and not these tables, but I did not confirm it. During the run several permission tests also failed briefly while another process edited `Permission.php`, and passed on rerun. I did not change any of this.
- **Not done:** no screen yet; development database unchanged (059 and 060 Pending); the PostgreSQL test (decision F) is still open.

## Step 3 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 3"**, accepting checkpoints 03 to 05.

## Step 2 owner approval recorded on 16 December 2026

The owner replied **"Approve as recommended"** to decisions A to G, the columns, keys, triggers and the seed proposal. The reply did not restate that 059 `consent_templates` is signed off (it is not closed); the build proceeds on the approval as given.

## Step 3 evidence | 16 December 2026

- [Migration](../../database/migrations/2026_12_16_060000_create_consent_template_versions_table.php): the seven sheet columns plus `clinic_id`, `effective_to`, `created_by`, `created_at`, `updated_at` and `updated_by` (decisions A and B). Composite key (`clinic_id`, `template_id`) to `consent_templates(clinic_id, id)`; restrictive keys to `clinics`, `locales` and `users`. Unique (clinic, template, locale, version code) and (clinic, id); indexes on (clinic, template, locale), locale and creator. Checks: version code uppercase letters, digits and `_ - .`; hash is 64 lowercase hex characters; the storage key is a relative key of 1 to 500 characters with no leading slash, no `..`, no `//`, no trailing slash, no URL or drive prefix and no control characters; both dates are real calendar dates and the end is not before the start. **`effective_to` is exclusive** (the version applies up to but not including it), so consecutive versions share a boundary date and equal start and end dates mean the version never applied.
- **Triggers:** no hard delete; no replacing an id; no new version for an archived template; **no overlapping periods** for one template and locale (empty periods are ignored); wording, hash, key, locale, code, start, creator and creation time are fixed; `effective_to` can be set once and never changed or cleared; and an end date earlier than today (UTC) is refused so a past period cannot be rewritten. The down step refuses a populated table.
- [Model](../../app/Models/ConsentTemplates/ConsentTemplateVersion.php): no soft deletes, `content_storage_key` hidden and never serialized, dates cast as YYYY-MM-DD, relations to clinic, template (including archived), locale and creator, and the storage key layout in one place. [Factory](../../database/factories/ConsentTemplates/ConsentTemplateVersionFactory.php) with synthetic placeholders only.
- [Seeder](../../database/seeders/ConsentTemplates/ConsentTemplateVersionSeeder.php): for one selected clinic, local and testing only, one `V1` per active locale for each template, effective 1 January 2026. The text is a **synthetic placeholder, not legal wording** (it says so) and is written to the private disk with its real SHA-256. Idempotent; a signed console audit per insert without text or key; if the database, audit or storage fails the batch rolls back and written files are removed; it does nothing when the clinic has no templates. It is not wired into `DemoDataSeeder` because the 059 seeder is clinic-selected too.
- **Decision G:** the 059 archive guard now checks `clinic_id` and `template_id`, and one 059 test that simulated the table now drops the real table first (the same collision fix as 054).
- **Tests:** [schema tests](../../tests/Feature/ConsentTemplateVersionSchemaTest.php) 9 tests on isolated in-memory SQLite: replay, indexes, hidden key and rollback refusal; restrictive and tenant-safe references; field bounds and real dates; fixed identity, wording and creation facts, no delete or replace; ending a version once and never rewriting the past; overlap rules including boundaries, other locales, other clinics and empty periods; archived templates; seeder idempotence, audit without text or key, and file cleanup on failed audit and refusal in production. With the 059 tests, 21 tests and 391 assertions pass. Pint and PHPStan pass.
- **Seeder on a copy of the development database** (059 and 060 migrations applied to the copy only): 8 templates from the 059 seeder gave 24 versions and 24 signed audits for DEMO-KABUL, a second run added nothing, and 24 placeholder files were written. The copy and the files were deleted. The development database is unchanged and 059 and 060 are Pending there.
- **Full PHP suite:** 1191 of 1193 passed. One failure is the 054 versus 056 table collision, now fixed for 059 only. The other is `PatientBranchAccessAuthorizationTest::test_production_management_gates_deny_existing_clinical_and_platform_roles`, which fails the same way with the 060 migration removed, so it is not caused by this table; `AppServiceProvider.php` and `config/permissions.php` were modified at 13:35, after my last edits, by other work. I did not change it.
- **Still open:** the PostgreSQL test (decision F), and Step 4 onward.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [N/A] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [ ] 22 Automated tests | [ ] 23 Acceptance tests | [ ] 24 Close

Owner approved Step 2 on 16 December 2026. Step 3 evidence is ready; owner accepted 03 through 05 on 16 December 2026. Table 059 is still open.
