# P01 module review

Inspection only, 2026-11-30. No source, database, migration or permission was changed; this report is the only file added.

Percentages count VERIFIED checkpoints out of 23 per table. No checkpoint has an approved "not applicable", so all 230 are applicable.
The expected result for step 22 was blank in the request; it is read as "disposable SQLite and approved PostgreSQL".

## 1. Module status summary

| Table | Completed steps | Remaining steps | Progress | Status |
|---|---|---|---|---|
| P01.01 countries | 8 | 15 | 35% | FAILED checkpoints: 4 |
| P01.02 currencies | 11 | 12 | 48% | Implemented, not accepted |
| P01.03 locales | 11 | 12 | 48% | Implemented, not accepted |
| P01.04 country_locales | 5 | 18 | 22% | Implemented, not accepted |
| P01.05 administrative_areas | 12 | 11 | 52% | Implemented, not accepted |
| P01.06 administrative_area_translations | 5 | 18 | 22% | Implemented, not accepted |
| P01.07 license_types | 12 | 11 | 52% | Implemented, not accepted |
| P01.08 identity_document_types | 12 | 11 | 52% | Implemented, not accepted |
| P01.09 public_holidays | 8 | 15 | 35% | FAILED checkpoints: 1 |
| P01.10 tax_codes | 12 | 11 | 52% | Implemented, not accepted |

## 2. Individual table review

