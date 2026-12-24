# 089 country_locales | Step 1 inspection and Step 2 proposal | 22 December 2026

Sheet: R2.1, P01 Global countries, currencies, locale & jurisdiction catalog, size S (working day 150), **association / access** lifecycle. Needs: countries, locales. Used later by: no table. Next table in the sheet: 090 administrative_areas.

Status: Closed on 22 December 2026. 01 to 24 done (21 N/A).

## Findings

**The table already exists in the new app** (listed as P01.04 in the P01 module review, "Not accepted", 5 of 23 checkpoints verified on 30 November, before the later reviews). Nothing needs rebuilding; the gaps are below.

| Part | State |
| --- | --- |
| Migration `reference-data/2026_11_21_000003_create_country_locales_table.php` | `country_code` CHAR(2), `locale_code` VARCHAR(20), `is_default` BOOLEAN; primary key `(country_code, locale_code)`; foreign keys to `countries.iso2` and `locales.code`, restrict on update and delete; index on `locale_code`; partial unique index `country_locales_one_default` (one default per country). Runs on SQLite and PostgreSQL by design |
| Model | None. The link is read through `Country` and queries on the table; `is_default` has no cast |
| Service | `CountryLocaleService` (panel data, add, set or clear default, remove) with one transaction per change and the country row locked |
| Routes and controller | `routes/country-locales.php`: add, set default, remove, under `platform/master-data/countries/{country}/locales`; `CountryLocaleController` validates inline (no Form Request) |
| Access | Gate `manage-master-data`, the temporary master-data switch ("until RBAC exists", owner decision 2026-11-22). No view, create or update permission and no policy |
| Audit | `MasterDataAudit`: actor, action and `COUNTRY:locale` in the same transaction; no before and after values |
| Screen | Not a page of its own: a "Languages" dialog on the Countries page (`country-languages-dialog.tsx`) with the country's languages, add, default and remove. No list across countries, search, sort, filter or paging |
| Data | The real development database holds 251 links, 249 of them default (one default in each of 249 countries), no foreign key violations. Loaded by `CountrySeeder` and `CountryCatalogSeeder` |
| Tests | `CountryLocaleTest` (11), `CountryHttpTest`, `MasterDataAuditTest`: 27 pass today (312 assertions). No frontend test |

**Legacy app (`D:\dental\dentalMIS`).** A matching table exists: migration `2026_10_21_120000_create_country_locales_table.php` and `database/p03_dev.sqlite` (0 rows). Fields: `country_code` VARCHAR(2) not null (key part 1), `locale_code` VARCHAR(20) not null (key part 2), `is_default` BOOLEAN not null default 0 **with `CHECK (is_default IN (0, 1))`**. Same keys and the same one-default index; an index on `locale_code`; rollback refused while rows exist. The legacy app also has a `CountryLocale` pivot model with a boolean cast and both relations, a Form Request, a policy requiring the permission `country_locales.manage` for an active platform administrator, and audit through its audit service. The new table carries the same three columns; the model, the boolean check, the Form Request and the permission are the differences.

**Sign-off of what it needs:**

| Table | State on record |
| --- | --- |
| locales | Accepted as it is, SQLite only (note of 7 December 2026) |
| countries | SQLite verification complete and owner approval of the retained design recorded; the 5.1 inspection still lists the final owner acceptance as awaiting. Later tables (clinic legal entities, clinic branches) were accepted on top of it. No separate closing record found |

## Where it differs from the sheet

1. **No policy or permissions** for view, create and update; access is the temporary master-data switch (P01 review T-03, "one coarse permission").
2. **No model and no boolean check.** The database accepts any value in `is_default` (the legacy table checked 0 or 1).
3. **No Form Request** for the add and default calls.
4. **Audit lacks before and after values** (`MasterDataAudit` has no columns for them; the newer audit trail does).
5. **No React list, search, sort, filter or paging.** A per-country dialog only (P01 review marks these "awaiting an approved not applicable decision").
6. **Removal deletes the link row.** The sheet calls for revoke or end-date, or approved logical removal, and restore needing a new authorization check. The sheet has no end-date column.
7. **No frontend test**, and the dialog was not checked in Dari and Pashto.
8. PostgreSQL has not been run (no server on this machine); unlike the finance tables, this migration is portable.

