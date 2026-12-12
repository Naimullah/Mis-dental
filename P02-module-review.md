# P02 global and localized reference translations review

**Platform / System Admin · 1 December 2026**

Reviewed the working tree at `bb9a66b`, including existing local changes. Findings and test results apply to this checkout. `country_locales` is a separate P01 country/language configuration table and is outside this review.

## A. Module status summary

| Table | Verified steps | Remaining steps | Progress | Status |
| --- | ---: | ---: | ---: | --- |
| P02.01 `country_translations` | 19 | 4 | 82.6% | Content, UI checks and acceptance open |
| P02.02 `currency_translations` | 19 | 4 | 82.6% | Content, UI checks and acceptance open |
| P02.03 `license_type_translations` | 19 | 4 | 82.6% | Content, UI checks and acceptance open |
| P02.04 `identity_document_type_translations` | 19 | 4 | 82.6% | Content, UI checks and acceptance open |
| P02.05 `tax_code_translations` | 19 | 4 | 82.6% | Content, UI checks and acceptance open |

## B. Individual table assessments

### Schema comparison and unresolved references

The P02 entries in the local v5.1 sequenced roadmap list the same five tables and column names as this checkout. They also explicitly list competing code and ID references. The roadmap labels these entries proposed, so it establishes the conflict but does not establish an approved key choice or detailed SQL contract. The companion four-portals roadmap also treats these extensions as proposed and calls for schema and authorization approval before implementing country translations.

| Table | FK references listed in the v5.1 sequenced roadmap | FK targets in the applied SQLite schema | Unresolved reference |
| --- | --- | --- | --- |
| `country_translations` | `countries.iso2`, `countries.id`, `locales.code`, `locales.id` | `countries.iso2`, `locales.code` | Parent and locale ID alternatives |
| `currency_translations` | `currencies.code`, `currencies.id`, `locales.code`, `locales.id` | `currencies.code`, `locales.code` | Parent and locale ID alternatives |
| `license_type_translations` | `license_types.id`, `locales.code`, `locales.id` | `license_types.id`, `locales.code` | Locale ID alternative |
| `identity_document_type_translations` | `identity_document_types.id`, `locales.code`, `locales.id` | `identity_document_types.id`, `locales.code` | Locale ID alternative |
| `tax_code_translations` | `tax_codes.id`, `locales.code`, `locales.id` | `tax_codes.id`, `locales.code` | Locale ID alternative |

Sources are the P02 entries in `D:/dental/photo/docs/flow docs of development/DentalMIS_v5_1_207_Tables_Sequenced_Development_Implementation_Roadmap.docx` and the localization workstream in `D:/dental/photo/docs/flow docs of development/DentalMIS_v5_1_UPDATED_207_Tables_Four_Portals_Roadmap.docx`.

### Applied migration ledger

The read-only query against `database/database.sqlite` found one `migrations` row for each of the five named migrations below. Each table exists and returned zero rows and zero violations from its scoped `PRAGMA foreign_key_check`.

| Migration recorded in SQLite | Batch |
| --- | ---: |
| `2026_11_22_000012_create_country_translations_table` | 10 |
| `2026_11_22_000013_create_currency_translations_table` | 10 |
| `2026_11_22_000014_create_license_type_translations_table` | 10 |
| `2026_11_22_000015_create_identity_document_type_translations_table` | 11 |
| `2026_11_22_000018_create_tax_code_translations_table` | 11 |

All five live SQLite tables have the supplied column names and counts. Each has a non-null parent FK, `locale_code` and `display_name`, a primary key on `(parent FK, locale_code)`, a secondary locale index, and `RESTRICT` on parent and locale updates and deletes. Every `locale_code` points to `locales.code` and is declared `VARCHAR(20)` in the Laravel migrations. SQLite reports unbounded `varchar` and `integer` affinities; the declarations below come from the Laravel migrations. PostgreSQL integer columns are signed even when Blueprint declares `unsignedBigInteger`.

The supplied v5.1 excerpt specifies field names and counts. It gives no independent length, nullability, PK strategy or FK action details, so conformance for those properties awaits the signed schema. The current checkout uses code FKs for country, currency, and locale, and numeric parent FKs for license type, identity document type, and tax-code version. `TaxCode` has a business `code` shared across versions, while `tax_code_id` points to one version. `LicenseType` and `IdentityDocumentType` also have business codes alongside `id`; matching those codes alone would omit country context. No competing FK target was found in the current migrations or pivot relations. Adjacent historical review notes are reference material only. In `D:/dental/p02-remediation-candidate/docs/fullstack/reference-translations/`, the P02.03 round-three package provisionally recommends a surrogate translation ID plus pair uniqueness, which conflicts with the current composite PK and the supplied four-column list. The P02.04 implementation note describes DB text checks and an upper bound of 4,000 for help text, which are absent from this checkout. Use the signed v5.1 material to resolve these differences and retain the current schema during inspection.

