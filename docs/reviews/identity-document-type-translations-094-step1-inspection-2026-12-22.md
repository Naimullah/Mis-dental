# 094 identity_document_type_translations | 22 December 2026

R2.1 | P02 Global/localized reference translations | Mutable | SQLite

## Inspection and scope

The legacy migration `dentalMIS/database/migrations/2026_11_08_180000_create_identity_document_type_translations_table.php` defines required document_type_id BIGINT and locale_code VARCHAR(20) as a composite primary key with restrictive foreign keys to identity_document_types.id and locales.code, required display_name VARCHAR(160) and optional help_text TEXT limited to 4,000 characters. The legacy p03_dev.sqlite has those fields and zero rows. The legacy database.sqlite lacks the table.

The new app already has the [creation migration](../../database/migrations/reference-data/2026_11_22_000015_create_identity_document_type_translations_table.php), a locale index, later name checks and deleted_at, a scoped pivot, and a parent seeder. Local SQLite has three active names in each of en, fa-AF and ps-AF. No table references this translation key. The parent PUT route, shared TypeTranslations service and separate translation dialog allowed implicit overwrite and restore. The shared service omitted default language fallback. The existing IdentityDocumentTypeTranslationTest and ReferenceTranslationAcceptanceTest passed 31 tests and 262 assertions in memory before changes.

[Parent 092](identity-document-types-092-step1-inspection-2026-12-22.md) has 01–23 accepted and 24 open. [Locales](currencies-locales-sqlite-acceptance-2026-12-07.md) received SQLite acceptance on 7 December. PostgreSQL verification remains outstanding for both.

The owner replied “Approve 01–02 and proceed with implementation and testing on SQLite” on 22 December 2026. Scope includes additive SQLite guards, a factory, seed audit, separate permissions, explicit removal and checked restoration replacing P02 clear-to-remove for this table, parent form fields, requested/base/country default/app fallback/canonical ordering and RTL tests. Final sign-off remains separate.

## Implementation and review

- **03–05** The [follow-up migration](../../database/migrations/reference-data/2026_12_22_233000_protect_identity_document_type_translations.php) leaves the columns, composite key, restrictive foreign keys, existing name rules and locale index in place. A case-insensitive unique index includes removed pairs. SQLite triggers prevent key changes, replacement, physical deletion, invalid names, help over 4,000 characters and edits to retained content during removal or restoration. The [pivot](../../app/Models/IdentityDocumentTypes/IdentityDocumentTypeTranslation.php) keeps HidesRemoved, adds relations and a date cast, and has a [factory](../../database/factories/IdentityDocumentTypes/IdentityDocumentTypeTranslationFactory.php). Local/testing seeds skip inactive languages and preserve edited and removed rows. Each inserted translation has a signed console event without text.
- **06–10** The [policy](../../app/Policies/IdentityDocumentTypeTranslationPolicy.php) requires active platform parent view and `platform.identity_document_type_translations.view` to see translations. Changes also require parent update and the corresponding translation create or update permission. The platform owner retains access. No automatic role grants. The [service](../../app/Services/IdentityDocumentTypes/IdentityDocumentTypeTranslationService.php) verifies permissions and active locales, checks conflicts under lock and records signed before/after details. Parent form writes and translation changes share a transaction. The dedicated PUT route remains available. HTTP refusals are audited for both paths.
- **HTTP compatibility** Clients must send a list of changes under `translations` instead of a locale map. Each change includes `locale_code` and `action` (create, update, remove or restore). Create and update send `display_name` and optional `help_text`. Other than creation, send `expected_name` and the existing `expected_help` (defaults to null). Empty names cannot delete data. A removed pair stays reserved. Removal and restore use update permission. No separate protected translation codes or dependent tables were identified. Parent identity and patient documents stay unchanged.
- **11–15 and 21** The parent document types page retains its listing, search, sort, filtering, pagination and PDF/XLSX exports. No separate catalog or report. Resolved display names and help come from the same active row in the approved order. The parent name is the final fallback.
- **16–20** [Embedded fields](../../resources/js/components/identity-document-types/translation-fields.tsx) show localized labels, per-language direction, validation, empty, loading, saving, denied and read-only states. Only changed languages are posted. Removing and restoring require an explicit selection followed by saving. Undo cancels the selection. The original values used for conflict checks survive validation redirects.

## Verification on 22 December 2026

- **22–23** Focused PHPUnit in-memory SQLite run passed 99 tests and 1,048 assertions. The seven IdentityDocumentType suites ran with ReferenceTranslationAcceptanceTest, MasterDataAuditTest, LicenseTypeTranslationTest and TaxCodeTranslationTest. [Translation acceptance cases](../../tests/Feature/IdentityDocumentTypeTranslationTest.php) cover signed creation, edit, removal and restore, duplicates, disabled and unknown locales, stale values, rollback, defaults, direct SQL guards, factory relations and migration replay. Shared tests include rollback on audit failure. One missed direct refusal audit surfaced during development and passed after the fix.
- Frontend tests passed 21 cases across [identity document types](../../tests/frontend/identity-document-types.test.tsx) and reference translation interactions. The regression test keeps the original name and help when server props refresh during editing.
- TypeScript `tsc --noEmit` passed. Headless Edge rendered the actual React form with synthetic Inertia data and application CSS in en, fa-AF and ps-AF at 1,250 px and 504 px. All six layout checks passed for form direction, six input directions and horizontal fit. PHP tests exercised HTTP separately.
- Reviewed the scoped diff and new files. The scoped tracked diff passed `git diff --check`. The workspace already included unrelated changes and migration moves. No persistent database migration, deployment, PostgreSQL run, full repository suite or native language review was performed.

## Sign-off

The implementation and tests are ready for owner review. Checkpoints 03–24 remain pending. No checkpoint is proposed as N/A. Table 095 is outside this review.

## Owner tracker

[x] 01 Inspect | [x] 02 Approve schema | [ ] 03 Migration | [ ] 04 Model

[ ] 05 DB integrity | [ ] 06 Validation | [ ] 07 Service | [ ] 08 Authorization

[ ] 09 Audit | [ ] 10 HTTP | [ ] 11 Listing | [ ] 12 Search

[ ] 13 Sorting | [ ] 14 Filtering | [ ] 15 Pagination | [ ] 16 React UI

[ ] 17 Create | [ ] 18 Update | [ ] 19 Delete / restore | [ ] 20 Localization

[ ] 21 Exports | [ ] 22 Automated tests | [ ] 23 Acceptance tests | [ ] 24 Close