## Proposed design (needs your approval)

**Columns stay as they are:** the 3 columns of the sheet, no additions.

**Decisions**

1. **Database (additive migration, no table rebuild):** triggers refuse an `is_default` other than 0 or 1 and refuse any change of `country_code` or `locale_code` on a link. The existing keys and the one-default index stay.
2. **Model:** a `CountryLocale` pivot model with the boolean cast and both relations, plus a factory. Seed data stays the existing country seeders.
3. **Removal and restore:** keep removing a link as deleting the association row through the service only, audited, never from anywhere else. There is nothing else to preserve (no other table uses it). Restoring is adding the link again, which needs the create permission, with no automatic regrant and no default set unless chosen again. Removing the default leaves the country without one.
4. **Permissions** (platform scope, default deny, no role): `platform.country_locales.view`, `create` (add a language), `update` (set or clear the default, and remove a link). The configured platform owner keeps access as for Countries.
5. **Service:** keep `CountryLocaleService`; add a Form Request and the policy checks; keep the rules that only enabled languages can be linked or made default.
6. **Audit:** move to the newer audit trail with the country, language and the old and new default flag (codes only, never names); events `country_locale.added|default_set|default_unset|removed` as now.
7. **Screen:** a platform page **Country languages** listing every link (country, language, default flag, language enabled) with search by country or language, filter by language and default, sort, 25-row pages, an add form and one button per action (set default, clear default, remove); the dialog on the Countries page stays. English, Dari, Pashto, right to left, with empty, loading, validation and access-denied states. **Alternative:** keep only the dialog and mark 11 to 15 N/A (the set per country is small).
8. **Exports:** N/A (no export in the sheet).
9. **Proceed although Countries has no separate closing record.**
10. SQLite is the test target; the migration stays portable and PostgreSQL is not run.

## Step 2 approval recorded on 22 December 2026

The owner replied **"Approve as recommended"**: the three columns as they are and all 10 decisions are approved, including the standalone Country languages list page (not the dialog-only alternative), the new permissions, the move to the newer audit trail and building on Countries without a separate closing record. 01 and 02 are accepted. Step 3 has not started.

## Step 3 evidence | 22 December 2026

**Built (additive, nothing rebuilt):**
- `database/migrations/reference-data/2026_12_22_100000_protect_country_locales.php`: triggers refuse a default flag that is not a real 0 or 1 and refuse any change of a link's country or language; the keys, foreign keys and the one-default index are untouched. `down()` drops them. The PostgreSQL branch (a re-key guard; the flag is already a boolean there) was written like the other catalog guards but **has not been run**: no PostgreSQL server on this machine.
- `App\Models\Countries\CountryLocale` (pivot model: boolean cast, country and language relations, nothing mass assignable) and `CountryLocaleFactory`; `Country::locales()` now uses the pivot model (no other code reads the pivot).
- Seed data: the existing `CountrySeeder` and `CountryCatalogSeeder` load the links (no new seeder needed).

**Runs:**
- `CountryLocaleSchemaTest` (5 tests, 54 assertions): the flag accepts 0, 1, true, false and numeric text stored as 1, and refuses 2, -1, text, 1.5 and null (insert and update); keys never change while the flag can; duplicate links, unknown country or language, a second default and deleting a linked parent are still refused and a link can still be removed; replay of the migration drops and restores the three guards; model cast, relations, factory and the pivot on `Country::locales()`; `CountrySeeder` run twice gives one default in each of its 11 countries, 3 languages for Afghanistan and no foreign key violations.
- With the existing country language tests (`CountryLocaleTest`, `CountryHttpTest`, `MasterDataAuditTest`): 32 pass, 370 assertions. Pint and PHPStan clean on the changed files.
- Full PHP suite (folder quiet first): 1668 tests, 1565 passed, 3 skipped, 32054 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrated and seeded clean; 251 links kept; foreign key check empty; real database unchanged. The real database does not have the new triggers yet.