| Sequence | Declared parent column and FK | Display name (required) | Optional payload | Migration |
| --- | --- | --- | --- | --- |
| P02.01 | country_code CHAR(2) → countries.iso2 | VARCHAR(160) | — | `database/migrations/2026_11_22_000012_create_country_translations_table.php` |
| P02.02 | currency_code CHAR(3) → currencies.code | VARCHAR(120) | — | `database/migrations/2026_11_22_000013_create_currency_translations_table.php` |
| P02.03 | license_type_id BIGINT → license_types.id | VARCHAR(180) | help_text TEXT NULL | `database/migrations/2026_11_22_000014_create_license_type_translations_table.php` |
| P02.04 | document_type_id BIGINT → identity_document_types.id | VARCHAR(160) | help_text TEXT NULL | `database/migrations/2026_11_22_000015_create_identity_document_type_translations_table.php` |
| P02.05 | tax_code_id BIGINT → tax_codes.id (specific version) | VARCHAR(140) | explanation TEXT NULL | `database/migrations/2026_11_22_000018_create_tax_code_translations_table.php` |

Parent writes and route binding preserve the configured identity in the inspected paths. FK restrictions protect referenced parent and locale keys. Composite uniqueness prevents duplicate rows. Direct child identity changes outside the service would still be possible if the replacement pair is valid. `country_locales` assigns enabled/default languages to a country and supplies no country name translation. The P02 editors use globally active locales, including Urdu in the inspected file.

### P02.01 country_translations

#### R1.2 checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete; dependencies open | Current migration, CountryTranslation pivot, protected country translation route, CatalogTranslations service and parent dialog exist. Legacy migration defines id, country_code, locale_code, display_name (180), created_at and updated_at, with a unique pair. No final Countries or Locales sign-off found. |
| 2 — Approve | Existing scope approved | D1–D8 retain natural keys, name checks, gated writes, clear-to-remove, audit, inherited navigation and no separate reports. Owner supplies content. No new additive change proposed. |
| 3 — Schema | Verified for SQLite | Read-only workspace: base migration batch 10, name guards batch 57; three required columns, composite PK, restrictive FKs to countries.iso2/locales.code and locale index. Insert/update guards reject blank or over-160 names. Zero stored rows and zero scoped FK violations. No seed added. |
| 4 — Access and logic | Verified for approved behavior | Form Request and service validate enabled locale and safe names; authorized transactional save/remove, signed change evidence, and deterministic fallback. This is name-only; no description field added. |
| 5 — Screen | Partially verified | Prior Edge verifies create/update and English LTR/Dari and Pashto RTL fields in the parent dialog. No post-authorization/audit-change browser rerun; live error, removal, keyboard/mobile and state checks remain. |
| 6 — Test | Existing evidence reused | Prior P02 focused run: 56 tests, 1,006 assertions across translation and dependent suites. Database rejects a second pair; ordinary save updates the existing row by design. Existing tests cover fallback and audited changes. No tests repeated here. |
| 7 — Close | Pending | Countries and Locales sign-offs, approved content, remaining interactive checks and final owner acceptance are outstanding. Only this report changed. Stopped before currency_translations. |

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | `database/migrations/2026_11_22_000012_create_country_translations_table.php` and `resources/js/pages/platform/master-data/countries/index.tsx` identify the parent extension. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved keeping the current parent keys and locales.code (D1) | — | — |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000012_create_country_translations_table.php` creates the composite PK, two restrictive FKs and locale index. Fresh SQLite PHPUnit migrations passed. | — | — |
| 04 | Model | VERIFIED | `app/Models/Country.php` binds a custom no-timestamps pivot with the composite association and correct payload. | — | — |
| 05 | Database tests | VERIFIED | Disposable SQLite replay passed duplicate, orphan, required-value and parent/locale mutation checks for country_translations. | — | — |
| 06 | Validation | VERIFIED | SaveCatalogTranslationsRequest validates the request envelope for all five PUT actions. `app/Services/CatalogTranslations/CatalogTranslations.php` validates locale syntax and active status, display-name length and Unicode through SafeText. The focused SQLite suite passed. | — | — |
| 07 | Service | VERIFIED | Save and clear-to-remove approved as the policy (D4); tested | — | — |
| 08 | Authorization | VERIFIED | Route, service and button need the owner or a role grant; the open switch is refused (D3); tested | — | — |
| 09 | Audit | VERIFIED | Create, change, removal with signed before-and-after values; refused requests and service calls recorded; tested (D5) | — | — |
| 10 | Controller/routes | VERIFIED | Protected PUT route; guest, forbidden and permitted requests tested | — | — |
| 11 | Listing | VERIFIED | Parent page listing accepted (D6) | — | — |
| 12 | Search | VERIFIED | Parent search accepted; translated text is not searched (D6) | — | — |
| 13 | Sorting | VERIFIED | Parent sorting accepted (D6) | — | — |
| 14 | Filtering | VERIFIED | Parent filters accepted; no language filter (D6) | — | — |
| 15 | Pagination | VERIFIED | Parent pagination accepted (D6) | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/master-data/countries/index.tsx` opens the CatalogTranslationsDialog from parent rows, with localized names and validation errors. | Blanking fields removes data. Write visibility and removal UX need approval and browser verification. | T04, T07 |
| 17 | Sidebar | VERIFIED | Parent sidebar entry accepted (D6) | — | — |
| 18 | Multilingual | PARTIAL | Active en/fa-AF/ps-AF and per-locale input direction. Zero stored rows in country_translations in the inspected database. | Approve content coverage, verify RTL/LTR in-browser and align dependent locale fallback. | T03, T07, T08 |
| 19 | Reports | NOT APPLICABLE — APPROVED | No separate translation reports (D7) | — | — |
| 20 | Backend testing | VERIFIED | tests/Feature/ReferenceTranslationAcceptanceTest.php: access, character limits, hidden characters, removal, fallback, audit rollback | — | — |
| 21 | Frontend testing | PARTIAL | Edge verified create/update persistence on all five variants and English LTR, Dari RTL and Pashto RTL fields. Static dialog, parent-page and sidebar tests passed. | Live error handling and keyboard/mobile coverage remain open. Browser removal awaits owner approval. | T07 |
| 22 | Database acceptance | VERIFIED | Fresh migrations and focused Laravel tests passed on disposable in-memory SQLite. The earlier SQLite schema replay also passed for this table. | — | — |
| 23 | Final approval | AWAITING APPROVAL | This inspection and task matrix provide the owner review package. | Owner decisions, remaining delivery and explicit final acceptance are pending. | T12 |
| 24 | CRUD | VERIFIED | CatalogTranslationTest covers the country parent-page translation workflow. MasterDataAuditTest exercises create, edit and clearing the name to remove. This checkpoint covers functional parent-catalog operations. | — | — |