### P01.01 — countries

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: iso2 PK, iso3 (nullable, unique), english_name, is_active | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | SQLite stores iso2/iso3 as varchar with no length or format check | T-07 |
| 06 | Validation | PARTIAL | Store/Update Form Requests; ISO2/ISO3 upper-case rules | english_name has no SafeText rule; ISO codes are not trimmed or upper-cased | T-08 |
| 07 | Service | PARTIAL | CountryService tested directly | Unreachable over HTTP | T-02 |
| 08 | Authorization | FAILED | BlockCountryMutationsAndExports always returns 403 | No permission can create, change, change status or export countries | T-02 |
| 09 | Audit | MISSING | No audit call in CountryService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | FAILED | CountryHttpTest asserts 403 even with open access | Create, update, status and export endpoints are unusable | T-02 |
| 11 | Listing | VERIFIED | CountryQueryService (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | FAILED | countries/index.tsx offers Add country and Export buttons (code reading) | The offered actions are refused with 403 | T-02 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | FAILED | BlockCountryMutationsAndExports always returns 403 | Export endpoints refused; approval also unrecorded | T-02 |
| 20 | Backend testing | PARTIAL | Country tests pass | Successful write and export paths cannot be tested over HTTP | T-02 |
| 21 | Frontend testing | PARTIAL | countries-query.test.mjs: 4/4 with node --test | Covers only the query helper, not the page or forms | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.02 — currencies

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: code PK, english_name, symbol, minor_units, is_active | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on code format or minor_units range | T-07 |
| 06 | Validation | PARTIAL | Store/Update Form Requests | No SafeText rule on names/symbols (other master tables have it) | T-08 |
| 07 | Service | VERIFIED | CurrencyService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in CurrencyService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | CurrencyQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: CurrencySchema, CurrencyService, CurrencyHttp, CurrencyValidation | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.03 — locales

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: code PK, english_name, text_direction, is_active, native_name, default_calendar_code, default_numbering_system_code | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on text_direction or code format | T-07 |
| 06 | Validation | PARTIAL | Store/Update Form Requests | No SafeText rule on names/symbols (other master tables have it) | T-08 |
| 07 | Service | VERIFIED | LocaleService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in LocaleService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | LocaleQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: LocaleSchema, LocaleService, LocaleHttp, LocaleQuery, LocaleFields | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.04 — country_locales

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: country_code + locale_code PK, is_default; FKs restrict; one default per country (partial unique index) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | PARTIAL | Pivot used through Country::locales(); no pivot model | is_default has no cast | T-07 |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | Is_default has no boolean check | T-07 |
| 06 | Validation | PARTIAL | Validated in the controller/service | No Form Request | T-08 |
| 07 | Service | VERIFIED | CountryLocaleService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in CountryLocaleService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | POST, DELETE and PATCH default routes, tested | — | — |
| 11 | Listing | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 12 | Search | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 13 | Sorting | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 14 | Filtering | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 15 | Pagination | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 16 | React interface | NOT VERIFIED | Dialog on the parent page | No component test or browser check | T-09 |
| 17 | Sidebar | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | Managed in a per-country panel; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 20 | Backend testing | VERIFIED | Passing: CountryLocaleTest (11 tests) | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.05 — administrative_areas

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, parent_id, level_code, area_code, canonical_name, is_active; same-country parent FK | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on blank names; parent cycles are prevented only by the application (if at all) | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | AdministrativeAreaService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in AdministrativeAreaService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | AdministrativeAreaQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: AdministrativeAreaSchema, Service, Http | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.06 — administrative_area_translations

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: area_id + locale_code PK, display_name | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check against a blank display_name | T-07 |
| 06 | Validation | PARTIAL | Validated in the controller/service | No Form Request | T-08 |
| 07 | Service | VERIFIED | AdministrativeAreaTranslationService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in the translation service | Translation changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 12 | Search | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 13 | Sorting | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 14 | Filtering | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 15 | Pagination | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 16 | React interface | NOT VERIFIED | Dialog on the parent page | No component test or browser check | T-09 |
| 17 | Sidebar | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | Edited through the area translation sync; no standalone listing, search, sidebar entry or export | Needs an approved "not applicable" decision | T-14 |
| 20 | Backend testing | PARTIAL | Exercised inside AdministrativeArea tests | No dedicated test file | T-09 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.07 — license_types

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, code, name, applies_to, is_active; unique (country, code) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on applies_to or code format | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | LicenseTypeService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in LicenseTypeService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | LicenseTypeQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: LicenseTypeSchema, Service, Http, Translation | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.08 — identity_document_types

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, code, name, optional_format_regex, is_active; unique (country, code) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on code format or blank name | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | IdentityDocumentTypeService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in IdentityDocumentTypeService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | IdentityDocumentTypeQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: IdentityDocumentTypeSchema, Service, Http, Translation | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.09 — public_holidays

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, administrative_area_id, holiday_date, name, status | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | No database check on status and no uniqueness: the same holiday can be stored twice | T-07 |
| 06 | Validation | PARTIAL | Rules live in PublicHolidayService | No Form Request; no duplicate rule | T-06 |
| 07 | Service | PARTIAL | save() and updateStatus() | No transaction or lock; duplicates allowed | T-06 |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in PublicHolidayService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | PublicHolidayQuery (server side) | — | — |
| 12 | Search | FAILED | Reproduced: "%", "_" and "!" return 0 rows where 1 matches | addcslashes() escapes with backslash while the query declares ESCAPE '!' | T-05 |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | PARTIAL | PublicHolidayTest passes | Does not catch the search bug or duplicates | T-05 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

### P01.10 — tax_codes

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Columns: id, country_code, code, description, rate_percent, effective_from, effective_to; unique (country, code, from) | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | No original approved schema or approval record found in the repository (README, migrations) | Cannot compare against the approved definition | T-01 |
| 03 | Migration | VERIFIED | Migration present, applied on the development database; schema/feature tests pass | — | — |
| 04 | Model | VERIFIED | Eloquent model present and exercised by tests | — | — |
| 05 | Database tests | PARTIAL | Tests pass on SQLite | Rate, date-order and code checks exist for PostgreSQL only; SQLite has none | T-07 |
| 06 | Validation | VERIFIED | Form Request / validation rules, exercised by tests | — | — |
| 07 | Service | VERIFIED | TaxCodeService with transactions, exercised by tests | — | — |
| 08 | Authorization | PARTIAL | Routes use auth + can:manage-master-data; forbidden cases tested | One coarse permission; .env open access admits any active platform user; no role holds it; service has no gate | T-03 |
| 09 | Audit | MISSING | No audit call in TaxCodeService, its controller, or a model observer | Create, change and status changes leave no audit record | T-04 |
| 10 | Controller/routes | VERIFIED | Routes protected and exercised by HTTP tests | — | — |
| 11 | Listing | VERIFIED | TaxCodeQuery (server side) | — | — |
| 12 | Search | VERIFIED | Escaped LIKE search | — | — |
| 13 | Sorting | VERIFIED | Allow-listed sort columns with a stable tie-breaker | — | — |
| 14 | Filtering | VERIFIED | Allow-listed filters | — | — |
| 15 | Pagination | VERIFIED | Server-side pagination with bounded page sizes | — | — |
| 16 | React interface | NOT VERIFIED | React page and form component exist | No component test and no browser check in this review | T-09 |
| 17 | Sidebar | NOT VERIFIED | Sidebar entry present in app-sidebar.tsx | app-sidebar test does not cover master-data links; not checked in a browser | T-09 |
| 18 | Multilingual | PARTIAL | All t() keys on the page exist in Dari and Pashto; dir attributes present | RTL/LTR layout not checked in a browser | T-10 |
| 19 | Reports | AWAITING APPROVAL | PDF and Excel export routes and exporter exist | No record that these reports were approved | T-11 |
| 20 | Backend testing | VERIFIED | Passing: TaxCodeSchema, Service, Http, Translation | No audit assertions (audit is missing) | T-04 |
| 21 | Frontend testing | MISSING | No frontend component test for this page | Forms and UI untested | T-09 |
| 22 | Database acceptance | NOT VERIFIED | In-memory SQLite tests pass; development database integrity and FK checks pass | No PostgreSQL run for this table | T-12 |
| 23 | Final approval | AWAITING APPROVAL | No acceptance record found | Owner acceptance outstanding | T-13 |

## 3. Remaining task list

| Task ID | Table | Checkpoint | Issue | Required action | Priority | Dependency |
|---|---|---|---|---|---|---|
| T-01 | All | 02 | No approved field definitions on record | Owner supplies or confirms the schema per table; record it in the repository | High | — |
| T-02 | countries | 07, 08, 10, 16, 19 | All country writes and exports return 403 | Approve the permission to use, then replace the unconditional block; until then hide the buttons | Critical | T-03 |
| T-03 | All | 08 | One coarse permission; local open access; no role holds it | Approve view/manage permissions per table; add service-level checks; set MASTER_DATA_OPEN_ACCESS=false after granting roles | High | Permission approval |
| T-04 | All | 09, 20 | No audit records for master-data changes | Record create, update, status and translation changes in the existing audit log, with tests | High | T-01 |
| T-05 | public_holidays | 12, 20 | Search with %, _ or ! finds nothing | Escape with the declared "!" character; add a regression test | High | — |
| T-06 | public_holidays | 06, 07 | Duplicate holidays allowed; no transaction | Approve the uniqueness rule, then add it in validation and the database | Medium | T-01 |
| T-07 | All | 04, 05 | Missing database checks (SQLite and PostgreSQL) | Approve and add constraints in new migrations after checking existing rows | Medium | T-01 |
| T-08 | countries, currencies, locales, country_locales, area translations | 06 | Inconsistent text safety and Form Requests | Apply SafeText; normalise ISO codes; add Form Requests where wanted | Medium | — |
| T-09 | All | 16, 17, 20, 21 | No frontend component tests for any P01 page | Add page/form tests and sidebar assertions | Medium | T-02 |
| T-10 | All | 16, 17, 18 | Browser behaviour and RTL/LTR unchecked | Walk through each page on a disposable database in English, Dari and Pashto | Medium | T-02 |
| T-11 | All with exports | 19 | Exports built without a recorded approval | Owner approves or removes each report; verify file contents | Low | — |
| T-12 | All | 22 | PostgreSQL never run for P01 | Run migrations and tests on an approved disposable PostgreSQL database | Medium | Approved database; T-07 |
| T-13 | All | 23 | No acceptance | Owner acceptance per table, then STOP | Low | All others |
| T-14 | country_locales, area translations | 11–15, 17, 19 | Applicability undecided | Approve "not applicable" or request the screens | Low | — |

## 4. Final summary

- **Verified checkpoints:** 96 of 230.
- **Remaining checkpoints:** 134.
- **By status:** VERIFIED 96, PARTIAL 42, FAILED 5, MISSING 19, NOT VERIFIED 27, AWAITING APPROVAL 41.
- **Overall completion:** 41.7%.

### Bugs and security issues
1. Countries create, update, status change and export return 403 for every user, while the page still offers them.
2. Public holiday search fails for "%", "_" and "!".
3. Master data has one coarse permission. The local .env opens it to any active platform user outside production. No role grants it, so with open access off nobody can use these screens, the owner included.
4. No P01 change is audited.
5. Duplicate public holidays can be stored.

### Countries ISO3 compatibility and CHAR(2) versus VARCHAR(2)
- iso3 is nullable and unique, validated as three upper-case letters when given. The one development row has no ISO3. Whether ISO3 must become required is an owner decision; it would need a backfill first.
- The migrations declare CHAR(2)/CHAR(3). Laravel's SQLite grammar creates them as varchar, so SQLite enforces no length. On PostgreSQL they are CHAR. No VARCHAR(2) column was declared.
- Newer tables declare CHAR(2) when referencing countries.iso2 (branches, clinic addresses, legal entities, dentists, cross-border approvals, plan prices); older P01 tables show varchar in SQLite. Both have text affinity, and the foreign key check passes. PostgreSQL behaviour was not run.

### countries-query.test.mjs
The file uses the node:test API, which the main Vitest-based runner cannot read as a suite. It is now excluded in vite.config.ts and run by `npm test` through `node --test`. Verified in this review: 4 of 4 pass. A plain `vp test run` no longer includes it, so use `npm test`.

### Missing functionality
- A usable way to maintain countries.
- Audit records.
- Approved fine-grained permissions.
- Duplicate protection for public holidays.

### Missing tests
- Frontend component and form tests for all eight P01 pages and their dialogs.
- Holiday search with wildcard characters, and duplicate holidays.
- Audit tests, PostgreSQL tests, browser and RTL checks.

### Pending owner approvals
Schema definitions (T-01); the country write permission (T-02); permission design (T-03); holiday uniqueness (T-06); new constraints (T-07); reports (T-11); a PostgreSQL database (T-12); "not applicable" decisions (T-14); final acceptance (T-13).

### Recommended implementation order
1. T-05 (isolated bug).
2. T-01 and T-03 decisions.
3. T-02 (countries).
4. T-04 (audit).
5. T-06, T-07, T-08, in table order P01.01 to P01.10.
6. T-09, T-10.
7. T-11, T-12, T-14, then T-13.

### How this was checked
Read: the P01 migrations, development database structure (read-only), services, query classes, controllers, routes, translation files and test files. Run: 306 backend tests matching P01 areas passed (3,930 assertions); countries-query.test.mjs passed 4 of 4. Not done: browser checks, PostgreSQL, and line-by-line review of every React page and exporter. "Verified" means evidence from code plus passing tests on SQLite, not owner acceptance. The test filter matched by area name; it is not the full suite.
