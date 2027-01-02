# Modules 11–25 | Implementation gaps and remaining work | 2 January 2027

Reviewed the supplied queue against the current working tree, existing acceptance records and read-only development SQLite schema. Counts include all stored rows. They establish presence, not completeness. The inspection changed only this report. No owner status was changed.

## Decisions and priorities

1. **Build 16 before 20.** Neither surface table exists in the source or development database. Agree the surface vocabulary, stable identifiers and retention rules before seeding. Existing teeth and tooth status codes do not cover surfaces.
2. **Protect tax history in 24.** Direct SQL can bypass the service validation. Reproduction and tests are below. Scan existing records for conflicts before adding database guards. Preserve valid historical versions.
3. **Resolve fixed catalogs for 15, 17 and 18 together.** Current tests explicitly protect the fixed set. Recommend retaining those safeguards and accepting controlled, audited imports for exceptional changes if needed. Obtain an explicit exception to the requested CRUD screens or design and test a controlled replacement. Do not enable free editing of canonical tooth identity.
4. **Agree shared translation semantics** for 13, 14, 19, 21, 23 and 25. The primary keys enforce one stored row per parent and locale. A save to an existing language normally edits that row. If duplicate creation must return a validation error, distinguish create from update and test stale submissions. Define whether “default language” means the canonical parent text or a configured locale. Do not assume these are interchangeable.
5. **Keep prior approvals visible.** Countries and currencies already have SQLite acceptance under narrower requirements. Reopen only the requested differences. PostgreSQL and new live browser acceptance were not run.

## Table-by-table results