### P02.02 currency_translations

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | `database/migrations/2026_11_22_000013_create_currency_translations_table.php` and `resources/js/pages/platform/master-data/currencies/index.tsx` identify the parent extension. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved keeping the current parent keys and locales.code (D1) | — | — |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000013_create_currency_translations_table.php` creates the composite PK, two restrictive FKs and locale index. Fresh SQLite PHPUnit migrations passed. | — | — |
| 04 | Model | VERIFIED | `app/Models/Currency.php` binds a custom no-timestamps pivot with the composite association and correct payload. | — | — |
| 05 | Database tests | VERIFIED | Disposable SQLite replay passed duplicate, orphan, required-value and parent/locale mutation checks for currency_translations. | — | — |
| 06 | Validation | VERIFIED | SaveCatalogTranslationsRequest validates the request envelope for all five PUT actions. `app/Services/CatalogTranslations/CatalogTranslations.php` validates locale syntax and active status, display-name length and Unicode through SafeText. The focused SQLite suite passed. | — | — |
| 07 | Service | VERIFIED | Save and clear-to-remove approved as the policy (D4); tested | — | — |
| 08 | Authorization | VERIFIED | Route, service and button need the owner or a role grant; the open switch is refused (D3); tested | — | — |
| 09 | Audit | VERIFIED | Create, change, removal with signed before-and-after values; refused requests and service calls recorded; tested (D5) | — | — |
| 10 | Controller/routes | VERIFIED | Protected PUT route; guest, forbidden and permitted requests tested | — | — |
| 11 | Listing | VERIFIED | Parent page listing accepted (D6) | — | — |
| 12 | Search | VERIFIED | Parent search accepted; translated text is not searched (D6) | — | — |
| 13 | Sorting | VERIFIED | Parent sorting accepted (D6) | — | — |
| 14 | Filtering | VERIFIED | Parent filters accepted; no language filter (D6) | — | — |
| 15 | Pagination | VERIFIED | Parent pagination accepted (D6) | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/master-data/currencies/index.tsx` opens the CatalogTranslationsDialog from parent rows, with localized names and validation errors. | Blanking fields removes data. Write visibility and removal UX need approval and browser verification. | T04, T07 |
| 17 | Sidebar | VERIFIED | Parent sidebar entry accepted (D6) | — | — |
| 18 | Multilingual | PARTIAL | Active en/fa-AF/ps-AF and per-locale input direction. Zero stored rows in currency_translations in the inspected database. | Approve content coverage, verify RTL/LTR in-browser and align dependent locale fallback. | T03, T07, T08 |
| 19 | Reports | NOT APPLICABLE — APPROVED | No separate translation reports (D7) | — | — |
| 20 | Backend testing | VERIFIED | tests/Feature/ReferenceTranslationAcceptanceTest.php: access, character limits, hidden characters, removal, fallback, audit rollback | — | — |
| 21 | Frontend testing | PARTIAL | Edge verified create/update persistence on all five variants and English LTR, Dari RTL and Pashto RTL fields. Static dialog, parent-page and sidebar tests passed. | Live error handling and keyboard/mobile coverage remain open. Browser removal awaits owner approval. | T07 |
| 22 | Database acceptance | VERIFIED | Fresh migrations and focused Laravel tests passed on disposable in-memory SQLite. The earlier SQLite schema replay also passed for this table. | — | — |
| 23 | Final approval | AWAITING APPROVAL | This inspection and task matrix provide the owner review package. | Owner decisions, remaining delivery and explicit final acceptance are pending. | T12 |
| 24 | CRUD | VERIFIED | CatalogTranslationTest covers the currency parent-page translation workflow. MasterDataAuditTest exercises create, edit and clearing the name to remove. This checkpoint covers functional parent-catalog operations. | — | — |