**Not covered:** PostgreSQL (the new migration's PostgreSQL branch is untested).

## Step 3 acceptance recorded on 22 December 2026

The owner replied **"accept step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, with the PostgreSQL branch untested. Step 4 has not started.
## Step 4 evidence | 22 December 2026

**Built:**
- **Permissions** `platform.country_locales.view` (medium), `create` and `update` (high), in `Permission.php` and `config/permissions.php`; gates for the platform owner or a role grant (the open-access switch never applies); no role holds them.
- `CountryLocalePolicy` (view plus the action's own; active platform accounts only) and `CountryLocaleRequest` (Form Request for add and set-default; refuses unexpected fields and query strings).
- `CountryLocaleService`: every call now takes the actor and checks the policy (create to add, update to set the default or remove); new `list()`; audit now records the default flag before and after (0 or 1) with the codes only, through the existing master data audit, in the same transaction.
- Routes: `GET platform/master-data/country-languages` (JSON list: search by country or language code or name, filter by language and default, sort by country, language or default, 10, 25, 50 or 100 per page, no-store); the three write routes keep their paths and now need `create` or `update`.
- The Countries page flag `canManageCountryLocales` now follows the new permissions. The read-only languages panel on that page is unchanged.

**Behaviour changes to know about:**
- The local master-data open-access switch **no longer opens** the language links; the owner or a role grant is needed.
- Two existing test files were updated to match: `CountryLocaleTest` (calls now pass an actor holding the permissions; the "closed" test now proves the switch does not open it) and `MasterDataAuditTest` (the actor is granted the permissions).
- Pint reformatted `CountryController.php` (braces and import order only; it is shared code).

**Runs:**
- New `CountryLocaleAccessTest` (5 tests): each action needs the view permission plus its own; the owner passes while the switch, clinic and inactive accounts do not; invalid input refused (8 field cases, route and query checks, unknown or lower-case country 404); audit holds the flag before and after by codes only (no names) and a failed audit rolls the link back; list search, filters, sort, paging and wildcards as plain text, 6 bad query values refused.
- Country language, audit and country HTTP tests: 37 pass, 489 assertions. Pint clean; PHPStan clean on this step's files (two older typing notes remain in the existing `CountryLocaleTest::defaults()` and `MasterDataAuditTest::actions()` helpers).
- Full PHP suite (folder quiet first): 1673 tests, 1570 passed, 3 skipped, 32182 assertions; only the 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean; 251 links kept; real database unchanged. The real database does not yet have the new permissions.

**Not done here:** the Country languages page (Step 5); PostgreSQL.

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (the list serves them as JSON now; the screen follows in Step 5). None N/A.
## Step 4 acceptance recorded on 22 December 2026

The owner replied **"Accept Step 4"**: 06 to 15 are accepted on the evidence above, none N/A, including the change that the local open-access switch no longer opens the language links. The list is served as JSON; the screen follows in Step 5. Step 5 has not started.

## Step 5 evidence | 22 December 2026

**Built:**
- Page `resources/js/pages/platform/master-data/country-languages/index.tsx`, at `/platform/master-data/country-languages` (the list route now renders it in a browser and still returns JSON to API calls):
  - Search by country or language (code or name), filters for language and default, sort, order, rows per page (10, 25, 50, 100), reset, previous and next with the page count.
  - Add form (country, enabled language, "Make default") and, per row, one button per action: **Set default** (not offered for a disabled language), **Clear default**, **Remove** (asks first).
  - States: loading, empty, field errors beside the language and default, other messages in one banner, inactive country and disabled language marked. The forbidden page appears for a user without the view permission.
  - Right to left: `dir` on the page; codes and names in `bdi`, codes left to right. Nothing exports.
- Sidebar entry "Country languages" under master data, shown only with the view permission (new shared flag `viewCountryLocales`); the page is also in the forbidden-page list in `bootstrap/app.php`.
- 13 new keys in each of `lang/fa-AF.json` and `lang/ps-AF.json` (machine drafted, need native review); every label of the page and every server message of this table has a key.
- The service list now returns real booleans for the default, country and language flags.

**Checked and left as is:** the Countries page dialog, which still offers add, default and remove when the account holds either the create or update permission (the server then enforces each one).

**Runs:**
- `country-languages.test.tsx` (7 tests): Dari and Pashto in right to left with one button per action, a disabled language and an inactive country, empty state, no form or actions for a viewer, add needs a country and a language and shows server messages and loading, set and clear default, remove only after confirmation, search, reset and paging with the current filters, every label has Dari and Pashto text.
- Full Vitest: 87 files, 438 tests pass; `tsc --noEmit` clean; build passes.
- `CountryLocaleAccessTest` (6 tests, one new: the page's props by permission and the forbidden page) and the other country language tests: 38 pass, 540 assertions. Pint and PHPStan clean on the changed files.
- Full PHP suite (folder quiet first): 1681 tests, 1579 passed, 3 skipped, 32398 assertions; 95 old-path errors (one fewer than before, from work outside this table) and the 4 `AdministratorBaselineTest` failures.
- Copy of the development database: migrate, permission sync and demo seed clean; 251 links kept; real database unchanged.

**Not done:** no person has viewed the screen in a browser; PostgreSQL.

Proposed for acceptance: 16 React UI, 17 Create (adding a link), 18 Update (setting or clearing the default), 20 Localization.
19 Delete / restore: proposed as done, not N/A: removing a link is the delete (service only, audited, confirmed) and restoring is adding it again, which needs the create permission with no automatic regrant; both are covered by the tests above.
21 Exports: proposed N/A, the sheet has no export.
## Step 5 acceptance recorded on 22 December 2026

The owner replied **"Confirm N/A and accept"**: 16 to 20 are accepted on the evidence above (19: removing a link is the delete and re-adding it is the restore, which needs the create permission). 21 Exports is N/A: the sheet has no export. No person has viewed the screen in a browser. 22 to 24 remain open.

## Step 6 evidence | 22 December 2026

**Sheet case and the tests that cover it** (A = `CountryLocaleAccessTest`, T = `CountryLocaleTest`, S = `CountryLocaleSchemaTest`):

| Case | Test | Result |
| --- | --- | --- |
| Valid create and update succeeds and is audited | A `audit_holds_the_flag_before_and_after...` (add, default change, removal, each with the flag before and after and codes only), T `links_can_be_added_defaulted_and_removed_with_access`, `MasterDataAuditTest` | pass |
| Invalid input and invalid changes refused | A `invalid_input_is_refused_and_changes_nothing`, T `service_rejects_duplicates_and_unlinked_changes`, S `keys_never_change...` | pass |
| Only enabled languages are linked or made default; an inactive country is allowed | A `a_disabled_language_is_refused_through_the_routes...` (new), T `disabled_languages_cannot_be_newly_linked...` | pass |
| Removal and restore (no automatic regrant) | A `a_removed_link_comes_back_only_with_the_create_permission_and_never_as_the_default` (new) | pass |
| Default deny, and a separate grant for each action | A `each_action_needs_the_view_permission_and_its_own`, `the_owner_passes_and_the_open_access_switch...` | pass |
| One default per country at the database | S `the_default_flag_is_a_real_boolean`, `keys_never_change...`, T `database_rejects_duplicates_unknown_codes_and_second_default` | pass |
| List, search, filters, sort and paging | A `the_list_searches_filters_sorts_and_pages...`, `the_page_gets_its_data_by_permission...`, Vitest `country-languages.test.tsx` | pass |

**Concurrency probe** on disposable SQLite copies of the development database with the app's own settings (8 processes; 3 rounds; three phases):
- **8 set the default on one country** (4 languages, each chosen twice): all 8 succeeded and exactly 1 default remained in each round; set and clear audits differed by exactly 1 (7 and 6, 5 and 4, 6 and 5).
- **8 add the same language:** 1 added, 7 refused cleanly ("already linked"); 1 audit.
- **8 remove the same link:** 1 removed, 7 "not found"; 1 audit.
- Foreign key check empty and no "database is locked" error in any phase; real database unchanged.

**Runs:**
- `CountryLocaleAccessTest` 8 tests and the other country language, audit and country tests pass; Pint and PHPStan clean.
- Full PHP suite (folder quiet for three minutes first): 1691 tests, 1596 passed, 3 skipped, 32656 assertions; 88 old-path errors (fewer than before, from work outside this table) and the 4 `AdministratorBaselineTest` failures. A first run during the same hour failed with over 1,200 errors because another process was adding permission constants to shared files at that moment; it passed once they were steady.
- Full Vitest, `tsc` and build: run in Step 5 (438 tests); no frontend change since.
- Copy of the development database: migrate, permission sync and demo seed clean; 251 links kept; real database unchanged.

**Not covered:** PostgreSQL (the new migration's PostgreSQL branch is untested); no person has viewed the screen.

Proposed for acceptance: 22 Automated tests, 23 Acceptance tests.
## Step 6 acceptance recorded on 22 December 2026

The owner replied **"Accept Step 6"**: 22 Automated tests and 23 Acceptance tests are accepted on the SQLite evidence above, with the PostgreSQL branch of the new migration untested. Step 7 (close) has not started.

## Step 7 close-out check | 22 December 2026

**State:** 01 to 20, 22 and 23 accepted; 21 N/A (the sheet has no export); 24 Close waits for the owner.

**Re-checked now:** this table's files are present (12); Pint and PHPStan clean on the 10 PHP files; country language, audit and country tests 40 pass (558 assertions); the page Vitest 7 pass; the real development database holds the 251 links but not the new guards or permissions. The last full PHP suite (Step 6): 1691 tests, 1596 passed, 3 skipped; only old-path errors from before and the 4 `AdministratorBaselineTest` failures. Full Vitest, `tsc` and build were run in Step 5 (438 tests).

**Changes outside this table:**
- The local master-data open-access switch no longer opens the language links (the owner or a role grant is needed); the add, default and remove controls on the Countries page follow the new permissions.
- `CountryLocaleTest` and `MasterDataAuditTest` were updated to pass an actor holding the permissions.
- Pint reformatted the shared `CountryController.php` (braces and import order only); the shared sidebar, permission list, gates and forbidden-page list gained the new entries.

**Stays open after closing:**
- The real development database lacks the new migration (guards on the default flag and the keys) and the three permissions; applying them needs a backup and the owner's word (a live app session was writing to that file on 22 December).
- No role holds `platform.country_locales.view|create|update`; only the configured platform owner can use the page until a role is granted.
- The Countries page dialog shows add, default and remove together when an account holds either create or update; the server enforces each separately.
- Dari and Pashto strings are machine drafted and need native review.
- No person has viewed the screen in a browser.
- The PostgreSQL branch of the new migration is untested (no PostgreSQL server on this machine).
- `Countries` still has no separate closing record (its final owner acceptance was listed as awaiting in the 5.1 inspection).
- Nothing is committed.

Next table in the sheet order: 090 `administrative_areas`; not opened here (another process has already been adding its permission constants to shared files).
## Closed on 22 December 2026

The owner replied **"Approve and close"**: 24 Close is accepted and table 089 `country_locales` is closed (21 N/A). The items listed as open in the Step 7 check stay open. Table 090 `administrative_areas` was not opened by this session.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close