| No. | Table | SQLite rows | Evidence and remaining work |
|---|---|---:|---|
| 11 | countries | 249 | [SQLite accepted](Dental-MIS-v5.1-CRUD-countries.md#L89). ISO2 PK, nullable unique ISO3, CRUD audits, sort, search, pagination and React exist. [Both download routes](../../routes/countries.php) hit [an unconditional 403](../../app/Http/Middleware/BlockCountryExports.php). PDF/XLSX remain deliberately disabled. Approve access and verify output before enabling. |
| 12 | currencies | 155 | [SQLite accepted as implemented](currencies-locales-sqlite-acceptance-2026-12-07.md). [Validation](../../app/Concerns/CurrencyValidationRules.php#L31) checks three uppercase letters, uniqueness and 0–4 decimal places. It does not validate membership and minor units against a maintained ISO 4217 list. Decide on a reference source, exceptions and changes to units already used in financial history. |
| 13 | country_translations | 747 | Composite key, parent editor, active languages and audit exist. [Resolver](../../app/Services/CatalogTranslations/CatalogTranslations.php#L61) uses exact locale, base language, then canonical name. Confirm the shared translation decisions above. |
| 14 | currency_translations | 465 | Same resolver and [editing service](../../app/Services/CatalogTranslations/CatalogTranslations.php#L113) as countries. Confirm fallback and duplicate-create behavior. These are names, independent of amount precision. |
| 15 | teeth | 52 | [Read-only catalog and translation routes](../../routes/teeth.php). Search and pagination exist. Base create, edit and their audits are unavailable. Resolve the fixed FDI contract before changing it. |
| 16 | tooth_surfaces | Absent | [Prior inspection](Dental-MIS-v5.1-CRUD-inspection.md#L226) confirmed by current search. Implement migration with unique code, model, factory, approved seeds, permissions, validation, transactional audited writes, React list/form/search/paging and duplicate-code tests. |
| 17 | tooth_numbering_systems | 3 | [Fixed codes](../../routes/tooth-numbering-systems.php). Rename and activation are audited, FDI is protected. No create action, search or pagination. Confirm the three-system exception or implement a controlled expansion workflow. |
| 18 | tooth_number_mappings | 156 | All 52 teeth × 3 systems are represented. [Tests](../../tests/Feature/ToothNumberMappingTest.php) protect immutable mappings and read-only listing. No parent-form creation or user creation audit. Resolve the fixed mapping contract. |
| 19 | tooth_translations | 104 | 52 Dari and 52 Pashto rows. [Audited editing](../../app/Services/Teeth/DentalCatalogTranslations.php) exists. [Query](../../app/Services/Teeth/ToothQuery.php#L19) uses exact locale, then UI falls back to tooth name. Test inactive locale reads and configured fallback if required. |
| 20 | tooth_surface_translations | Absent | Blocked by 16. Add surface_id and locale_code composite key, FKs, active-language validation, parent editor, audited writes and duplicate/fallback tests after the parent exists. |
| 21 | tooth_numbering_system_translations | 6 | Three rows each for Dari and Pashto. [Exact-locale lookup](../../app/Models/Teeth/ToothNumberingSystem.php#L24) with canonical name fallback. Same write and fallback decisions as 19. |
| 22 | license_types | 3 | CRUD, audit and country-leading index exist. [Uniqueness is per country](../../database/migrations/reference-data/2026_11_22_000008_create_license_types_table.php#L21). The [service test](../../tests/Feature/LicenseTypeServiceTest.php#L81) allows reuse elsewhere. Confirm this matches “unique code” before imposing global uniqueness. |
| 23 | license_type_translations | 9 | [Parent editor service](../../app/Services/CatalogTranslations/TypeTranslations.php) supports localized names and help text, active languages and audit. Exact then base locale, otherwise parent text. Confirm shared decisions. |
| 24 | tax_codes | 2 | [Service](../../app/Services/TaxCodes/TaxCodeService.php#L146) blocks overlap for a country and code. Version key is country, code, start date. [Invoice item service](../../app/Services/Finance/InvoiceItemService.php#L273) uses the applicable version and snapshots tax amounts. Preserve country-specific versioning. Resolve database enforcement and specify any required jurisdiction rules beyond active country, dates and general rate bounds. |
| 25 | tax_code_translations | 6 | [Version-specific translation tests](../../tests/Feature/TaxCodeTranslationTest.php) cover edits, fallback, removal, copying into new versions and ended records. Confirm shared decisions and retain historical text. |

## Reproduced database issue

Loaded only the tax_codes table and index definitions from development SQLite into a new in-memory database with foreign keys enabled and one synthetic parent country. No live rows were copied or changed. The [migration](../../database/migrations/reference-data/2026_11_22_000011_create_tax_codes_table.php) does not give SQLite equivalent date/rate checks.

| Synthetic direct insert | Observed |
|---|---|
| BASE at 10% for all of 2026, then BASE at 5% for February–March within that year | Both accepted |
| DATE from 1 June to 1 May 2026 | Accepted |
| RATE at 150% | Accepted |

Add insert and update checks, exclude the current row on update, and test open-ended and touching periods. Test concurrent writers on the intended deployment engine. The normal application path already rejects these cases. No evidence of actual invalid production rows was collected.

## Verification

- 25 selected PHP test classes passed 213 tests and 2,621 assertions on in-memory SQLite. The shared ReferenceTranslationAcceptanceTest run passed 30 more tests and 210 assertions across five parent types, including identity document types outside this list. Combined runs passed 243 tests and 2,831 assertions.
- Six Vitest files ran 41 tests. 40 passed. The failure was [the identity-document translation assertion](../../tests/frontend/master-data-pages.test.tsx#L296) outside 11–25. The fixture passes canManageTranslations, while the [page](../../resources/js/pages/platform/master-data/identity-document-types/index.tsx#L205) checks translationData and abilities. Update the fixture and verify both permission states separately. Excluding that three-test group gave 38 passes and 3 filtered tests. Four Node country query tests also passed.
- No persistent migrations, catalog edits, permission changes, browser sessions or PostgreSQL checks were performed. Passing tests establish the current contracts, including deliberate read-only behavior.

### Reproduce the checks in PowerShell

```powershell
$env:APP_ENV='testing'; $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; $env:DB_URL=''; php vendor/bin/phpunit --do-not-cache-result tests/Feature/CountryHttpTest.php tests/Feature/CountryQueryServiceTest.php tests/Feature/CountrySchemaTest.php tests/Feature/CountryServiceTest.php tests/Feature/CurrencyFallbackTest.php tests/Feature/CurrencyHttpTest.php tests/Feature/CurrencySchemaTest.php tests/Feature/CurrencyServiceTest.php tests/Feature/CurrencyValidationTest.php tests/Feature/CatalogTranslationTest.php tests/Feature/MasterDataAuditTest.php tests/Feature/LicenseTypeHttpTest.php tests/Feature/LicenseTypeSchemaTest.php tests/Feature/LicenseTypeServiceTest.php tests/Feature/LicenseTypeTranslationTest.php tests/Feature/TaxCodeHttpTest.php tests/Feature/TaxCodeSchemaTest.php tests/Feature/TaxCodeServiceTest.php tests/Feature/TaxCodeTranslationTest.php tests/Feature/ToothCatalogTest.php tests/Feature/ToothTranslationTest.php tests/Feature/ToothNumberMappingTest.php tests/Feature/ToothNumberingTest.php tests/Feature/ToothNumberingManagementTest.php tests/Feature/ToothNumberingSystemTranslationTest.php
$env:APP_ENV='testing'; $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; $env:DB_URL=''; php vendor/bin/phpunit --do-not-cache-result tests/Feature/ReferenceTranslationAcceptanceTest.php
node node_modules/vitest/vitest.mjs run --no-cache tests/frontend/catalog-translation-dialogs.test.tsx tests/frontend/master-data-pages.test.tsx tests/frontend/tooth-numbering-systems.test.tsx tests/frontend/tooth-number-mappings.test.tsx tests/frontend/teeth.test.tsx tests/frontend/reference-translation-interactions.test.tsx
node --test tests/frontend/countries-query.test.mjs
```