### P02.03 license_type_translations

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | `database/migrations/2026_11_22_000014_create_license_type_translations_table.php` and `resources/js/pages/platform/master-data/license-types/index.tsx` identify the parent extension. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved keeping the current parent keys and locales.code (D1) | — | — |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000014_create_license_type_translations_table.php` creates the composite PK, two restrictive FKs and locale index. Fresh SQLite PHPUnit migrations passed. | — | — |
| 04 | Model | VERIFIED | `app/Models/LicenseType.php` binds a custom no-timestamps pivot with the composite association and correct payload. | — | — |
| 05 | Database tests | VERIFIED | Disposable SQLite replay passed duplicate, orphan, required-value and parent/locale mutation checks for license_type_translations. | — | — |
| 06 | Validation | VERIFIED | SaveCatalogTranslationsRequest validates the request envelope for all five PUT actions. `app/Services/CatalogTranslations/TypeTranslations.php` validates locale syntax and active status, display-name length and Unicode through SafeText, plus optional multiline help with no length limit. The focused SQLite suite passed. | — | — |
| 07 | Service | VERIFIED | Save and clear-to-remove approved as the policy (D4); tested | — | — |
| 08 | Authorization | VERIFIED | Route, service and button need the owner or a role grant; the open switch is refused (D3); tested | — | — |
| 09 | Audit | VERIFIED | Create, change, removal with signed before-and-after values; refused requests and service calls recorded; tested (D5) | — | — |
| 10 | Controller/routes | VERIFIED | Protected PUT route; guest, forbidden and permitted requests tested | — | — |
| 11 | Listing | VERIFIED | Parent page listing accepted (D6) | — | — |
| 12 | Search | VERIFIED | Parent search accepted; translated text is not searched (D6) | — | — |
| 13 | Sorting | VERIFIED | Parent sorting accepted (D6) | — | — |
| 14 | Filtering | VERIFIED | Parent filters accepted; no language filter (D6) | — | — |
| 15 | Pagination | VERIFIED | Parent pagination accepted (D6) | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/master-data/license-types/index.tsx` opens the TypeTranslationsDialog from parent rows, with localized names and validation errors. | Blanking fields removes data. Write visibility and removal UX need approval and browser verification. | T04, T07 |
| 17 | Sidebar | VERIFIED | Parent sidebar entry accepted (D6) | — | — |
| 18 | Multilingual | PARTIAL | Active en/fa-AF/ps-AF and per-locale input direction. Zero stored rows in license_type_translations in the inspected database. | Approve content coverage, verify RTL/LTR in-browser and align dependent locale fallback. | T03, T07, T08 |
| 19 | Reports | NOT APPLICABLE — APPROVED | No separate translation reports (D7) | — | — |
| 20 | Backend testing | VERIFIED | tests/Feature/ReferenceTranslationAcceptanceTest.php: access, character limits, hidden characters, removal, fallback, audit rollback | — | — |
| 21 | Frontend testing | PARTIAL | Edge verified create/update persistence on all five variants and English LTR, Dari RTL and Pashto RTL fields. Static dialog, parent-page and sidebar tests passed. | Live error handling and keyboard/mobile coverage remain open. Browser removal awaits owner approval. | T07 |
| 22 | Database acceptance | VERIFIED | Fresh migrations and focused Laravel tests passed on disposable in-memory SQLite. The earlier SQLite schema replay also passed for this table. | — | — |
| 23 | Final approval | AWAITING APPROVAL | This inspection and task matrix provide the owner review package. | Owner decisions, remaining delivery and explicit final acceptance are pending. | T12 |
| 24 | CRUD | VERIFIED | LicenseTypeTranslationTest exercises localized reading, create, edit and clearing fields to remove. This checkpoint covers functional parent-catalog operations. | — | — |

