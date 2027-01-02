# 204 tutorial_step_translations | SQLite acceptance and closure | 2 January 2027

R4.1 · P05 Tenant root and platform onboarding · Working day 377

**Accepted and closed on in-memory SQLite on 2 January 2027.** The owner wrote “Approve 204 as recommended”.

## Evidence

- [Tutorial steps](tutorial-steps-193-step1-inspection-2026-12-31.md) closed on SQLite on 31 December 2026. [Locales](currencies-locales-sqlite-acceptance-2026-12-07.md) received SQLite acceptance on 7 December 2026.
- The [193 migration](../../database/migrations/content/2027_01_01_000300_normalize_tutorial_steps.php) already creates the table, preserves translation IDs and copies the original texts. Read-only inspection of development SQLite found the earlier schema with 12 tutorial_steps rows across three locales, zero blank or null descriptions and no separate translation table. Leave this database unchanged.
- The [model](../../app/Models/Tutorials/TutorialStepTranslation.php), [service](../../app/Services/Tutorials/TutorialStepService.php), [language route](../../routes/tutorials.php), TutorialStepRequest, TutorialStepPolicy, TutorialStepFactory::withLanguage and PlatformContentSeeder already support translation data. The service saves by step and locale under parent permissions with transactional audits. The [React page](../../resources/js/pages/platform/tenants/tutorial-steps/index.tsx) groups languages with search, filters, ordering and pagination. The [guide](../../app/Services/Tutorials/TutorialGuide.php) resolves active translations by exact locale, base and configured fallback.
- No equivalent table or fields were found in accessible legacy application sources, SQL or documentation under D:\dental\dentalMIS. The welcome page links to video tutorials. Read-only schema searches covered database.sqlite, p03_dev.sqlite and four backups. No external database was inspected.

## Approved decisions

1. Reuse the existing id primary key and tutorial_step_id BIGINT FK to tutorial_steps.id for the requested step_id. Keep locale_code VARCHAR(20) referencing locales.code, title VARCHAR(180), restrictive FKs, locale index and unique (tutorial_step_id, locale_code). No duplicate migration or alias column.
2. Require nonblank description TEXT up to 4,000 characters for new and edited translations, including the first language. Preserve nullable historical values from 193. Add SQLite validation triggers for inserts and text changes, align requests, service, dialogs, fixtures and tests. Leave historical blanks untouched until edited.
3. Add a dedicated translation factory and reuse existing multilingual seeds. Add default-deny platform view, create and update permissions and policy alongside parent permissions. Distinguish inserts from edits inside the transaction, including first-language creation. Preserve guide audience rules and audit each change without recording text.
4. Extend the existing admin screen with permission-aware controls, localized validation, busy, empty and denied states. Verify English, Dari and Pashto including RTL. Keep parent archive and authorized restore with conflict checks. Retain translations with the parent and omit independent deletion or restoration.
5. Test the populated upgrade, constraints, duplicate languages, inactive locales, fallback, permission separation, audit rollback, listing and progress compatibility on in-memory SQLite. Review the diff and seek owner acceptance before closing.

## Baseline

The existing TutorialTest suite passed 14 tests with 258 assertions on in-memory SQLite. This baseline covered the previous optional description behavior.

## Implementation and verification

- The [additive migration](../../database/migrations/content/2027_01_02_000600_require_tutorial_translation_descriptions.php) enforces nonblank descriptions on insert and text edit. The original nullable column preserves historical data. The [translation factory](../../database/factories/Tutorials/TutorialStepTranslationFactory.php) and parent factory produce valid descriptions. Existing multilingual seed data is reused.
- The [policy](../../app/Policies/TutorialStepTranslationPolicy.php) requires an active platform user with translation view permission and the relevant action permission. Parent permissions remain necessary. The platform owner has the gates by default. Other administrators need explicit translation grants even if they already manage tutorials. The catalog and role sync definitions were updated without applying them to a persistent database.
- The [service](../../app/Services/Tutorials/TutorialStepService.php) authorizes first-language creation and checks the actual translation inside the transaction for subsequent writes. Creation and update produce separate audit actions keyed by step and locale. Unchanged text produces no extra audit. Admin searches and responses hide translation text without view permission. The audience-facing guide and progress logic are unchanged.
- The [tutorial tests](../../tests/Feature/TutorialTest.php) and onboarding, progress and permission regressions passed 45 tests with 815 assertions. Coverage includes historical nulls introduced after the 193 upgrade, direct SQL validation, independent grants, idempotent edits, audit rollback, inactive locales, fallback, pagination and archive retention.
- The two frontend suites passed 7 tests. A Chrome fixture with simulated Inertia responses checked English, Dari and Pashto at 360 and 1280 pixels, including RTL, read-only and editable dialogs, required descriptions, loading, errors and empty results. TypeScript, Oxlint, targeted PHPStan, PHP syntax and scoped diff checks passed.
- Verification covers in-memory SQLite. No persistent database migration, permission assignment or PostgreSQL verification was performed. Table 205 was left untouched.

## Tracker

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
- N/A 19 Independent delete / restore. Parent archive and authorized restore preserve translations.
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The owner wrote “Accept and close 204 on SQLite.” on 2 January 2027. All 22 applicable checkpoints are closed. Checkpoints 19 and 21 are N/A for the reasons above.
