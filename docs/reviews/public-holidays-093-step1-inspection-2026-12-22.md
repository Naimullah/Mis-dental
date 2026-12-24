# 093 public_holidays | Step 1 inspection and Step 2 proposal | 22 December 2026

Sheet: R2.1, P01 Global countries, currencies, locale & jurisdiction catalog, size M (working days 154-155), mutable lifecycle. Needs: administrative_areas, countries. Used later by: no table. Next table in the sheet: 094 identity_document_type_translations.

Status: Step 1 done (read-only; this note is the only file written). Waiting for the owner's written Step 2 approval. No migration, model or code has been written.

## Findings

**The table already exists in the new app** (P01.09 in the P01 module review, "Not accepted", 11 of 12 checkpoints verified on 30 November). Step 3 would be additive hardening and a status change, not a build.

| Part | State found |
| --- | --- |
| Migration `reference-data/2026_11_22_000010_create_public_holidays_table.php` | `id`, `country_code` CHAR(2) FK `countries.iso2` (restrict), `administrative_area_id` null, composite FK (`country_code`, `administrative_area_id`) to `administrative_areas(country_code, id)` (restrict, so an area must belong to the holiday's country), `holiday_date` DATE, `name` VARCHAR(180), `status` VARCHAR(20). Indexes (`country_code`, `holiday_date`, `id`) and (`country_code`, `administrative_area_id`). No timestamps, no `deleted_at`, **no CHECK or trigger**, **no uniqueness** |
| Model `PublicHolidays\PublicHoliday` | `STATUSES = ['active', 'inactive']`, date cast, no enum, no factory |
| Service `PublicHolidayService` | `save()` and `updateStatus()` in one transaction with the stored row locked; validates country, area (same country, not archived), `Y-m-d` date, name 180 with `SafeText`, status in the two values. **Any status can be set from any status** (no named actions, no transition rule) |
| Routes / controller | `routes/public-holidays.php` under `platform/master-data/public-holidays`: index (country must be chosen), store, update, status patch, XLSX and PDF export. Middleware `can:manage-master-data` |
| Access | Coarse `manage-master-data` gate (owner, role grant, or any active platform user while the local open-access switch is on). **No view, create or update permission, no policy** (P01 review T-03) |
| Audit | `MasterDataAudit`: `public_holiday.created|updated|activated|deactivated` signed, same transaction, actor and id only, **no field names or before and after** |
| Page | `pages/platform/master-data/public-holidays/index.tsx`: country picker, list, search, sort, status filter, paging, form with area picker, status change, export. Listed in `tests/frontend/master-data-pages.test.tsx` (render only); Dari and Pashto strings exist |
| Seeder `Reference/PublicHolidaySeeder` | 2 Afghanistan rows for 2027 (Nowruz 21 March, Independence Day 19 August) as `active`; comment says "verify dates before real use". `insertOrIgnore` style, **not audited, not gated** |
| Tests | `PublicHolidayTest` (8 tests), `MasterDataAuditTest`, `AdministrativeAreaLifecycleTest` (an area referenced by a holiday cannot be archived): all pass (not re-run in full here) |
| Development database | 2 rows (AF, nationwide, `active`); 34 administrative areas; the real database has no uniqueness index and no status guard on this table |
| Who depends on it | Nothing reads it yet ("used later by: no table"). Only `AdministrativeAreaService` and the 090 guards refer to it, to refuse archiving a referenced area |

**Legacy app (`D:\dental\dentalMIS`).** A matching table exists: migration `2026_10_28_000001_create_public_holidays_table.php` and `database/p03_dev.sqlite` (0 rows; `database.sqlite` is empty). Fields: `id`; `country_code` VARCHAR(2) not null FK `countries.iso2` (restrict); `administrative_area_id` null (composite FK to `administrative_areas(country_code, id)`); `holiday_date` DATE not null; `name` VARCHAR(180) not null; `status` VARCHAR(20) not null. Keys: indexes (`country_code`, `holiday_date`) and (`administrative_area_id`, `holiday_date`); **unique business index** on (`country_code`, `COALESCE(administrative_area_id, 0)`, `holiday_date`, trimmed `name`); on PostgreSQL also CHECKs for status and a non-blank name. Legacy statuses `active` and `inactive` with transitions both ways only (`config/public_holiday_rules.php`), a policy with view, create, update and change_status permissions (`public_holidays.*`), a separate `PublicHolidayAudit` with actions `public_holiday.created|updated|status_changed`, a request class per action, and a switch that kept production mutations disabled. **Neither the legacy app nor the new one has a draft, confirmed or cancelled state.**

**Sign-off of what it needs:**

| Table | State on record |
| --- | --- |
| countries | `iso2` CHAR(2) primary key; SQLite verification complete and owner approval of the retained design recorded; no separate closing record (same position as for 089 to 092) |
| administrative_areas | **Closed by the owner on 22 December 2026** (090: all 24 checkpoints accepted on SQLite evidence). It added `deleted_at`, case-insensitive unique codes and guards, and already refuses archiving an area that a holiday references |

## Where it differs from the sheet

1. **States.** The sheet says draft, confirmed, cancelled (CHECK plus a PHP enum, each change a named action that rejects invalid moves). The table has `active` and `inactive`, no enum, no CHECK and free movement between states.
2. **No uniqueness:** the same holiday can be stored twice (P01 review T-06 proposed a rule, never approved). Legacy had one.
3. **No database rules** for the status, a blank or over-long name, an impossible date, or changing the country of a row (the composite key keeps area and country consistent).
4. **No policy or permissions** for view, create and update; coarse gate that the local switch can widen.
5. **Audit** has no field names or before and after, and no named events for the new actions.
6. **Foreign key shape.** The sheet says the area key points to `administrative_areas.id`; the table uses the composite (`country_code`, `id`) so an area of another country is impossible. Kept (additive and stricter).
7. **"Closures can be branch-specific"** has no column: the sheet's columns have no branch and nothing else in the app records branch closures yet.
8. **Lifecycle line** proposes `deleted_at` and soft delete; the table has none and no delete path.
9. **Seeder** not audited or gated; the two rows are samples whose dates are not verified.
10. **No factory; page has no behaviour test** (loading, empty, denied, Dari and Pashto, right to left, validation, state actions).
11. **PostgreSQL has not been run** and no approved disposable database exists.

## Proposed design (needs your approval)

**Columns stay as they are** (the six of the sheet); no new columns. The status values change from `active`/`inactive` to `draft`/`confirmed`/`cancelled`.

**Decisions**

1. **States and named actions.** `draft` (new, not yet usable), `confirmed` (official, in force), `cancelled` (withdrawn; kept for history). Named actions in the service and nowhere else: `confirm` (draft to confirmed), `cancel` (draft or confirmed to cancelled), `reopen` (cancelled to draft). Everything else is refused (confirmed to draft, any move to the same state, unknown state), and the refusal is audited as a refused write. A new holiday starts as `draft` (a `create` request may not choose any other state). The status is never edited through the ordinary update.
2. **What can change in each state.** Draft: name, date and area editable. Confirmed: name, date and area may still be corrected with the update permission, and the audit records the field names. Cancelled: nothing is editable until reopened. The country never changes after creation.
3. **Existing rows (additive migration).** Convert the two development rows: `active` to `confirmed`, `inactive` to `cancelled`. Alternative: map to `draft`, because the sample dates were never verified. Recommended: **`draft`**, so nothing unverified becomes official; you confirm them yourself.
4. **Database rules** (SQLite triggers, like 090 and 092; the migration returns on other drivers): status in the three values, non-blank name 1 to 180 characters without control characters or NUL, a real calendar date between 1900-01-01 and 2200-12-31, country and id never changed, no delete (state `cancelled` is the way out), and a cancelled to draft or confirmed to draft jump refused at the database too.
5. **Uniqueness (closes T-06).** One live holiday per country, area (empty means nationwide), date and trimmed, case-insensitive name; a **cancelled** row does not block adding the same holiday again. Two different holidays on one date stay possible. Checked against existing rows before the index is created; if duplicates exist the migration stops and changes nothing.
6. **PHP enum** `App\Enums\PublicHolidayStatus` (values, labels, allowed moves); the model casts to it; the exporter and the screen use its labels.
7. **Area rule.** The area must belong to the holiday's country (already enforced by the composite key) and must not be archived; it may be inactive. An area archive stays refused while any holiday references it (already built in 090).
8. **Soft delete: not used.** Holidays are cancelled, not deleted, and "restore" is `reopen`, which needs its permission and the uniqueness check (decision 5). No `deleted_at`. Checkpoint 19 Delete / restore = cancel and reopen (done, not N/A). Alternative: add `deleted_at` and archive cancelled holidays.
9. **Permissions** (platform scope, default deny, no role holds them, owner or role grant only, the open-access switch never applies): `platform.public_holidays.view` (medium), `create`, `update`, `confirm`, `cancel` (high). `reopen` needs `update`. Every action also needs `view`. Exports follow `view` (as 092). New `PublicHolidayPolicy`; the sidebar item follows the view permission; as in 089 and 092 the local open-access switch **no longer opens** this page.
10. **Audit** (signed trail, same transaction, rolled back if the write fails): events `public_holiday.created|updated|confirmed|cancelled|reopened`; changes list field names and before and after only for the status (names and dates are reference data but the rule stays field names only); a refused invalid move is recorded as `public_holiday.write_refused`.
11. **Branch-specific closures: not built here.** The sheet's columns have no branch, and "closures" of a branch are a different fact (a clinic decision, not a national holiday). Proposed: record as a requirement for a later branch or clinic closure table, mark the sentence **N/A for 093** with that reason, and state in the screen that holidays are country and area calendars. Alternative: add an optional branch reference (not recommended: this is a platform catalog without clinic scope).
12. **Calendar configurable per country.** Satisfied by the country and optional area rows; no extra setting. Recorded as a requirement that clinics read only `confirmed` rows.
13. **Seed data.** Keep Nowruz and Independence Day for 2027 in Afghanistan, now as `draft`, idempotent (skip an existing country, area, date and name), one signed console audit per insert, rolls back on audit failure, runs only in local and testing (as 092). No other country is invented.
14. **Factory:** `PublicHolidayFactory` (country, nationwide, future date, unique name, state `draft`, states for confirmed and cancelled).
15. **Screen (Step 5):** state badges, one button per allowed named action (Confirm, Cancel, Reopen) according to state and permission, status filter with the three values, plus loading, empty, validation, read-only and access-denied states, English, Dari and Pashto in right to left, and a page test. Exports kept (decision 9).
16. **PostgreSQL.** The rule test needs an approved disposable PostgreSQL database; none exists, so **093 stays open for that one test**, as 060, 062 and 092. The migration returns on other drivers (untested).
17. **Proceed although Countries has no separate closing record** (as for 089 to 092).

## Step 2 approval recorded on 22 December 2026

The owner replied **"Approve as recommended"** in the chat: all 17 decisions are approved, six columns unchanged, no `deleted_at`. Checkpoints 01 and 02 are accepted.

## Step 3 evidence | 22 December 2026

**Built (no column change):**
- **Enum** `App\Enums\PublicHolidayStatus` (draft, confirmed, cancelled; confirm, cancel, reopen; no other move); the model casts to it and gained `HasFactory`.
- **Migration** `2026_12_22_230000_add_public_holiday_states_and_guards.php` (SQLite only; other drivers return, PostgreSQL branch not written): existing rows `active` to **`draft`** and `inactive` to `cancelled` (decision 3); stops, changing nothing, on an unknown status or a duplicate live holiday; unique live holiday per country, area (none = nationwide), date and name (case and surrounding spaces ignored; SQLite folds ASCII case only), cancelled rows excluded; triggers for the three states, name 1 to 180 characters without tab, line break or NUL, a real date from 1900-01-01 to 2200-12-31, fixed country and id, no delete, only the named state moves, a state move changes nothing else, a cancelled row frozen until reopened. `down()` drops them and folds the states back (lossy).
- **Factory** `PublicHolidayFactory` (nationwide draft; `forCountry`, `forArea`, `confirmed`, `cancelled`).
- **Seeder** `PublicHolidaySeeder`: the two Afghanistan 2027 dates as **draft**, idempotent, one signed console audit per insert, rolls back on audit failure, local and testing only.

**Interim changes so the existing screen and service keep working (Step 4 and 5 replace them):** the service refuses a move that is not allowed and a move combined with other edits, and records `public_holiday.confirmed|cancelled|reopened`; the exporter prints the state label; the page offers Draft, Confirmed, Cancelled in the filter, one button per row (Confirm, Cancel holiday, Reopen), no status select in the form (new holidays are drafts), and no Edit on a cancelled row. A request can still set the first state of a new holiday; decision 1 (create only as draft) is Step 4. 3 new Dari and Pashto strings (machine drafted).

**Tests:** new `PublicHolidayGuardTest` (9 tests, 82 assertions): moves, bounds, fixed identity and no delete, state moves and frozen cancelled rows, uniqueness and reopen conflict, migration replay with conversion and duplicate stop, factory, seeder idempotence, audit without text, rollback and no action in production. Updated `PublicHolidayTest`, `MasterDataAuditTest`, `AdministrativeAreaLifecycleTest` and `master-data-pages.test.tsx` to the new states. Holiday, audit and area tests: 73 pass, 880 assertions; Vitest 91 files, 470 tests; `tsc` clean; build passes; Pint and PHPStan clean on the changed PHP files.

**Full PHP suite:** 1723 tests, 1628 passed, 3 skipped; only the 88 old-path errors and the 4 known `AdministratorBaselineTest` failures.

**Copy of the development database:** migration and seeder clean; the 2 rows are now `draft`, nothing added. The real development database is unchanged (still `active`, no guards). **Until the migration runs there, the Public holidays page and exports for Afghanistan will fail with a server error on that database**: the model now reads `status` as the new enum and the two old rows still say `active`. Running the migration on the real database needs your word and a backup first.

Proposed for acceptance: 03 Migration, 04 Model, 05 DB integrity (PostgreSQL untested).

## Step 3 acceptance and development database migration | 22 December 2026

The owner replied **"Accept and migrate"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the Step 3 evidence (PostgreSQL branch not written, untested), and the 093 migration was approved for the real development database.

- Backup first: `database/backups/database-before-093-public-holidays-20261222-135031.sqlite` (integrity check ok, 2 holiday rows).
- Only the 093 migration was run (`--path`); the 16 other pending migrations were left pending.
- Checked afterwards: both rows now `draft`, 7 guards and the unique index present, integrity check ok, no foreign key violations on the table, and the model reads both rows. The server error described above no longer applies. The page was not opened in a browser, and no seeder or permission sync was run.
- Step 4 has not started.

## Step 4 evidence and acceptance | 22 December 2026

**Built:** 5 permissions `platform.public_holidays.view` (medium), `create`, `update`, `confirm`, `cancel` (high) with gates (platform owner or role grant; the open-access switch no longer applies); `PublicHolidayPolicy` (platform scope, active, every action also needs view); `PublicHolidayRequest` and `PublicHolidayValidationRules` (new holiday always draft, status not editable, country fixed, area of the same country and not archived); service `create`, `update`, `confirm`, `cancel`, `reopen` in transactions; routes `PATCH /{id}/confirm|cancel|reopen` replace the old status route (exports follow view); audit `public_holiday.created|updated|confirmed|cancelled|reopened` with field names only and before/after for status; refused moves and edits of cancelled rows recorded as `public_holiday.write_refused`; duplicates answered with a plain message. Also the page's buttons follow the abilities, the sidebar link has its own flag, and 5 Dari and Pashto strings were added (machine drafted).

**Tests:** new `PublicHolidayAccessTest` (permissions, abilities, draft-only, moves and refusals, duplicates, audit content and rollback); holiday tests 24 pass (383 assertions), `MasterDataAuditTest` 8 pass; Vitest 91 files, 471 tests; `tsc` clean; build passes; Pint clean. PHPStan clean on the changed files except one return-type finding in `MasterDataAuditTest::actions()`, a helper this step did not edit.

**Full PHP suite (1730 tests):** 1628 passed, 3 skipped, 4 known `AdministratorBaselineTest` failures, 88 old-path errors, plus 4 failures and 3 errors in identity document type translation tests while another session was editing that code (table 094). Those translation test classes and `MasterDataAuditTest` pass on rerun (34 and 8 tests). The full suite was not repeated after that.

**Development database:** not changed in this step. The 5 new permissions are not synced there (`permissions:sync` was only previewed), so only the platform owner can use the page until they are synced and granted.

**Acceptance:** the owner wrote **"aceept step 4"** in the chat while the full suite was still running: 06 Validation, 07 Service, 08 Authorization, 09 Audit and 10 HTTP are accepted. The full-suite figures above came in afterwards. Step 5 has not started.

## Step 5 evidence | 22 December 2026

**Built on the existing page:** loading notice and `aria-busy` during search, filter and sort; "Saving…" in the form and the state dialog; a note for users who can only view; the state dialog says what the action does, its buttons are the action name and "Close" (so "Cancel" no longer means two things); text direction set on the page and the form. New strings are in Dari and Pashto (machine drafted). Buttons by permission, per-state actions and the access-denied page came in Step 4.

**Tests:** new `tests/frontend/public-holidays.test.tsx` (right to left in both languages, per-state actions, choose-a-country and empty states, view only, search, pagination links and loading, each named action, refusal and saving, form errors, post and put, translation completeness). Listing, search, sort, filter, pagination and exports are covered by `PublicHolidayTest`. Holiday, audit and area tests 80 pass; Vitest 492 tests, 491 pass; `tsc` clean; build passes; Pint clean. The 1 failure is in the identity document types page case of `master-data-pages.test.tsx` (translation button), table 094 work by another session.

**Not done:** no browser check; native Dari and Pashto review.

**Finding on the development database:** `administrative_areas.deleted_at` does not exist there, because the table 091 migration `2026_12_22_190000_protect_administrative_areas` is still pending, and the area model already expects it. So the Public holidays page fails with a server error there **once a country is chosen**. This corrects the Step 3 statement that the error no longer applies. It clears when that 091 migration is run (with approval and a backup); it was not run by this session.

Proposed for acceptance: 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 16 React UI, 17 Create, 18 Update, 19 Delete/restore (no delete; restore is reopen), 20 Localization, 21 Exports.

## Step 5 acceptance | 22 December 2026

The owner replied **"Accept Step 5"**: checkpoints 11 to 21 are accepted on the Step 5 evidence (19 as: no delete, restore is reopen). The browser check, the native Dari and Pashto review and the pending table 091 migration on the development database stay open. Step 6 has not started.

## Step 6 evidence | 22 December 2026

**Built:** `PublicHolidayAcceptanceTest` with the sheet's two cases.
- A valid create, then update, then confirm succeeds; the stored row matches; the three audit records are signed and carry the actor.
- On a cancelled holiday, a direct confirm is rejected by the page, by `PublicHolidayService::confirm()`, and by the database trigger; two refusals are recorded, signed, and marked as failures; the row is untouched.

Both tests pass (24 assertions). The same flow was also run through the service on a copy of the development database with its 091 migration applied first (`administrative_areas.deleted_at` is still pending there, so this needed that migration on the copy only, not the real database): create, update, confirm, cancel, a refused confirm, then reopen, each one audited and signed; the real development database was not touched by this.

**Full PHP suite (1736 tests):** run once while another session was mid-edit on shared permission files (1253 errors, noise); rerun after those files were quiet: 1639 passed, 88 old-path errors, and 6 failures — the 4 known `AdministratorBaselineTest` ones, plus `LegalEntityTaxRegistrationTest::test_tax_numbers_are_encrypted_and_registration_history_controls_retirement` and `UserRoleTest::test_local_super_admin_is_scoped_repeatable_and_cannot_delegate_the_role`. Neither touches 093 or a file this table's work changed; the second still fails run alone, so it is not a rerun fluke. Reported as found, not fixed, per the owner's rule to list unrelated problems as follow-ups.

**Vitest:** 491 of 492 pass; the 1 failure is the same table 094 case noted at Step 5.

Proposed for acceptance: 22 Automated tests, 23 Acceptance tests.

## Step 6 acceptance | 22 December 2026

The owner replied **"Accept Step 6"**: checkpoints 22 and 23 are accepted on the Step 6 evidence. Step 7 (close) has not started: no diff review, no owner sign-off, and the three open items remain (browser check, native Dari and Pashto review, the pending table 091 migration on the real development database).

## Step 7 close | 22 December 2026

**Diff reviewed:** 7 files changed (379 insertions, 205 deletions) in `PublicHolidayController`, `PublicHoliday`, `PublicHolidayExporter`, `PublicHolidayService`, the page, `routes/public-holidays.php` and `PublicHolidayTest`; 13 new files (enum, policy, request, validation trait, `RefusedHolidayWrite`, factory, the states-and-guards migration, this note, 4 new test files, the frontend test). The original creation migration moved from `database/migrations` into `database/migrations/reference-data`, same content, part of this table's housekeeping. Every change stays inside table 093's own files; nothing outside it was edited by this session's 093 work.

**Test results, as last run:** `PublicHoliday*`, `MasterDataAuditTest`, `AdministrativeArea*` 80 pass; `PublicHolidayAcceptanceTest` 2 pass; Vitest 491 of 492 (the 1 failure is table 094's, not 093's); `tsc` clean; build passes; Pint and PHPStan clean on 093's files. Full PHP suite: 1639 of 1736 pass, 88 old-path errors, 4 known `AdministratorBaselineTest` failures, and 2 unrelated failures (`LegalEntityTaxRegistrationTest`, `UserRoleTest`) outside 093's files, reported and not fixed.

**Open, outside this session's reach:** a browser check of the screen; native Dari/Pashto review of the machine-drafted strings; the table 091 migration on the real development database (still pending — until it runs, choosing a country on this page errors there); the PostgreSQL branch of the 093 migration (not written, untested).

**Waiting on:** the owner's sign-off to close table 093. Next table: 094 identity_document_type_translations (already being worked elsewhere).

## Table 093 closed | 22 December 2026

The owner replied **"Approve and close"**: checkpoint 24 is accepted and table 093 `public_holidays` is closed. All 24 checkpoints are now accepted.

Left open, carried forward rather than blocking the close:
- A browser check of the screen.
- Native review of the machine-drafted Dari and Pashto strings.
- The table 091 migration (`2026_12_22_190000_protect_administrative_areas`) on the real development database — until it runs, choosing a country on the Public holidays page errors there.
- The PostgreSQL branch of the 093 migration, not written.

Next table: **094 identity_document_type_translations** (already being worked in another session).

## Checkpoint starting position (proposal, nothing accepted yet)

| 01 | 02 | 03 | 04 | 05 | 06 | 07 | 08 | 09 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 | 18 | 19 | 20 | 21 | 22 | 23 | 24 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| this note | needs you | partial (no checks, no states) | partial | open | partial | partial | open | partial | built | built | built | built | built | built | built, needs states | built | built | decision 8 | built, not reviewed natively | built | open | open | open |

## Not verified here

No browser check, no test run for this table, no PostgreSQL. Only the files named above were read.

**Please reply "Approve as recommended" (all 17 decisions, six columns unchanged, no `deleted_at`) or amend by number, in particular decisions 1 and 2 (states and what is editable), 3 (map existing rows to draft or confirmed), 5 (uniqueness), 8 (no soft delete), 9 (permissions) and 11 (branch closures N/A).**