### P02.04 identity_document_type_translations

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | `database/migrations/2026_11_22_000015_create_identity_document_type_translations_table.php` and `resources/js/pages/platform/master-data/identity-document-types/index.tsx` identify the parent extension. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved keeping the current parent keys and locales.code (D1) | — | — |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000015_create_identity_document_type_translations_table.php` creates the composite PK, two restrictive FKs and locale index. Fresh SQLite PHPUnit migrations passed. | — | — |
| 04 | Model | VERIFIED | `app/Models/IdentityDocumentType.php` binds a custom no-timestamps pivot with the composite association and correct payload. | — | — |
| 05 | Database tests | VERIFIED | Disposable SQLite replay passed duplicate, orphan, required-value and parent/locale mutation checks for identity_document_type_translations. | — | — |
| 06 | Validation | VERIFIED | SaveCatalogTranslationsRequest validates the request envelope for all five PUT actions. `app/Services/CatalogTranslations/TypeTranslations.php` validates locale syntax and active status, display-name length and Unicode through SafeText, plus optional multiline help with no length limit. The focused SQLite suite passed. | — | — |
| 07 | Service | VERIFIED | Save and clear-to-remove approved as the policy (D4); tested | — | — |
| 08 | Authorization | VERIFIED | Route, service and button need the owner or a role grant; the open switch is refused (D3); tested | — | — |
| 09 | Audit | VERIFIED | Create, change, removal with signed before-and-after values; refused requests and service calls recorded; tested (D5) | — | — |
| 10 | Controller/routes | VERIFIED | Protected PUT route; guest, forbidden and permitted requests tested | — | — |
| 11 | Listing | VERIFIED | Parent page listing accepted (D6) | — | — |
| 12 | Search | VERIFIED | Parent search accepted; translated text is not searched (D6) | — | — |
| 13 | Sorting | VERIFIED | Parent sorting accepted (D6) | — | — |
| 14 | Filtering | VERIFIED | Parent filters accepted; no language filter (D6) | — | — |
| 15 | Pagination | VERIFIED | Parent pagination accepted (D6) | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/master-data/identity-document-types/index.tsx` opens the TypeTranslationsDialog from parent rows, with localized names and validation errors. | Blanking fields removes data. Write visibility and removal UX need approval and browser verification. | T04, T07 |
| 17 | Sidebar | VERIFIED | Parent sidebar entry accepted (D6) | — | — |
| 18 | Multilingual | PARTIAL | Active en/fa-AF/ps-AF and per-locale input direction. Zero stored rows in identity_document_type_translations in the inspected database. | Approve content coverage, verify RTL/LTR in-browser and align dependent locale fallback. | T03, T07, T08 |
| 19 | Reports | NOT APPLICABLE — APPROVED | No separate translation reports (D7) | — | — |
| 20 | Backend testing | VERIFIED | tests/Feature/ReferenceTranslationAcceptanceTest.php: access, character limits, hidden characters, removal, fallback, audit rollback | — | — |
| 21 | Frontend testing | PARTIAL | Edge verified create/update persistence on all five variants and English LTR, Dari RTL and Pashto RTL fields. Static dialog, parent-page and sidebar tests passed. | Live error handling and keyboard/mobile coverage remain open. Browser removal awaits owner approval. | T07 |
| 22 | Database acceptance | VERIFIED | Fresh migrations and focused Laravel tests passed on disposable in-memory SQLite. The earlier SQLite schema replay also passed for this table. | — | — |
| 23 | Final approval | AWAITING APPROVAL | This inspection and task matrix provide the owner review package. | Owner decisions, remaining delivery and explicit final acceptance are pending. | T12 |
| 24 | CRUD | VERIFIED | IdentityDocumentTypeTranslationTest covers localized reading and fallback. MasterDataAuditTest exercises create, edit and clearing both fields to remove. This checkpoint covers functional parent-catalog operations. | — | — |

### P02.05 tax_code_translations

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | `database/migrations/2026_11_22_000018_create_tax_code_translations_table.php` and `resources/js/pages/platform/master-data/tax-codes/index.tsx` identify the parent extension. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved keeping the current parent keys and locales.code (D1) | — | — |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000018_create_tax_code_translations_table.php` creates the composite PK, two restrictive FKs and locale index. Fresh SQLite PHPUnit migrations passed. | — | — |
| 04 | Model | VERIFIED | `app/Models/TaxCode.php` binds a custom no-timestamps pivot with the composite association and correct payload. | — | — |
| 05 | Database tests | VERIFIED | Disposable SQLite replay passed duplicate, orphan, required-value and parent/locale mutation checks for tax_code_translations. | — | — |
| 06 | Validation | VERIFIED | SaveCatalogTranslationsRequest validates the request envelope for all five PUT actions. `app/Services/CatalogTranslations/TypeTranslations.php` validates locale syntax and active status, display-name length and Unicode through SafeText, plus optional explanation capped at 4,000 characters. The focused SQLite suite passed. | — | — |
| 07 | Service | VERIFIED | Save and clear-to-remove approved as the policy (D4); tested | — | — |
| 08 | Authorization | VERIFIED | Route, service and button need the owner or a role grant; the open switch is refused (D3); tested | — | — |
| 09 | Audit | VERIFIED | Create, change, removal with signed before-and-after values; refused requests and service calls recorded; tested (D5) | — | — |
| 10 | Controller/routes | VERIFIED | Protected PUT route; guest, forbidden and permitted requests tested | — | — |
| 11 | Listing | VERIFIED | Parent page listing accepted (D6) | — | — |
| 12 | Search | VERIFIED | Parent search accepted; translated text is not searched (D6) | — | — |
| 13 | Sorting | VERIFIED | Parent sorting accepted (D6) | — | — |
| 14 | Filtering | VERIFIED | Parent filters accepted; no language filter (D6) | — | — |
| 15 | Pagination | VERIFIED | Parent pagination accepted (D6) | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/master-data/tax-codes/index.tsx` opens the TypeTranslationsDialog from parent rows, with localized names and validation errors. | Blanking fields removes data. Write visibility and removal UX need approval and browser verification. | T04, T07 |
| 17 | Sidebar | VERIFIED | Parent sidebar entry accepted (D6) | — | — |
| 18 | Multilingual | PARTIAL | Active en/fa-AF/ps-AF and per-locale input direction. Zero stored rows in tax_code_translations in the inspected database. | Approve content coverage, verify RTL/LTR in-browser and align dependent locale fallback. | T03, T07, T08 |
| 19 | Reports | NOT APPLICABLE — APPROVED | No separate translation reports (D7) | — | — |
| 20 | Backend testing | VERIFIED | tests/Feature/ReferenceTranslationAcceptanceTest.php: access, character limits, hidden characters, removal, fallback, audit rollback | — | — |
| 21 | Frontend testing | PARTIAL | Edge verified create/update persistence on all five variants and English LTR, Dari RTL and Pashto RTL fields. Static dialog, parent-page and sidebar tests passed. | Live error handling and keyboard/mobile coverage remain open. Browser removal awaits owner approval. | T07 |
| 22 | Database acceptance | VERIFIED | Fresh migrations and focused Laravel tests passed on disposable in-memory SQLite. The earlier SQLite schema replay also passed for this table. | — | — |
| 23 | Final approval | AWAITING APPROVAL | This inspection and task matrix provide the owner review package. | Owner decisions, remaining delivery and explicit final acceptance are pending. | T12 |
| 24 | CRUD | VERIFIED | TaxCodeTranslationTest exercises localized reading, create, edit and clearing both fields to remove for a version. Version-copy coverage also passed. This checkpoint covers functional parent-catalog operations. | — | — |

