# 105 clinic_ui_translation_overrides | Implementation and acceptance review | 23 December 2026

R2.1 / T03 · Clinic and branch localization controls · Closed for SQLite on 23 December 2026

## Inspection

No matching legacy table or fields were found in `D:\dental\dentalMIS`. Searches covered the application, migrations and documentation. Read-only schema checks of `database/database.sqlite` (11 tables) and `database/p03_dev.sqlite` (47 tables) found no clinic UI override table or equivalent by translation key or reviewer field. The latter contains reference and permission/role translations. The legacy report mentioning an English translation override discusses country exports. No live legacy server was inspected.

| Dependency | Written owner acceptance for SQLite |
| --- | --- |
| clinics.id | [5 December 2026](../../P05-module-review.md#L345) |
| locales.code | [7 December 2026](currencies-locales-sqlite-acceptance-2026-12-07.md) |
| users.id | [5 December 2026](../../P03-module-review.md#L1187) |

These decisions cover the SQLite scope. PostgreSQL verification remains separate.

### Existing implementation

- [Create migration](../../database/migrations/clinics/2026_11_29_170000_create_clinic_ui_translation_overrides_table.php) defines all eight requested fields. The primary key is `id` (BIGSERIAL, SQLite INTEGER). Required fields are `clinic_id` BIGINT, `locale_code` VARCHAR(20), `translation_key` VARCHAR(160), `message_text` TEXT, `review_status` VARCHAR(20) and `updated_at` TIMESTAMPTZ (SQLite DATETIME). Only `reviewed_by_user_id` BIGINT permits null. All three foreign keys restrict updates and deletion. The unique clinic/locale/key constraint and clinic/status/id index both lead with clinic_id. Locale and reviewer have separate indexes. No inbound table dependency was found.
- [Model](../../app/Models/Clinics/ClinicUiTranslationOverride.php) has a review version and no created_at. No factory or soft deletes found. [ClinicStructureSeeder](../../database/seeders/Clinics/ClinicStructureSeeder.php#L175) already seeds a pending English welcome message.
- [Routes](../../routes/clinics.php#L355) expose GET, PUT and PATCH review under `/platform/tenants/clinics/{clinic}/ui-translations`. [Controller](../../app/Http/Controllers/Platform/Clinics/ClinicUiTranslationController.php), SaveClinicUiTranslationRequest and ReviewClinicUiTranslationRequest use platform view/edit/review permissions. A single PUT creates or updates. Records are scoped to the clinic in the URL. The current gate does not require the signed-in clinic to match it. No dedicated override policy found.
- [Service](../../app/Services/Clinics/ClinicUiTranslationOverrides.php) locks the clinic in a transaction, checks enabled languages, allowed keys, plain text, length and placeholders, and audits submissions and decisions. Edits reset review. [ClinicUiText](../../app/Services/Clinics/ClinicUiText.php) uses approved text for enabled locales and otherwise falls back to system text.
- [Query](../../app/Services/Clinics/ClinicUiTranslationQuery.php) and [React page](../../resources/js/pages/platform/tenants/clinics/ui-translations/index.tsx) support search, locale/status filters, sorting, 20-row pages, a form, review, validation and empty results. Existing RTL coverage uses a mocked direction.

### Baseline on 23 December 2026

- `php vendor/bin/phpunit --do-not-cache-result --filter ClinicUi` with in-memory SQLite and RefreshDatabase passed 7 tests, 72 assertions including the existing migration, review consistency, audit, fallback and mismatched review ID. This does not establish tenant isolation for a user with permissions.
- `node node_modules/vitest/vitest.mjs run tests/frontend/clinic-ui-translations.test.tsx --no-cache` passed 2 static rendering tests. No browser or PostgreSQL verification.

## Proposal approved on 23 December 2026

1. Keep the existing table, seed, eight fields, indexes and unique identity. Add nullable `deleted_at` in a forward migration and use SoftDeletes. Reserve the clinic/locale/key while archived to prevent duplicates. Add a factory. Verify the migration on in-memory SQLite.
2. Require an authenticated active clinic context and a default-deny policy for Tenant / Clinic Admin. Separate view, create and update rights, retain independent review authority and require explicit delete and restore rights. Apply the same clinic checks on existing paths and service calls. A platform permission alone must not grant access. No bulk permission grants.
3. Audit each change in its transaction with the actor, clinic and override ID. Exclude archived text from normal lists and resolution. Before deletion check dependencies, retention and protected keys. Allow no permanent deletion. Before restoration check authorization, clinic, locale, allowed key, message validity and conflicts. Restore to pending with no reviewer so archived text cannot be published without review.
4. Reuse the list and form. Provide loading and access-denied feedback and authorized archive/restore controls. Verify English, Dari and Pashto including both RTL layouts, validation, empty results, search, filters, sorting and pagination.
5. Test successful audited creates and updates, permission separation, cross-clinic attempts on all actions, review, fallback, deletion, restore conflicts and rollback. Review the scoped diff and report results before requesting final acceptance. Propose 21 Exports as N/A because no export was requested.

## Implementation and verification | 23 December 2026

**Closed for SQLite on 23 December 2026.** The owner wrote **“Accept and close 105”** following the implementation and test report. This accepts checkpoints 03–20 and 22–24 within the scope and limitations recorded below.

| Checkpoints | Evidence reviewed |
| --- | --- |
| 03–05 | [Forward migration](../../database/migrations/clinics/2026_12_23_010500_add_soft_deletes_to_clinic_ui_translation_overrides.php) adds nullable deleted_at and a DELETE trigger. In-memory SQLite preserved an existing row across down/up, refused permanent deletion and refused rollback with archived data. The original FK, unique identity and review checks remain. Added SoftDeletes, a model force-delete guard and a [factory](../../database/factories/Clinics/ClinicUiTranslationOverrideFactory.php). Reused the pending demo seed. |
| 06–10 | [Policy](../../app/Policies/ClinicUiTranslationOverridePolicy.php) checks an effective clinic_admin membership, active clinic, branch and account and explicit clinic.ui_translations grants. View is required, with separate create, update, review, delete and restore permissions. The old platform URLs enforce clinic access as well. The compatibility PUT retains its key-based create or update behavior and checks the corresponding grant. New edits, decisions, archive and restore check the submitted version. The service records signed events with actor, clinic and override ID in the write transaction. The text resolver uses only approved, enabled, unarchived text for an effective clinic member. |
| 11–18 | Clinic management navigation opens `/clinic/{clinic}/ui-translations`. GET supports active or archived lists, escaped key/message search, locale and status filters, sorting and pagination. POST creates and PUT by row ID updates. The React editor fixes the language and key during edits, and displays validation, loading, empty and denied states. |
| 19 | Archive preserves the unique identity and audit history. There are no inbound table dependencies. Unknown keys and [configured protected keys or held IDs](../../config/clinic_ui_retention.php) block archive. Both lists start empty because no specific holds were supplied. Restore validates the version, language, key and text, clears the reviewer and returns to pending. |
| 20 | English source labels and both language catalogs were checked. Headless Chrome rendered the page with test data and existing compiled CSS at 390 and 1280 CSS pixels. Verified LTR English, RTL Dari and Pashto, reversed table columns and no section overflow. This was an isolated rendered-page check, without a live signed-in browser session. |
| 22–23 | [HTTP and database tests](../../tests/Feature/ClinicUiTranslationTest.php), [text resolution](../../tests/Feature/ClinicUiTextTest.php) and [React tests](../../tests/frontend/clinic-ui-translations.test.tsx) cover successful writes, audit attribution, forced audit failure and rollback, scope isolation, mismatched IDs, denied permissions, lifecycle conflicts, filtering, pagination, translated labels and interactions. |
| 24 | Reviewed the scoped diff and new files. Existing unrelated workspace changes were left in place. The owner accepted the review and closed table 105 for SQLite on 23 December 2026. |

### Final checks

- In-memory SQLite passed **24 tests, 373 assertions** across ClinicUiTranslationTest, ClinicUiTextTest, ClinicManagementSelfServiceTest, ClinicSupportedLocaleAcceptanceTest and DemoRoleUsersSeederTest.
- Vitest passed **7 tests** in clinic-ui-translations.test.tsx. The separate temporary Chrome layout test passed and was removed.
- TypeScript `--noEmit`, scoped PHPStan, Pint and the scoped Git whitespace check passed.
- PostgreSQL was not run. No persistent migration, permission sync, role grants, deployment or commit was performed. The new permissions require catalog sync and approved grants in a persistent environment.

## Checkpoints

The owner replied **“Approve as recommended”** on 23 December 2026. Steps 1 and 2 are accepted. Checkpoint 21 is N/A by owner approval because no export was requested. All 23 applicable checkpoints are accepted.

- [x] 01 Inspect
- [x] 02 Approve schema
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP
- [x] 11 Listing
- [x] 12 Search
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- [x] 19 Delete / restore
- [x] 20 Localization
- 21 Exports — N/A (no export requested)
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Work stopped at table 105. Table 106 was not started.
