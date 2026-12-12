# P01 module review

Updated 2026-11-30, after the second development pass. Percentages count VERIFIED checkpoints out of 23 per table; all 230 are treated as applicable.
"Verified" means code plus passing tests on SQLite, not owner acceptance.

## 1. Module status summary

| Table | Completed steps | Remaining steps | Progress | Status |
|---|---|---|---|---|
| P01.01 countries | 13 | 10 | 57% | Not accepted |
| P01.02 currencies | 13 | 10 | 57% | Not accepted |
| P01.03 locales | 13 | 10 | 57% | Not accepted |
| P01.04 country_locales | 5 | 18 | 22% | Not accepted |
| P01.05 administrative_areas | 13 | 10 | 57% | Not accepted |
| P01.06 administrative_area_translations | 6 | 17 | 26% | Not accepted |
| P01.07 license_types | 13 | 10 | 57% | Not accepted |
| P01.08 identity_document_types | 13 | 10 | 57% | Not accepted |
| P01.09 public_holidays | 12 | 11 | 52% | Not accepted |
| P01.10 tax_codes | 13 | 10 | 57% | Not accepted |

**Overall: 114 of 230 verified (49.6%), 116 remaining.** VERIFIED 114, PARTIAL 60, FAILED 0, MISSING 2, NOT VERIFIED 12, AWAITING APPROVAL 42. First review: 96 verified (41.7%).

## 2. Individual table review