## C. Remaining task list

Start with high-priority decisions on schema and authorization (T01 and T04). Then address validation, fallback and audit (T02, T03 and T05). Run the expanded backend checks (T10) alongside the approved parent-interface, content and reporting work. Final acceptance (T12) follows closure of the agreed tasks.

| Task ID | Table | Checkpoint | Issue | Required action | Priority | Dependency |
| --- | --- | --- | --- | --- | --- | --- |
| T01 | All five | 02 | Unsigned schema details and historical PK/help-text discrepancies | Obtain signed schema and confirm code versus ID FK targets, tax version identity, lengths, nullability and FK/PK rules. | High | Owner, P01 keys |
| T02 | All five | 06 | Request validation now covers the envelope and existing service rules. Optional limits and blank-field removal policy remain open. | Confirm any approved changes to existing field lengths, optional limits and blank-field handling. | High | T01, T04 |
| T03 | All five | 07, 18 | License fallback is aligned. Other dependent labels still use canonical values in the cited paths. Inactive translations are hidden and uneditable and tax can copy dormant rows. | Approve fallback and missing-content behavior, locale eligibility and history rules. Align dependent labels and cover version copies. | High | T01, P01 locale lifecycle |
| T04 | All five | 08, 10, 16 | Four catalogs use general master-data write access. Country now requires the stricter gate. | Approve read, edit and removal permissions and verify matching action visibility. | High | Owner, platform RBAC |
| T05 | All five | 09 | Successful mutations and tax version copies are audited. Rejected-event policy and coverage remain open. | Confirm required rejected events and change evidence, then test actor attribution and rollback for translation mutations. | High | T03, T04, audit contract |
| T06 | All five | 11–15, 17 | Parent pages provide query and navigation; localized search/sort/coverage behavior unresolved | Approve inherited listing, filtering, pagination and sidebar. Decide which localized fields must participate in search/sort and whether locale/coverage filters are required. | Medium | Owner, P01 query services |
| T07 | All five | 16, 18, 21 | Translation UI browser and RTL coverage missing | Verify button visibility, blank behavior, payloads, validation errors, reload/retention, all supported locales, keyboard behavior and RTL/LTR on desktop/mobile. | Medium | T02–T04, T06 |
| T08 | All five | 18 | Zero translation rows in the inspected database | Approve and supply English, Dari and Pashto catalog content and optional help/explanation where required. Confirm whether canonical English satisfies content coverage. | Medium | Owner, approved parent data |
| T09 | All five | 19 | Report scope unapproved; current support varies | Approve parent-only or translation-aware PDF/XLSX behavior and verify report permissions and language rendering. Keep country export decision separate. | Medium | Owner, T04, T06 |
| T10 | All five | 20 | Existing feature suites cover only part of the required behavior | Add acceptance coverage for user roles, audit, removal, active-locale changes, Unicode lengths, fallback and dependent views. Extend identity document negative and uniqueness paths and tax copy/change races. | High | T02–T05 |
| T12 | All five | 23 | Final owner acceptance outstanding | Review evidence and approve Module P02 after all agreed tasks and acceptance checks close. | High | T01–T10 |

## D. Final summary

