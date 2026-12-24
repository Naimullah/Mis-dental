# 091 administrative_area_translations | 22 December 2026

R2.1 | P01 Global countries, currencies, locale & jurisdiction catalog | Mutable

**Closed by owner on 22 December 2026.**

## Inspection and approval

- The [original migration](../../database/migrations/reference-data/2026_11_22_000007_create_administrative_area_translations_table.php) defines area_id BIGINT and locale_code VARCHAR(20) as a composite primary key, restrictive foreign keys to administrative_areas.id and locales.code, display_name VARCHAR(180) and a locale index. A later migration adds deleted_at. The read-only catalog check counted 34 English and 34 Dari rows.
- The scoped model, AdministrativeAreaTranslationService, PUT route, area editor fields and province seeder already exist. The original form resubmitted every language and treated a blank name as removal. The original service could revive a removed key as a creation. Parent authorization alone controlled access.
- Neither SQLite catalog in D:\dental\dentalMIS contains this table. No legacy creation migration was found. The legacy AdministrativeAreaTranslationData compatibility helper and AdministrativeAreaTranslationTest fixture describe area_id, locale_code (20) and display_name (180), keyed by area and locale. There are no deployed legacy rows to map in those files.
- [Administrative areas](administrative-areas-090-step1-inspection-2026-12-22.md) closed on 22 December. [Locales](currencies-locales-sqlite-acceptance-2026-12-07.md) received SQLite acceptance on 7 December. PostgreSQL acceptance remains open.

The owner replied “Approve 01–02 as proposed. Proceed with implementation and testing.” on 22 December. Approved scope includes additive SQLite guards, a factory, separate permissions with the existing parent checks, signed changes, explicit removal and checked restoration, stale and duplicate rejection, and EN/Dari/Pashto checks inside the parent form. The owner selected the country default after the requested locale and base language, then the app fallback and canonical name.

## Implementation and review

- The [follow-up migration](../../database/migrations/reference-data/2026_12_22_200000_protect_administrative_area_translations.php) preserves the composite key, both foreign keys, the locale index and all existing fields. It adds case-insensitive language uniqueness within each area. SQLite guards reject invalid names, hard deletion, replacement, re-keying and changes to a retained name during removal or restore.
- The [model](../../app/Models/AdministrativeAreas/AdministrativeAreaTranslation.php) keeps HidesRemoved for the composite key and adds the locale relation, date cast and [factory](../../database/factories/AdministrativeAreas/AdministrativeAreaTranslationFactory.php). The province seeder initializes 34 English and 34 Dari names. Replays preserve changed and removed names.
- [AdministrativeAreaTranslationPolicy](../../app/Policies/AdministrativeAreaTranslationPolicy.php) uses platform.administrative_area_translations.view, create and update. Viewing raw names requires area view and translation view. Writes also require parent update and the corresponding translation grant. Removal and restore use update. The existing active platform owner retains access. No automatic role grants were added.
- [The Form Request](../../app/Http/Requests/AdministrativeAreaTranslationRequest.php) and [transactional service](../../app/Services/AdministrativeAreas/AdministrativeAreaTranslationService.php) validate changed languages, safe normalized Unicode, length, active languages, duplicate keys and expected names. The service checks the current row and removal state, locks the parent and writes a signed event and signed before/after details for each change. Errors roll back the batch.
- The original PUT endpoint now accepts a list of changes under translations. Each entry supplies locale_code and action. Create and update send display_name. Update, remove and restore send expected_name. Callers using the old language-to-name map must use the new list. An empty name does not authorize removal.
- [The parent editor](../../resources/js/components/administrative-areas/translation-fields.tsx) supports per-language direction, validation, read-only and denied access, empty and saving states, removal, undo and restoration. Only changes are submitted. Parent listings still show resolved names. Raw translation payloads and translation search require translation view.
- [Name resolution](../../app/Models/AdministrativeAreas/AdministrativeArea.php) uses the requested locale, its base language, the enabled country default, the configured application fallback, then canonical_name. Removed and disabled names are skipped. The previous regression expecting no default-language fallback was updated to reflect owner approval.
- Reviewed the targeted application, permission, translation and test changes. LocaleQueryTest had seven errors from a stale migration path. Its require now uses migrations/reference-data and the assertions are unchanged.

## Verification on 22 December 2026

- PHPUnit passed 181 tests and 2,911 assertions on in-memory SQLite across areas, translations, locale and country-language behavior, audit, permission catalog, holidays, addresses and patient registry. The [seven dedicated tests](../../tests/Feature/AdministrativeAreaTranslationTest.php) passed independently with 139 assertions.
- Acceptance cases covered create, update, removal and restore signatures, duplicates, stale edits, disabled and unknown locales, unsafe Unicode, rollback on audit failure, hidden raw names, archived parents, missing-name fallback, migration replay and idempotent seeding.
- Vitest passed 37 tests across [translation fields](../../tests/frontend/area-translations.test.tsx), the parent editor and master-data pages. All 19 checked translation keys were present in Dari and Pashto.
- Headless Edge used the actual parent dialogs and synthetic Inertia data. English LTR and Dari RTL passed at 1,250 px and Pashto RTL at 504 px, including field language, direction, overflow and staged remove, undo and restore. HTTP writes were exercised separately.
- PHPStan and Pint passed on 14 targeted PHP files. TypeScript, targeted frontend lint, syntax and whitespace checks passed. There was no persistent migration, seeding or permission sync, no PostgreSQL verification and no native-language review.

## Checkpoints

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | N/A 11 Listing | N/A 12 Search

N/A 13 Sorting | N/A 14 Filtering | N/A 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore (explicit removal and restore) | [x] 20 Localization

N/A 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

The approved N/A reasons for 11–15 and 21 are that translation fields belong to the area form. There is no separate collection, list, search, sorting, filtering, pagination or export for this table. The parent catalog retains its own controls and exports.

## Owner sign-off | 22 December 2026

The owner wrote “Accept the evidence and N/A reasons, close 091, and stop before 092.”

All 24 checkpoints are resolved with 18 accepted and six approved N/A. Table 091 is closed on the SQLite evidence above. Work stopped before table 092, identity_document_types.