### P01.01 — countries

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: iso2 PK, iso3 (nullable, unique), english_name, is_active | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | SQLite stores iso2/iso3 as varchar with no length or format check | T-07 |
| 06 | Validation | VERIFIED | Form Requests; upper-case ISO rules; SafeText on the name; ISO3 nullable and unique (tested) | — | — |
| 07 | Service | VERIFIED | CountryService, now reachable over HTTP with a role grant | — | — |
| 08 | Authorization | PARTIAL | Writes require the configured owner or a role grant (manage-countries); open access never applies; tested; UI hides actions otherwise | Reading still follows open access; one coarse permission | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Store, update and status routes work for a granted user; exports stay refused | — | — |
| 11 | Listing | VERIFIED | CountryQueryService (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Actions shown only when allowed (component test); list and create checked in the browser | Edit and status dialogs not exercised | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | Exporter exists; routes return 403 and the page hides the links | Report not approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: CountrySchema, CountryService, CountryHttp, CountryQueryService, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx and countries-query.test.mjs (4/4) | Country form dialogs not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.02 — currencies

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: code PK, english_name, symbol, minor_units, is_active | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on code format or minor_units range | T-07 |
| 06 | Validation | VERIFIED | Form Requests; SafeText now applied to names and symbols | — | — |
| 07 | Service | VERIFIED | CurrencyService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | CurrencyQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: CurrencySchema, CurrencyService, CurrencyHttp, CurrencyValidation, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.03 — locales

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: code PK, english_name, text_direction, is_active, native_name, default_calendar_code, default_numbering_system_code | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on text_direction or code format | T-07 |
| 06 | Validation | VERIFIED | Form Requests; SafeText now applied to names and symbols | — | — |
| 07 | Service | VERIFIED | LocaleService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | LocaleQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: LocaleSchema, LocaleService, LocaleHttp, LocaleQuery, LocaleFields, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.04 — country_locales

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: country_code + locale_code PK, is_default; FKs restrict; one default per country (partial unique index) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | PARTIAL | Pivot used through Country::locales(); no pivot model | is_default has no cast | T-07 |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | Is_default has no boolean check | T-07 |
| 06 | Validation | PARTIAL | Validated in the controller/service | No Form Request | T-08 |
| 07 | Service | VERIFIED | CountryLocaleService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Same gate as the other master data | One coarse permission | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | POST, DELETE and PATCH default routes, tested | — | — |
| 11 | Listing | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 12 | Search | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 13 | Sorting | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 14 | Filtering | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 15 | Pagination | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 16 | React interface | NOT VERIFIED | Dialog on the parent page | No component test or browser check | T-09 |
| 17 | Sidebar | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 20 | Backend testing | VERIFIED | CountryLocaleTest and MasterDataAudit pass | — | — |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.05 — administrative_areas

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, parent_id, level_code, area_code, canonical_name, is_active; same-country parent FK | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on blank names; parent cycles are prevented only by the application (if at all) | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | AdministrativeAreaService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | AdministrativeAreaQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: AdministrativeAreaSchema, Service, Http, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.06 — administrative_area_translations

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: area_id + locale_code PK, display_name | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check against a blank display_name | T-07 |
| 06 | Validation | PARTIAL | Validated in the controller/service | No Form Request | T-08 |
| 07 | Service | VERIFIED | AdministrativeAreaTranslationService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 12 | Search | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 13 | Sorting | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 14 | Filtering | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 15 | Pagination | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 16 | React interface | NOT VERIFIED | Dialog on the parent page | No component test or browser check | T-09 |
| 17 | Sidebar | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 20 | Backend testing | VERIFIED | AdministrativeArea tests and MasterDataAudit pass | — | — |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.07 — license_types

#### R1.2 checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete; Countries dependency open | Existing migration, LicenseType model, protected routes, service/query and React list/forms. Legacy fields: id, country_code, code, name, applies_to, is_active; legacy uses country-scoped uniqueness plus domain checks. Countries is not finally signed off. |
| 2 — Approve | Awaiting written approval | Recommend retaining the six existing columns and unique (country_code, code), not globally unique code. Do not change existing identifiers, grants or dependent references without approval. |
| 3 — Schema | Existing SQLite contract verified | Batch 7 and no scoped FK violations. Required PK and country FK with restrictive updates/deletes; country-leading selection and uniqueness indexes, including (country_code, id) for same-country references. Current declarations match proposed widths; SQLite lacks legacy format/domain checks. No new migration, factory or seed added. |
| 4 — Access and logic | Existing behavior verified; policy gap open | Form Request, transactional creation/edit/status and audit, country-scoped duplicate validation. Shared master-data gate is not a separate license-type write policy. |
| 5 — Screen | Partially verified | List/forms, validation, search, pagination and empty state exist. Historical Dari/Pashto list checks do not cover interactive forms, loading and access-denied states. |
| 6 — Test | Passed on disposable SQLite | LicenseTypeSchemaTest, LicenseTypeServiceTest, LicenseTypeHttpTest and MasterDataAuditTest: 35 passed, 299 assertions, exit 0. PHP reported an optional GD startup warning; no GD capability claimed. Same-country duplicate rejection and audited writes covered. |
| 7 — Close | Awaiting approval | Countries sign-off, explicit country-scoped uniqueness decision, remaining screen evidence and final owner acceptance. Only this report changed. Stopped before license_type_translations. |

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, code, name, applies_to, is_active; unique (country, code) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on applies_to or code format | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | LicenseTypeService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | LicenseTypeQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: LicenseTypeSchema, Service, Http, Translation, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.08 — identity_document_types

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, code, name, optional_format_regex, is_active; unique (country, code) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on code format or blank name | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | IdentityDocumentTypeService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | IdentityDocumentTypeQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: IdentityDocumentTypeSchema, Service, Http, Translation, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.09 — public_holidays

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, administrative_area_id, holiday_date, name, status | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on status and no uniqueness: the same holiday can be stored twice | T-07 |
| 06 | Validation | PARTIAL | Rules live in PublicHolidayService | No duplicate rule until one is approved | T-06 |
| 07 | Service | VERIFIED | save() and updateStatus() now run in a transaction and lock the stored row | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | PublicHolidayQuery (server side) | — | — |
| 12 | Search | VERIFIED | Fixed in commit ae050fa; regression test for %, _ and ! | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | PublicHolidayTest and MasterDataAudit pass | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.10 — tax_codes

#### R1.2 checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete; Countries dependency open | Existing migration, TaxCode model, protected routes, TaxCodeService/Query and React catalog. Legacy fields: id, country_code, code, description, rate_percent, effective_from, effective_to. Legacy date lookup index was non-unique. Countries is not finally signed off. |
| 2 — Approve | Awaiting written approval | Recommend retaining date-versioned uniqueness (country_code, code, effective_from), not global code uniqueness. Do not rewrite historical rates or introduce a new jurisdiction or access rule without approval. |
| 3 — Schema | Existing SQLite schema verified | Batch 9, generated PK, restrictive country FK, version uniqueness and country-leading lookup indexes; zero scoped FK violations. Rate uses NUMERIC(9,5) in migration intent. SQLite does not enforce the PostgreSQL rate/date CHECKs. No new migration, factory or seed added. |
| 4 — Access and logic | Existing workflow verified; wider scope open | Shared master-data gate, request validation, active-country check, country-serialized overlap checks, audited create/description edit/close/new version, no delete route. End-before-start and overlap rejected by service; no claim of SQLite direct-write overlap protection or invoice snapshot verification. |
| 5 — Screen | Partially verified | React list/forms, search and pagination exist. Interactive English/Dari/Pashto and RTL validation/loading/empty/denied checks not rerun. |
| 6 — Test | SQLite passed; PostgreSQL open | TaxCodeSchemaTest, TaxCodeServiceTest, TaxCodeHttpTest and MasterDataAuditTest: 33 passed, 341 assertions on disposable in-memory SQLite. PostgreSQL needs an approved disposable target and a passing verification run; required for closure. |
| 7 — Close | Awaiting approval | Country dependency, contract approval, PostgreSQL and remaining UI evidence, and final owner acceptance. Only this report changed; stopped before tax_code_translations. |

| Step | Checkpoint | Status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, code, description, rate_percent, effective_from, effective_to; unique (country, code, from) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | Rate, date-order and code checks exist for PostgreSQL only; SQLite has none | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | TaxCodeService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data | One coarse permission; .env open access admits any active platform user | T-03 |
| 09 | Audit | PARTIAL | Actor, action, record and time written in the same transaction (MasterDataAudit); tested | Before-and-after values are not stored: audit_logs has no columns for them | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | TaxCodeQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | PARTIAL | Component test renders the list; page opened in the browser | Create/edit forms and dialogs not tested | T-09 |
| 17 | Sidebar | VERIFIED | app-sidebar test asserts the link appears only with access | — | — |
| 18 | Multilingual | PARTIAL | List page checked in the browser in Dari and Pashto (RTL), no console errors; keys exist | Dialogs and forms not checked; English not walked on every page | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: TaxCodeSchema, Service, Http, Translation, MasterDataAudit | — | — |
| 21 | Frontend testing | PARTIAL | master-data-pages.test.tsx: list and export visibility | Forms, dialogs and filters not tested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | SQLite: full suite passes; dev database integrity and FK checks passed in the first review | No PostgreSQL server is available on this machine | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

## 3. Remaining task list

| Task ID | Table | Checkpoint | Issue | Required action | Priority | Dependency |
|---|---|---|---|---|---|---|
| T-01 | All | 02 | The original field definitions are not in the repository or this task | Owner supplies them; compare field by field | High | Owner |
| T-02 | countries | 08 | Resolved: the owner was approved to maintain master data | None; other users need a role grant | Low | — |
| T-03 | All | 08 | One coarse permission; local open access | Set MASTER_DATA_OPEN_ACCESS=false when ready (the owner keeps access); decide on view/manage permissions | High | Owner |
| T-04 | All | 09 | No before-and-after values; refused attempts are not logged | Approve the audit detail table below | High | Owner |
| T-06 | public_holidays | 06 | Duplicate holidays can be saved | Approve the uniqueness rule below | Medium | Owner |
| T-07 | All | 04, 05 | Missing database checks | Approve new constraint migrations after T-01 | Medium | T-01 |
| T-08 | country_locales, area translations | 06 | No Form Request | Decide whether one is wanted | Low | Owner |
| T-09 | All | 16, 21 | Forms and dialogs untested | Add dialog and form component tests | Medium | — |
| T-10 | All | 18 | Dialogs and English walk-through unchecked | Browser pass over dialogs in three languages | Medium | — |
| T-11 | All with exports | 19 | Reports have no recorded approval | Approve, or ask for them to be switched off | Medium | Owner |
| T-12 | All | 22 | PostgreSQL never run | Provide an approved disposable PostgreSQL database | Medium | Owner |
| T-13 | All | 23 | No acceptance | Owner acceptance per table, then STOP | Low | All others |
| T-14 | country_locales, area translations | 11–15, 17, 19 | Applicability undecided | Approve "not applicable" or request the screens | Low | Owner |

## 4. Decisions waiting for the owner

### Administrator access (decided 2026-12-01)
The owner chose user 1 and approved access in code. The configured owner (`ROLE_PERMISSION_OWNER_ID`) now passes the master data and country write checks. A role grant was not possible: nobody can assign a role to themselves, `platform_admin` is a protected system role, and user 1's email is not verified. No role, grant or permission was changed in the database, and exports stay as they were.

Still to decide: when to set `MASTER_DATA_OPEN_ACCESS=false` in the local `.env`. The owner keeps access; other users (user 2 included) would then need a role grant.

### Audit detail (T-04)
Proposed: a new append-only table linked to `audit_logs` (audit record, field, old value, new value). It leaves existing audit rows and their integrity hashes unchanged. Needs approval because it is a schema change.

### Public holiday uniqueness (T-06)
Proposed rule: one row per country, area (empty means nationwide), date and name. Two different holidays on one date stay possible. It needs a validation rule and two partial unique indexes (with and without an area), after checking existing rows.

### Reports (T-11)
| Table | PDF and Excel today | Approval on record |
|---|---|---|
| countries | Built, blocked (403) | None |
| currencies, locales, administrative_areas, license_types, identity_document_types, public_holidays, tax_codes | Built and **enabled** | None |
| country_locales, administrative_area_translations | None | None |

No export was added, enabled or disabled in this pass. Seven are enabled without a recorded approval.

## 5. Schema verification (T-01)
Not completed: the original field definitions were not supplied and are not in the repository. What the database and tests show:
- countries.iso2 is the primary key. Migrations declare CHAR(2)/CHAR(3); Laravel creates them as `varchar` on SQLite, so SQLite enforces no length. PostgreSQL would use CHAR, which was not run.
- Newer tables declare CHAR(2) when referencing countries.iso2; the SQLite foreign key check passed.
- countries.iso3 is nullable and unique; several empty values are allowed (CountrySchemaTest). The development country has no ISO3.
- No applied migration or primary key was changed. No migration was added.

## 6. What changed in this pass
- Countries create, edit and status change work for the configured owner or a user with a role grant. Exports stay blocked. `BlockCountryMutationsAndExports` became `BlockCountryExports`.
- Audit events for all 10 tables (new `app/Services/Audit/MasterDataAudit.php`, called from the services).
- Public holiday writes are transactional. Search fix was committed earlier (ae050fa).
- Hidden direction-override and control characters are rejected in country, currency and locale text.
- Tests: new `MasterDataAuditTest.php` and `master-data-pages.test.tsx`; one sidebar test; the two isolated database test bases now create `audit_logs`.
- Correction to the first review: the Countries page was **not** showing Add or Export buttons that fail. The controller already hid them; step 16 should not have been marked failed.

Outside the 10 tables: the five P02 translation tables (country, currency, license type, identity type, tax code) have recorded audit events since 2026-12-01, and saving country translations needs the owner or a role grant.

## 7. Test results
| Check | Result |
|---|---|
| `php artisan test` (full) | 722 passed |
| `npm test` | 135 component tests and 4 countries query tests passed |
| `npm run types:check` | Passed |
| `npm run build` | Passed |
| Browser, disposable SQLite database | Countries create worked; eight list pages checked in Dari and Pashto, no console errors |
| PostgreSQL | Not run: no server available and none approved |

The browser database and server settings were removed afterwards. The development database was not written to.
### R1.2 countries — inspection and approval gate (3 December 2026)

#### Countries checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete | Existing migration, Country model, protected routes, transactional CountryService, CountryQueryService and React page. Legacy fields: iso2, english_name, is_active, later nullable unique iso3. No prerequisite table. |
| 2 — Approve | Awaiting written approval | Recommend retaining the four-column schema and ISO2 key, leaving exports blocked unless an audience is explicitly approved. No new migration is proposed for that scope. Any DB guard or access-policy change needs its own approval. |
| 3 — Schema | Existing SQLite schema verified | Batch 2, ISO2 PK, nullable unique ISO3, required name and active flag. Prior disposable replay and ISO3 regressions passed. SQLite does not enforce the declared widths or ISO format; application rules do. No factory or seeder added. |
| 4 — Access and logic | Existing behavior verified; policy scope open | Validated, audited transactions; writes require the dedicated countries permission. Reads use the shared master-data gate. Sorting and paging already tested. No deletion or access change proposed. |
| 5 — Screen | Partially verified | List, forms, search, pagination, loading, empty and validation states exist. Interactive edit/status, denied state and full English/Dari/Pashto RTL checks remain open. PDF/XLSX code exists but both endpoints remain blocked. |
| 6 — Test | SQLite passed; PostgreSQL required for closure | Reuse 66 backend tests/759 assertions and four frontend query tests. An approved disposable PostgreSQL target and a passing run remain mandatory; none was approved by this refresh. No tests rerun or data changed. |

- **Existing:** The countries migration and model already use the four requested columns: `iso2 CHAR(2)` primary key, nullable unique `iso3 CHAR(3)`, required `english_name VARCHAR(120)`, and required `is_active`. Form Requests and `CountryService` handle validated audited writes; `CountryQueryService` provides server search, sorting, filters and pagination. The React page and country-language dialog exist. No dedicated factory or country seeder was found. There is no prerequisite table.
- **Legacy migration-defined fields:** `iso2`, `english_name`, and `is_active` were created by `2026_10_14_041416_create_v4_reference_catalog_tables.php` in the legacy repository; `2026_10_15_120000_align_countries_master_table.php` added nullable unique `iso3` and database-level validation. No live legacy database was queried.
- **Remaining and cause:** The current SQLite declarations do not enforce code width or format at the database layer, although app validation and nullable/duplicate ISO3 tests exist. PDF and XLSX code and routes exist but are deliberately blocked pending approval. Country reads still follow the shared master-data switch; writes require the dedicated grant. Browser verification of edit/status dialogs and approval of the country-language extension remain open.
- **Proposed scope:** Retain the four columns, ISO2 key and ISO3 uniqueness. Do not rebuild export tooling; approve the export audience before enabling existing endpoints. Decide whether a forward-only SQLite integrity guard and default-deny read policy are required; neither is implied by approval of the existing schema.
- **Verification and closure:** Earlier SQLite and browser evidence is documented above, not rerun here. An approved disposable PostgreSQL target and passing PostgreSQL results are mandatory for closure. Only this review changed; no migration or access change was made. Awaiting written approval and a disposable PostgreSQL target; currencies have not started.
- **SQLite rerun:** 66 tests and 759 assertions passed on disposable in-memory SQLite across country schema, service, HTTP, query, locale integration and master-data audit. All four frontend query tests passed. No persistent database, export policy or application code changed. PostgreSQL was not run and remains required for closure; no new interactive browser check ran.
### R1.2 currencies — inspection and approval gate (3 December 2026)

#### Currencies checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete | Current migration, Currency model, routes, CurrencyService and React page are in place. Legacy fields: code, name, minor_units, symbol and is_active; current english_name maps to legacy name. No upstream table required. |
| 2 — Approve | Approved for retained schema | Prior written confirmation retains the five columns. No catalog enforcement, DB guard or access-policy change approved. |
| 3 — Schema | Verified for existing SQLite contract | Read-only check confirmed batch 2, code PK, required english_name/minor_units/is_active, nullable symbol and no scoped FK violations. Prior disposable replay stands. No duplicate migration, factory or seed data added. |
| 4 — Access and logic | Existing behavior verified; policy scope open | Shared master-data gate is closed by default. Form Requests and transactional audited writes exist. Codes must be three uppercase letters and minor units 0–4; ISO 4217 membership and per-code precision are not enforced. Translated labels are stored separately. |
| 5 — Screen | Partially verified | React list, forms, search and pagination exist; source shows validation, empty and disabled-submit states. Dedicated list loading and access-denied presentation plus interactive English/Dari/Pashto RTL checks are not verified. |
| 6 — Test | SQLite evidence reused | Prior run passed 67 tests / 797 assertions, including create/update and master-data audit. No duplicate run. Final owner acceptance remains pending; no application or database changes. |

- **Existing:** The create migration matches all five requested fields and the CHAR(3) primary key. The Currency model, protected routes, Form Requests, transactional and audited service, server search/sort/pagination, and React list and forms exist. Translated labels are separate from the currency code and numeric minor units. No dedicated factory or currency seeder was found. There is no prerequisite table.
- **Legacy migration-defined fields:** `code`, `name`, and `minor_units` in `2026_10_14_041416_create_v4_reference_catalog_tables.php`, with `symbol` and `is_active` added by `2026_10_15_130000_align_currencies_master_table.php`. The current `english_name` maps to legacy `name`. Legacy alignment adds database validation and identity protection. No live legacy database was queried.
- **Remaining and cause:** The current request rules enforce uppercase three-letter syntax and a 0–4 minor-unit range, not membership in an ISO 4217 catalog or a per-code precision match. The database migration does not add equivalent format or range checks. View/write/export share the master-data gate (closed by default; a development switch can open access); translation writes have an additional gate. Do not equate that with distinct currency permissions.
- **Proposed scope:** Retain the five-column contract. Confirm whether ISO validation means syntax or an approved catalog with a policy for historical/custom codes and minor-unit exceptions. Approve any additive database guard or differentiated access policy separately. Verify create/update audit and dialog behavior, including English/Dari/Pashto and RTL, without rebuilding existing UI.
- **Verification and closure:** Existing currency schema, service, validation and HTTP suites were reviewed; no fresh tests or migrations ran here. Only this review changed. Awaiting written approval; country_translations has not started.
- **Owner confirmation and SQLite rerun:** Owner confirmed retaining the current five-column contract. No catalog enforcement, database guard, or access-policy change was authorized or made. CurrencySchemaTest, CurrencyValidationTest, CurrencyServiceTest, CurrencyHttpTest and MasterDataAuditTest passed on disposable in-memory SQLite (67 tests, 797 assertions). No new interactive browser check ran. No persistent database or application code changed. Final acceptance is pending; country_translations has not started.