**Five tables and 120 checkpoints. 95 of 115 applicable verified (82.6%), 20 remaining; 5 approved as not applicable.** All 120 count toward the denominator, with zero approved exclusions. CRUD verifies the existing parent-catalog behavior. Functional CRUD retains the existing blank-field removal path. Approval for removal policy remains open, and this work adds no new removal operation. Permission scope and full browser acceptance remain separate checkpoints. The P03.02 permission_translations entry is outside P02 scope.

- **Bugs.** License-dependent rows and selectors now share the catalog fallback and skip inactive translations. Country and currency dependent selectors still use canonical labels in the cited paths. The page labels can be localized while their search and sort use canonical data. Inactive translations are retained, hidden from the editor, and rejected by the write service until their locale is reactivated.
- **Security and audit.** The country translation PUT now uses the stricter country mutation gate, and the UI gates the translation button. The other four catalogs still use general master-data access, including the qualifying non-production switch. All five tables now have successful mutation audit coverage. Rejected-event policy and blank-field removal approval remain open.
- **Schema and FKs.** All five SQLite schemas match the supplied column names and counts. Two parent FKs are codes and three are IDs. The historical license PK proposal and document help-text constraints require an owner decision. SQLite accepted a 500-character display name written directly in the disposable harness, so Laravel validation is significant. The updated database acceptance checkpoint covers disposable SQLite.
- **Missing functionality and translations.** Approved translation-specific access and rejected-event policy, consistent dependent localization, explicit removal semantics, and approved report and localized query behavior remain open. The inspected workspace database has one parent row and zero translation rows per table. This gives five missing parent/locale pairs for each of English, Dari and Pashto if explicit records are required. The canonical English fallback is already available. Direct static dialog labels are present in both Dari and Pashto bundles; English uses source strings. RTL/LTR input direction exists in both dialog components.
- **Missing tests.** Browser interactions and accessibility, role and removal matrix, rejected-event and translation rollback checks, dependent exact/base/canonical fallback, locale lifecycle and concurrent write/version-copy behavior remain open. Parent static rendering does not exercise dialog actions.
- **P01 dependencies and owner approvals.** Stable country/currency natural keys, numeric catalog and tax version identities, active locale codes and directions, master-data RBAC, parent pagination and navigation, and report permissions. Owner decisions remain for the full v5.1 contract, translation permissions and removal, fallback/content/history, query/navigation scope, reports and final acceptance.
- **Implementation order.** Confirm schema, permissions, fallback and parent-page scope. Address authorization and audit first, then validation/removal and integration. Supply approved localized content, finish query/UI/report work, rerun disposable SQLite and complete browser acceptance, then request owner sign-off.

### Executed checks

| Check | Actual result | Evidence and limits |
| --- | --- | --- |
| Focused Laravel PHPUnit | 33 passed, 748 assertions | Disposable in-memory SQLite. Ran the four P02 feature suites plus MasterDataAuditTest, ClinicLicenseTest and BranchLicenseTest. Includes malformed request and dependent fallback regression cases. |
| Workspace SQLite read-only inspection | Five schema matches; zero FK-check violations and zero translation rows | `database/database.sqlite` opened with Node `DatabaseSync` in read-only mode; inspected `sqlite_master`, indexes, FK checks and locale/parent counts. Empty tables explain the limited row-level FK evidence. |
| Disposable SQLite schema replay | Five tables passed, 10 assertions each | Replayed recorded SQLite child DDL against minimal in-memory parent and locale fixtures. Duplicate/orphan/null writes and parent/locale delete or key update were rejected. A 500-character name was accepted directly. Fixtures were in memory only. |
| React dialogs, parent pages and sidebar | 26 passed across three files | tests/frontend/catalog-translation-dialogs.test.tsx, master-data-pages.test.tsx and app-sidebar.test.tsx. Temporary Vitest config reused generated routes. Static rendering, including direction attributes for all five variants. |
| Country query UI helpers | 4 passed | `node --test tests/frontend/countries-query.test.mjs`; covers parent query parameter behavior, including Unicode input and retaining filters across pages. |
| Browser interaction | All five dialogs opened; create and update persisted per table | Local Laravel used a fresh disposable SQLite file, isolated login, cookie sessions and existing compiled assets. Edge verified English LTR, Dari RTL and Pashto RTL inputs. Each English value was created and revised through the parent dialog and checked read-only in disposable SQLite. Browser removal was outside the approved run. |

**Owner review pending.** Section E supersedes earlier statements about service authorization, audit and tests.

### Implementation update

This pass reviewed the 89 previously open checkpoints and added five verified request-validation checkpoints. Applied migrations, data, permission definitions, route guards and report availability were preserved.

- Added the shared request envelope in app/Http/Requests/SaveCatalogTranslationsRequest.php and used it in the CatalogTranslation, LicenseType, IdentityDocumentType and TaxCode platform controllers. The shared services still validate the locale and field contents and handle direct service calls.
- Added the dependent license label query to app/Services/CatalogTranslations/TypeTranslations.php. ClinicLicenseQuery, BranchLicenseQuery, ClinicLicenseController and BranchLicenseController now use it for the labels they display.
- Extended tests/Feature/LicenseTypeTranslationTest.php and added tests/frontend/catalog-translation-dialogs.test.tsx.
- The owner still needs to approve the full schema contract, write/removal scope for P02, rejected-event audit requirements, report scope, translated catalog content and any additional localized search/filter features. Historical code/ID alternatives remain recorded in section B. No migration was changed to reconcile them.
- Create, read and update are verified through the parent catalogs. Removing by clearing the existing translation fields still works in the disposable tests. It has no new route or permission and remains subject to owner policy approval.
- Step 23 remains the final owner acceptance gate.

## E. Resolution pass (1 December 2026)

Progress went from 36 to 46 of 120 (38.3%). No migration, permission definition, report or real record was changed. Final acceptance is not marked.

### Resolved
- Both translation services now check the same ability as their routes, so no other caller can write around them. A refused service call is recorded as a failure outside any transaction.
- Acceptance tests cover all five tables: who may write, character limits, hidden characters, fallback after removal, parent unchanged, audit rollback.

### Removal behaviour (existing, unchanged)
| Table | How a translation is removed | Effect |
| --- | --- | --- |
| country, currency | Save an empty name for that language | The row is deleted; base language, then the canonical name, is shown |
| license type, identity document type, tax code | Save an empty name and empty help text | Same; help text without a name is refused |

Parents are never deleted or changed. Each removal is audited with actor and parent/language key, but the removed text is not kept.

### Reports
Parent PDF and Excel exports exist for currencies, license types, identity document types and tax codes; country export is blocked. Tax code export includes the translated name. Recommendation: no independent translation reports.

### Schema
Table names, column names and counts match the supplied definitions; no corrective change is needed for compatibility. One optional hardening needs approval: a new migration adding database checks for a non-blank name within its length (SQLite accepted a 500-character name written directly).

### Test results
| Check | Result |
| --- | --- |
| P02 and dependent filter | 56 passed, 1,006 assertions |
| `php artisan test` (full) | 762 of 763 passed. The failure, `ProfileUpdateTest::test_an_existing_session_cannot_access_settings_after_deactivation`, belongs to unfinished work by another session (`EnsureActiveAccount`) and was not changed |
| `npm test` | 147 component tests and 4 query tests passed |
| `npm run types:check`, `npm run build` | Passed |
| Browser, throwaway database | Owner removed a Dari currency translation by clearing it; row deleted, parent unchanged, removal audited. A user without permission got 403 on the page |
| PostgreSQL | Not run |

### Files changed in this pass
`app/Services/CatalogTranslations/CatalogTranslations.php`, `TypeTranslations.php`, `app/Services/Audit/MasterDataAudit.php`, `tests/Feature/MasterDataAuditTest.php` (actor now holds the ability), `tests/Feature/ReferenceTranslationAcceptanceTest.php` (new).

### Owner decisions (one approval request)
| # | Decision | Recommendation |
| --- | --- | --- |
| D1 | Keep the current keys (parent code or id, `locales.code`) | Keep |
| D2 | Add the database name checks | Add |
| D3 | Should the other four translation types need a real grant like countries, ignoring the open switch? | Yes; the owner keeps access |
| D4 | Keep "clear to remove" as the removal policy | Keep |
| D5 | Keep before-and-after text and record refused HTTP requests | Yes, with the audit detail table already proposed for P01 |
| D6 | Search, sort, filter, paging and navigation stay as the parent page provides | Accept as is |
| D7 | No separate translation reports | Accept |
| D8 | Who supplies English, Dari and Pashto catalog content | Owner |

## F. Approved decisions (3 December 2026)

The owner approved D1 to D8. Progress: 95 of 115 applicable checkpoints (82.6%). Sections B to E that describe these as open are superseded.

### Built
- **D2:** `2026_12_02_020000_check_reference_translation_names` rejects blank or over-long names in the database.
- **D3:** translation writes for all five need the owner or a `platform.master_data.manage` role grant; the buttons are hidden otherwise.
- **D5:** `2026_12_02_010000_create_audit_log_changes_table` stores signed before-and-after values; `AuditRefusedTranslationWrites` records refused requests.

The audit log screen does not yet display the stored values. D8 (content) stays with the owner.

A mistake in the first build dropped the before-and-after values from both translation services; the new tests caught it and it is fixed.

### Test results
| Check | Result |
| --- | --- |
| `php artisan test` | 813 passed, 11,511 assertions |
| `npm test` | 161 component tests and 4 query tests passed |
| `npm run types:check`, `npm run build` | Passed |
| Browser after D3 and D5 | Not repeated |
| PostgreSQL | Not run |

The counts include work added to the same checkout by others.

### Development database (read-only check)
Both P02 migrations are recorded as applied (batch 57); they were not run by this pass. Two later migrations, not part of this work, are pending: `2026_12_03_000000_protect_audit_log_changes_from_replacement` and `2026_12_03_010000_protect_linked_clinic_user_scope`.

### Still open
Checkpoint 16 and 21 (dialog interaction and error handling), 18 (catalog content), 23 (owner acceptance).
