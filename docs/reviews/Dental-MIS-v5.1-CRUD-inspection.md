# Dental MIS v5.1 — CRUD and development inspection

## Table 01 — locales (3 December 2026)

Inspection only. This entry distinguishes current evidence from the historical P01 review. No application file, migration, or persistent record changed.

### A. Schema

| Field                         | Migration intent                          | Applied SQLite                  |
| ----------------------------- | ----------------------------------------- | ------------------------------- |
| code                          | VARCHAR(20), required, primary key        | VARCHAR, NOT NULL, PK           |
| english_name                  | VARCHAR(100), required                    | VARCHAR, NOT NULL               |
| text_direction                | VARCHAR(3), required; application LTR/RTL | VARCHAR, NOT NULL               |
| is_active                     | BOOLEAN, required, default true           | TINYINT(1), NOT NULL, default 1 |
| native_name                   | VARCHAR(120), optional                    | Nullable VARCHAR                |
| default_calendar_code         | VARCHAR(32) on PostgreSQL, optional       | Nullable VARCHAR                |
| default_numbering_system_code | VARCHAR(32) on PostgreSQL, optional       | Nullable VARCHAR                |

- Migration ledger: create table batch 3, v5.1 extension batch 4, presentation-width migration batch 5. Width migration deliberately does not rebuild SQLite. The extension's review authorization is not final schema acceptance.
- Primary key supplies the only unique index. No outgoing FK, secondary index, table CHECK or table-owned trigger was observed. SQLite declarations do not enforce length, allowed direction, boolean domain or presentation-code membership. Eloquent protects code changes; incoming FKs restrict referenced identities, but unreferenced direct SQL writes are not equivalently protected.
- Read-only workspace SQLite: five rows, all active; integrity check OK, FK check empty. Found 24 incoming FKs to locales.code, all restrictive on update and delete. Examples: users, clinics and branches, country locales, translations and tutorials.
- LocaleSeeder exists and is covered by tests. No dedicated locale factory was found. Creation of a language row does not itself supply interface translations.

### B. CRUD

| Operation | Backend                                                                                                 | Frontend                                             | Authorization                                                        | Audit                                                                 | Testing                                       | Overall status                                |
| --------- | ------------------------------------------------------------------------------------------------------- | ---------------------------------------------------- | -------------------------------------------------------------------- | --------------------------------------------------------------------- | --------------------------------------------- | --------------------------------------------- |
| Create    | Validated supported codes, duplicate protection, transactional persistence                              | Form exists; interactive submission not reverified   | Shared authenticated master-data gate; no locale-specific write gate | Signed creation event                                                 | Schema, service, HTTP and audit suite         | PARTIALLY IMPLEMENTED                         |
| Read      | Paginated list and internal single-record retrieval; no public show route                               | List rendered historically                           | Shared gate; language switch is separate                             | No read-event requirement evidenced                                   | HTTP list, search and query tests             | VERIFIED for existing list/retrieval contract |
| Update    | Validated immutable code, activation/deactivation and fallback/default protections                      | Edit/status controls exist; browser paths unverified | Shared gate; service does not independently authorize an actor       | Signed successful writes; no locale field diffs passed by the service | Service, HTTP and presentation tests          | PARTIALLY IMPLEMENTED                         |
| Delete    | No delete route or service operation. Dependent rows restrict deletes; no blanket database delete guard | No delete action                                     | HTTP delete denied under tested routes                               | No deletion event expected from current routes                        | HTTP absence and dependent integrity evidence | AWAITING APPROVAL of no-delete contract       |

### C. Development checkpoints

| Step | Checkpoint             | Status                | Evidence                                                                                                                                              | Remaining issue                                                        | Required action |
| ---- | ---------------------- | --------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------- | --------------- |
| 01   | Project inspection     | VERIFIED              | Current migration, ledger, model, route, controller, service and page reconciled                                                                      | None                                                                   | —               |
| 02   | Schema and FK approval | AWAITING APPROVAL     | Review-authorized extension; read-only FK inventory                                                                                                   | No final schema decision found                                         | L01             |
| 03   | Migration              | VERIFIED              | Ledger batches 3–5; fresh disposable SQLite suite passed                                                                                              | PostgreSQL behavior not tested here                                    | L07 if required |
| 04   | Model                  | VERIFIED              | LocaleSchemaTest exercises identity, mapping and casts                                                                                                | None for current model                                                 | —               |
| 05   | Database tests         | PARTIALLY IMPLEMENTED | PK, constraints exercised by LocaleSchemaTest; workspace FK check empty                                                                               | Database lacks app-equivalent domain/identity checks                   | L01             |
| 06   | Validation             | VERIFIED              | LocaleSchemaTest, LocaleFieldsTest and LocaleHttpTest cover supported codes, duplicate/immutable code, text and optional values                       | Browser error copy not checked                                         | L04             |
| 07   | Service                | VERIFIED              | LocaleServiceTest and LocaleFieldsTest exercise transaction-backed maintenance and fallback                                                           | No generic delete operation                                            | L01             |
| 08   | Authorization          | PARTIALLY IMPLEMENTED | LocaleHttpTest verifies guest/default denial and production switch behavior                                                                           | Shared gate; no independent service authorization                      | L02             |
| 09   | Audit                  | PARTIALLY IMPLEMENTED | MasterDataAuditTest covers locale creation events; service invokes audit within its write transaction                                                 | Locale-specific diff/refusal policy and rollback proof not established | L03             |
| 10   | Controller/routes      | VERIFIED              | LocaleHttpTest exercises list, store, update, status and missing delete                                                                               | None for current routes                                                | —               |
| 11   | Listing                | VERIFIED              | HTTP list projects seven fields and options                                                                                                           | None                                                                   | —               |
| 12   | Search                 | VERIFIED              | LocaleHttpTest exercises search and filters                                                                                                           | None for current contract                                              | —               |
| 13   | Sorting                | VERIFIED              | LocaleQueryTest covers allowlist, fallback and tie-breaking                                                                                           | None                                                                   | —               |
| 14   | Filtering              | VERIFIED              | LocaleHttpTest covers direction/status filtering                                                                                                      | None for current contract                                              | —               |
| 15   | Pagination             | VERIFIED              | LocaleQuery server paginator and tested HTTP pagination metadata                                                                                      | Interactive navigation not rechecked                                   | L04             |
| 16   | React interface        | PARTIALLY IMPLEMENTED | Historical list rendering and browser observation; forms present                                                                                      | Create/edit/status, empty/error states not walked end to end           | L04             |
| 17   | Sidebar                | VERIFIED              | Historical app-sidebar test covers link visibility with and without access                                                                            | Not rerun                                                              | —               |
| 18   | Multilingual           | PARTIALLY IMPLEMENTED | LocaleFieldsTest covers locale availability/fallback; historical Dari/Pashto RTL list checks                                                          | Full English/Dari/Pashto form and RTL interaction evidence missing     | L04             |
| 19   | Reports                | AWAITING APPROVAL     | Existing PDF/XLSX endpoints covered by LocaleHttpTest                                                                                                 | No recorded approval for report audience; endpoints use shared gate    | L05             |
| 20   | Backend testing        | VERIFIED              | 64 tests, 1,128 assertions passed across LocaleSchema, LocaleService, LocaleHttp, LocaleQuery, LocaleFields and MasterDataAudit tests                 | Additional policy-specific regressions after decisions                 | L01–L03         |
| 21   | Frontend testing       | PARTIALLY IMPLEMENTED | Historical list/static rendering and sidebar tests in P01 review                                                                                      | Form submissions, failures and status changes unverified in browser    | L04             |
| 22   | Database acceptance    | VERIFIED              | Disposable SQLite only: testing environment, no config cache, PDO SQLite and main database file empty before refresh, as asserted in LocaleSchemaTest | PostgreSQL is not covered by this result                               | L07 if required |
| 23   | Final approval         | AWAITING APPROVAL     | No final acceptance record found                                                                                                                      | Owner sign-off outstanding                                             | L06             |

### D. Remaining work

| ID  | Remaining issue                                                      | Required task                                                                                                                                          | Priority | Dependency                            | Approval required      |
| --- | -------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ | -------- | ------------------------------------- | ---------------------- |
| L01 | Final schema, direct-write invariants and deletion policy unresolved | Confirm seven columns, code FK target, no-delete/deactivation policy, and whether DB checks are required; preflight existing records before any change | High     | Referencing tables                    | Yes                    |
| L02 | Shared access gate and service trust boundary                        | Confirm intended reader/writer roles and whether to split gates or require actor authorization in the service                                          | High     | P03                                   | Yes                    |
| L03 | Incomplete locale-specific audit evidence                            | Decide diff and refused-event policy; verify create/edit/status attribution and locale rollback using disposable SQLite                                | Medium   | Audit policy and audit detail storage | Yes for policy changes |
| L04 | Incomplete interactive evidence                                      | Verify create/edit/status, duplicate/validation/access errors, and English LTR/Dari and Pashto RTL on isolated data                                    | Medium   | Disposable test app                   | No policy change       |
| L05 | Existing exports have no documented sign-off                         | Confirm permitted audience and formats; do not broaden access                                                                                          | High     | L02                                   | Yes                    |
| L06 | Final acceptance absent                                              | Review the evidence and remaining limits and obtain written acceptance                                                                                 | High     | Approved scope verified               | Yes                    |
| L07 | Prior P01 review noted PostgreSQL gap                                | If retained as a release requirement, use approved disposable PostgreSQL; do not treat SQLite as parity                                                | Medium   | Owner-provided target                 | Yes                    |

### E. Completion

**14 of 23 verified (60.9%)**; 6 partially implemented; 3 awaiting approval; 0 implemented–unverified, failed, missing, blocked or approved non-applicable. CRUD is partial overall; final acceptance is pending. Recommended order after approval: confirm schema/access/export contracts, close audit evidence, verify interactive flows, and request final acceptance. The 25-table completion percentage is not yet calculable. Table 02 has not been inspected in this pass.

## Table 02 — permissions (3 December 2026)

Inspection only. The existing final owner acceptance in the P03.01 review is limited to SQLite. The earlier review counted a separate CRUD checkpoint; this report assesses CRUD separately and uses exactly 23 checkpoints.

### A. Schema

| Field       | Accepted contract                                | Read-only workspace SQLite                                           |
| ----------- | ------------------------------------------------ | -------------------------------------------------------------------- |
| id          | Required generated integer identity, primary key | INTEGER PRIMARY KEY AUTOINCREMENT, NOT NULL                          |
| code        | Required unique VARCHAR(120), immutable          | VARCHAR(120) NOT NULL; unique index and validation/identity triggers |
| description | Required nonblank VARCHAR(255)                   | VARCHAR(255) NOT NULL; nonblank CHECK and width/NUL guards           |
| sensitivity | Required VARCHAR(16), low/medium/high/critical   | VARCHAR(16) NOT NULL with enum CHECK                                 |

- Observed 90 permissions and zero FK violations. No outgoing FK or additional index beyond the unique code index. Four restrictive incoming delete FKs: permission_translations, role_permissions, role_permission_change_requests and role_permission_change_audits. On update, translations use RESTRICT; the other three use NO ACTION.
- Observed five table triggers: insert/update validation, immutable identity, replacement prevention and restricted deletion. The separate protected_permission_codes registry has a code PK and three guards denying insert/update/delete. SQLite widths rely on validation and triggers rather than type affinity.
- Ledger verified: base migration batch 11; catalog guards batch 58; audit detail table batch 57 and its replacement guard batch 59. Factory exists; trusted catalog synchronization is a separate operator path that previews by default. It was not invoked here.
- Legacy migration `2026_10_06_100719_create_permissions_table.php`: id, code (150, unique), module (indexed), action, nullable description, created_at and updated_at. The accepted current contract instead uses sensitivity, a shorter code and required description. Legacy source only; no legacy DB queried.

### B. CRUD

| Operation | Backend                                                                                 | Frontend                                    | Authorization                            | Audit                                       | Testing                                                           | Overall status |
| --------- | --------------------------------------------------------------------------------------- | ------------------------------------------- | ---------------------------------------- | ------------------------------------------- | ----------------------------------------------------------------- | -------------- |
| Create    | Validated custom namespace, duplicate prevention, transactional persistence             | Add form and duplicate refusal              | Definition gate and service recheck      | Signed success/refusal                      | Previously passed CustomPermissionTest and isolated browser       | VERIFIED       |
| Read      | Paginated catalog; no standalone public show route                                      | List and row controls                       | Separate catalog view gate               | No read-event requirement in accepted scope | Catalog, query and view-only browser evidence                     | VERIFIED       |
| Update    | Description/sensitivity only; immutable ID/code and protected definitions               | Edit allowed rows only                      | Definition gate and locked actor recheck | Signed change details and refusal evidence  | Prior service, direct DB and browser evidence                     | VERIFIED       |
| Delete    | Eligible unreferenced custom definitions only; restrict referenced or protected records | Delete confirmation; blocked actions hidden | Definition gate plus service/DB guards   | Signed deletion evidence and refusals       | Prior dependency, concurrency-error handling and browser evidence | VERIFIED       |

### C. Development checkpoints

| Step | Checkpoint             | Status                    | Evidence                                                                                                          | Remaining issue                                                                     | Required action      |
| ---- | ---------------------- | ------------------------- | ----------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------- | -------------------- |
| 01   | Project inspection     | VERIFIED                  | Current migration, ledger, model, route, service and page reconciled with P03.01                                  | None                                                                                | —                    |
| 02   | Schema and FK approval | VERIFIED                  | P03.01 records written SQLite approval; live four fields and dependency guards match                              | SQLite only                                                                         | P01 if scope expands |
| 03   | Migration              | VERIFIED                  | Live ledger; prior PermissionCatalogGuardMigrationTest rollback/reapply                                           | PostgreSQL guard unsupported                                                        | P01 if scope expands |
| 04   | Model                  | VERIFIED                  | Prior catalog/factory tests exercise sensitivity cast and relations                                               | None                                                                                | —                    |
| 05   | Database tests         | VERIFIED                  | Prior integrity tests cover immutable keys, replacement and all four reference refusals; current FK check empty   | None in SQLite scope                                                                | —                    |
| 06   | Validation             | VERIFIED                  | CustomPermissionTest covers immutable identifiers, custom namespace and invalid definitions                       | None                                                                                | —                    |
| 07   | Service                | VERIFIED                  | Prior custom CRUD and catalog preview/preservation tests                                                          | Operator sync remains trusted                                                       | —                    |
| 08   | Authorization          | VERIFIED                  | Distinct view/definition gates, direct-service actor recheck and prior denial tests; no implied role grants       | None in accepted scope                                                              | —                    |
| 09   | Audit                  | VERIFIED                  | Prior signed success/refusal, field differences, tamper detection and no-detail-storage tests                     | Signatures do not prove completeness                                                | —                    |
| 10   | Controller/routes      | VERIFIED                  | Current protected routes match prior tested GET/POST/PUT/DELETE paths                                             | None                                                                                | —                    |
| 11   | Listing                | VERIFIED                  | Prior HTTP/browser catalog listing with per-row capabilities                                                      | No standalone show required                                                         | —                    |
| 12   | Search                 | VERIFIED                  | Prior escaped code, description and enabled-language name query coverage; browser search                          | None                                                                                | —                    |
| 13   | Sorting                | VERIFIED                  | Prior allowlisted code/sensitivity and stable ties; browser sensitivity sort                                      | Reverse sort not walked in browser                                                  | P02 if requested     |
| 14   | Filtering              | VERIFIED                  | Prior sensitivity and language filter tests/browser evidence                                                      | Language filter was exercised through URL                                           | P02 if requested     |
| 15   | Pagination             | VERIFIED                  | Prior bounded sizes/filter retention and browser page 2                                                           | Page-size change not walked in browser                                              | P02 if requested     |
| 16   | React interface        | VERIFIED                  | Historical isolated browser create/edit/delete, protected and referenced rows, view-only restrictions             | Limited mobile coverage                                                             | P02 if requested     |
| 17   | Sidebar                | VERIFIED                  | Historical scoped Permissions navigation regression                                                               | None                                                                                | —                    |
| 18   | Multilingual           | VERIFIED                  | Historical English LTR, Dari/Pashto RTL and localized duplicate error; validation localization suite              | Translation editing and translated descriptions outside this table's accepted scope | Table 03 separately  |
| 19   | Reports                | NOT APPLICABLE — APPROVED | Owner explicitly excluded standalone PDF and Excel                                                                | None                                                                                | —                    |
| 20   | Backend testing        | VERIFIED                  | Historical full run 817 passed, 11,691 assertions; focused run 98 passed, 1,861 assertions                        | Not rerun in this pass                                                              | —                    |
| 21   | Frontend testing       | VERIFIED                  | Historical 161 component and four query tests, type check/build, and isolated browser acceptance                  | Accepted browser limits noted above                                                 | P02 if requested     |
| 22   | Database acceptance    | VERIFIED                  | Historical disposable SQLite suite and separate isolated browser database; current workspace read-only inspection | No PostgreSQL acceptance                                                            | P01 if scope expands |
| 23   | Final approval         | VERIFIED                  | Prior written owner acceptance on 3 December 2026 for SQLite, including approved reporting exclusion              | No acceptance for other drivers                                                     | P01 if scope expands |

### D. Remaining work

| ID  | Remaining issue                                                     | Required task                                                                                                                                              | Priority                | Dependency                     | Approval required |
| --- | ------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------- | ------------------------------ | ----------------- |
| P01 | Outside accepted scope: catalog guard migration stops on PostgreSQL | Before any PostgreSQL rollout, approve a compatibility design that preserves evidence and migration history, then verify on approved disposable PostgreSQL | High if rollout planned | PostgreSQL deployment decision | Yes               |
| P02 | Outside accepted scope: browser coverage limits                     | If requested, cover reverse sorting, page-size change and English/Pashto mobile layout                                                                     | Low                     | Isolated browser environment   | No policy change  |

No remaining work blocks the existing SQLite acceptance. Table 03 content and acceptance explicitly do not block permissions.

### E. Completion

**22 of 23 verified (95.7% of all checkpoints; 100% of applicable checkpoints)**; 1 approved non-applicable; 0 partial, implemented–unverified, failed, missing, blocked or awaiting approval. Controlled CRUD is verified and already accepted for SQLite. No fresh tests or migrations ran in this pass; prior verified work was not repeated. Table 03 has not started.

## Table 03 — permission_translations (3 December 2026)

### A. Schema

| Field         | Intended contract to confirm                                                | Applied SQLite                                                          |
| ------------- | --------------------------------------------------------------------------- | ----------------------------------------------------------------------- |
| permission_id | Required integer FK to permissions.id, part of PK                           | INTEGER NOT NULL; restrictive FK                                        |
| locale_code   | Required VARCHAR(20), part of PK; proposed retention of locales.code target | VARCHAR NOT NULL; restrictive FK to locales.code, not locales.id        |
| display_name  | Required; current service accepts up to 120 characters                      | VARCHAR NOT NULL; migration declares 160, SQLite does not enforce width |
| description   | Optional TEXT; service accepts up to 4,000 characters                       | Nullable TEXT                                                           |

- Observed composite PK (permission_id, locale_code), locale_code index, no other unique index, no table CHECK or table-owned trigger. Both parents restrict update and delete. Migration applied in batch 11; workspace has zero rows and no scoped FK violations. Factory exists; no approved production translation content was found.
- Legacy migration defines the same four base fields, with database text checks; a later legacy migration adds lifecycle fields including is_active and revision. No legacy database was queried. Current behavior is upsert and audited removal, not legacy lifecycle adoption.
- The prior P03.02 matrix predates current audit changes. The service now identifies the permission/language pair in the audit event and records signed field diffs where detail storage exists. Final schema and locale dependency sign-offs remain open.

### B. CRUD

| Operation | Backend                                                                        | Frontend                                      | Authorization                                   | Audit                                 | Testing                                           | Overall status              |
| --------- | ------------------------------------------------------------------------------ | --------------------------------------------- | ----------------------------------------------- | ------------------------------------- | ------------------------------------------------- | --------------------------- |
| Create    | Validated upsert of missing pair; DB prohibits duplicate rows                  | Embedded editor; browser save unverified      | Dedicated gate and service recheck              | Signed save and refusal               | Focused HTTP/service/DB passed                    | PARTIALLY IMPLEMENTED       |
| Read      | Parent list projects translations and resolved label; no standalone show route | Viewer editor rendering verified historically | Catalog view gate; no write controls for viewer | No required read event evidenced      | Search/filter/fallback and viewer-render evidence | VERIFIED for inherited read |
| Update    | Mutable display name/description only; active locale required                  | Embedded editor; interactive edit unverified  | Same write gate and actor recheck               | Signed field differences              | Focused identity/change test passed               | PARTIALLY IMPLEMENTED       |
| Delete    | Explicit translation removal only; inactive-locale cleanup supported           | Removal control; interactive flow unverified  | Same write gate and actor recheck               | Signed removal event on actual delete | Focused removal test passed                       | PARTIALLY IMPLEMENTED       |

### C. Development checkpoints

| Step | Checkpoint             | Status                | Evidence                                                                                             | Remaining issue                                                      | Required action |
| ---- | ---------------------- | --------------------- | ---------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------- | --------------- |
| 01   | Project inspection     | VERIFIED              | Current migration, model, protected routes, service and parent editor reconciled                     | None                                                                 | —               |
| 02   | Schema and FK approval | AWAITING APPROVAL     | Live composite key, restrictive FKs, and prior factory decision                                      | Final code-key and 160-DDL/120-service contract not accepted         | PT01            |
| 03   | Migration              | VERIFIED              | Batch 11 ledger and disposable migration replay                                                      | None for SQLite scope                                                | —               |
| 04   | Model                  | VERIFIED              | PermissionTranslation and factory/access suite                                                       | None in current relation-based workflow                              | —               |
| 05   | Database tests         | VERIFIED              | Composite uniqueness and restrictive FK tests passed                                                 | No DB text validation beyond nullability; policy open                | PT01            |
| 06   | Validation             | PARTIALLY IMPLEMENTED | Service validates SafeText, active locale, limits and forbidden identity fields                      | Service rules, not a dedicated Form Request; DB/app limits differ    | PT01            |
| 07   | Service                | VERIFIED              | Tested transactional upsert, inactive-locale cleanup, and enabled-language fallback                  | Confirm lifecycle contract at sign-off                               | PT01            |
| 08   | Authorization          | VERIFIED              | Dedicated gate, locked account recheck and unauthorized/deactivated denial tests                     | None in current behavior                                             | —               |
| 09   | Audit                  | VERIFIED              | Focused tests confirm locale-inclusive identity and signed change evidence; refusal paths exist      | No new audit requirement approved                                    | —               |
| 10   | Controller/routes      | VERIFIED              | Protected parent PUT/DELETE paths exercised by HTTP tests                                            | None                                                                 | —               |
| 11   | Listing                | VERIFIED              | Parent list includes enabled translations and canonical fallback                                     | Standalone list not part of current design                           | —               |
| 12   | Search                 | VERIFIED              | Focused test searches translated name through parent catalog                                         | None in inherited contract                                           | —               |
| 13   | Sorting                | PARTIALLY IMPLEMENTED | Inherits code/sensitivity ordering from tested permission page                                       | No localized-name sort; need owner decision on scope                 | PT02            |
| 14   | Filtering              | VERIFIED              | Focused HTTP test exercises locale-existence filter                                                  | None in inherited contract                                           | —               |
| 15   | Pagination             | VERIFIED              | PermissionPageTest exercises inherited server paginator                                              | No standalone translation pagination                                 | —               |
| 16   | React interface        | PARTIALLY IMPLEMENTED | Dedicated editor in parent page; historical viewer rendering                                         | Interactive save/remove and failure states unverified                | PT03            |
| 17   | Sidebar                | PARTIALLY IMPLEMENTED | Parent Permissions navigation verified in Table 02 historical tests                                  | Confirm inherited placement; no dedicated entry                      | PT02            |
| 18   | Multilingual           | PARTIALLY IMPLEMENTED | Fallback and extra locales tested; historic parent RTL/LTR                                           | No stored content or interactive translation-editor RTL verification | PT03            |
| 19   | Reports                | AWAITING APPROVAL     | No dedicated reports found                                                                           | Parent table exclusion does not establish a separate ruling          | PT04            |
| 20   | Backend testing        | VERIFIED              | 12 tests, 302 assertions across PermissionTranslation, PermissionFactoryAndAccess and PermissionPage | No full rerun needed                                                 | —               |
| 21   | Frontend testing       | PARTIALLY IMPLEMENTED | Historical translation editor viewer test and parent component results                               | Missing interactive editor evidence                                  | PT03            |
| 22   | Database acceptance    | VERIFIED              | Focused suite ran on disposable in-memory SQLite; isolation asserted before refresh                  | PostgreSQL was not run                                               | —               |
| 23   | Final approval         | AWAITING APPROVAL     | P03 explicitly records this table as not accepted                                                    | Locales dependency and owner acceptance open                         | PT05            |

### D. Remaining work

| ID   | Remaining issue                  | Required task                                                                                                                    | Priority | Dependency                               | Approval required      |
| ---- | -------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- | -------- | ---------------------------------------- | ---------------------- |
| PT01 | Schema/FK and text contract      | Confirm locales.code, app name limit versus declaration, whether DB checks/Form Requests are required, and upsert/removal policy | High     | Locales; accepted permissions            | Yes                    |
| PT02 | Inherited navigation and sorting | Confirm parent-only placement and code/sensitivity sort or specify localized ordering                                            | Medium   | Permissions page                         | Yes                    |
| PT03 | Editor and content gaps          | Exercise create/edit/remove, refusal and RTL/LTR in English/Dari/Pashto; obtain approved content before any seed                 | Medium   | Disposable browser app and content owner | Yes for content writes |
| PT04 | Report decision absent           | Confirm no dedicated export or specify approved formats and audience                                                             | Low      | Owner                                    | Yes                    |
| PT05 | Acceptance absent                | Resolve required decisions and locale sign-off, then request acceptance                                                          | High     | Locales and approved verified scope      | Yes                    |

### E. Completion

**14 of 23 verified (60.9%)**; 6 partially implemented; 3 awaiting approval; 0 implemented–unverified, failed, missing, blocked or approved non-applicable. CRUD is partial overall; final acceptance is pending. No application file, migration or persistent record changed. Table 04 has not started.

## Table 15 — teeth: R1.2 checklist (5 December 2026)

This is a scoped review requested separately from the sequential inspection above; intervening tables are not advanced.

| Step                 | Status                               | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| -------------------- | ------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; no prerequisite            | Existing create and deletion-protection migrations, Tooth model, teeth routes, ToothQuery and ToothNumbering services, and React Teeth page. No matching table or tooth identity fields found in the searched legacy migrations/SQL; no live legacy table claimed.                                                                                                                                                                                                           |
| 2 — Approve          | Awaiting written approval            | Recommend retaining the fixed FDI catalog, existing widths and read-only parent workflow. No migration, runtime authoring, or permissions change proposed.                                                                                                                                                                                                                                                                                                                   |
| 3 — Schema           | Existing SQLite schema verified      | Generated id PK (SQLite integer; BIGINT identity in PostgreSQL source), unique tooth_code VARCHAR(2), dentition_type VARCHAR(10), tooth_name VARCHAR(120), all required. CHECKs enforce FDI/dentition pairing and name length. Current widths differ from proposed 4/40/180. Read-only workspace confirmed batches 22 and 26, immutable identity/delete triggers and 32 permanent plus 20 primary rows. Seed is built into the migration; no duplicate factory/seeder added. |
| 4 — Access and logic | Existing read-only contract verified | Permission-gated index, validated search and pagination filters, no base create/update/delete routes. Model blocks saves/deletes and DB protects identity/deletion. Separately authorized translation edits are not base-tooth mutations. No base create/update audit can be claimed.                                                                                                                                                                                        |
| 5 — Screen           | Partially verified                   | React catalog exists with search, filters and pagination. Translation editor is separate from base identity maintenance. Interactive English, Dari and Pashto RTL/LTR and empty/loading/denied states not freshly verified.                                                                                                                                                                                                                                                  |
| 6 — Test             | Existing read-only behavior passed   | ToothCatalogTest and ToothTranslationTest: 7 tests, 93 assertions, exit 0 on disposable in-memory SQLite. Covers seed counts, integrity, access and read-only behavior. No base create/update audit test because the workflow does not exist. Final acceptance awaits owner confirmation of read-only scope and remaining UI evidence.                                                                                                                                       |

Only this report changed; no application, schema or persistent data changed. Stopped before tooth_surfaces.

## Table 16 — tooth_surfaces: R1.2 checklist (5 December 2026)

| Step                 | Status                           | Evidence or next gate                                                                                                                                                                                                                                                                                                                                 |
| -------------------- | -------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; implementation missing | No matching migration, model, route, service, React page or dedicated test found in the new app. Read-only workspace SQLite has no matching table. Legacy migration and SQL searches found no matching table or surface-code declaration; no legacy live DB was queried and no legacy field list can be verified. No prerequisite table is specified. |
| 2 — Approve          | Awaiting written approval        | Confirm required generated BIGINT identity id, unique required VARCHAR(40) code and required VARCHAR(180) name. Approve canonical seed codes and labels, identity/deletion restrictions, and whether the catalog is curated or supports audited runtime create/rename.                                                                                |
| 3 — Schema           | Missing                          | After approval, add a forward migration, model, factory and approved seed data. Retain stable IDs and unique codes for future tooth_surface_translations and dental_finding_surfaces. Verify constraints on in-memory SQLite before any deployment decision.                                                                                          |
| 4 — Access and logic | Missing                          | Define explicit read and write abilities for staff/clinical users and catalog maintainers, default deny; implement only approved operations with request validation, transaction and audit.                                                                                                                                                           |
| 5 — Screen           | Missing                          | Build only the approved catalog and forms; verify list/search/pagination, empty/loading/validation/denial, and English LTR, Dari RTL and Pashto RTL.                                                                                                                                                                                                  |
| 6 — Test             | Not run; implementation absent   | Verify DB uniqueness and invalid values, authorization and persistence, and signed audit/rollback for any approved writes. Do not assume unrestricted CRUD.                                                                                                                                                                                           |

No schema, application code or persistent data changed. Only this report changed. Stop at the approval gate.

## Table 18 — tooth_number_mappings: R1.2 checklist (5 December 2026)

| Step                 | Status                               | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| -------------------- | ------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; dependencies open          | Existing migrations, ToothNumberMapping model, `routes/tooth-number-mappings.php`, ToothMappingQuery/ToothNumbering services and dedicated React chart. No matching legacy table found in legacy migration/SQL search. No final sign-off found for teeth or tooth_numbering_systems.                                                                                                                                                                                         |
| 2 — Approve          | Awaiting written approval            | Recommend retaining migration-managed mappings, existing widths, read-only chart and stable tooth identity. No additive migration proposed. Runtime edits or type changes require separate approval.                                                                                                                                                                                                                                                                         |
| 3 — Schema           | Existing SQLite schema verified      | Required tooth_id restricts to teeth.id, required numbering_system_code VARCHAR(32) restricts to system code, required display_code VARCHAR(16). Composite PK and unique (system, display code); SQLite guards width, nonblank text and existing-row update/delete. Widths differ from proposed 20/40. Batches 23 and 25 applied; 52 rows each for FDI, Universal and Palmer; zero scoped FK violations. Seed is in the existing migration; no duplicate seed/factory added. |
| 4 — Access and logic | Existing read-only behavior verified | Dedicated authenticated teeth-view gate, validated query, stable normalized tooth IDs and all three representations. No HTTP write routes; no runtime create/update audit contract.                                                                                                                                                                                                                                                                                          |
| 5 — Screen           | Partially verified                   | Separate paginated comparison chart with search/filter, not editable fields in parent forms. Interactive English/Dari/Pashto, RTL and loading/empty/denied states not verified in this pass.                                                                                                                                                                                                                                                                                 |
| 6 — Test             | Passed for existing scope            | ToothNumberMappingTest: 9 passed, 92 assertions, exit 0 on disposable in-memory SQLite. Covers full coverage, uniqueness, FDI identity, rejected mutations and access. No runtime create audit test because the operation is unsupported.                                                                                                                                                                                                                                    |
| 7 — Close            | Pending                              | Dependency sign-offs, written schema/read-only approval and remaining UI evidence. No application code, schema or persistent records changed. Stopped before tooth_translations.                                                                                                                                                                                                                                                                                             |

## Table 20 — tooth_surface_translations: R1.2 checklist (5 December 2026)

| Step                 | Status                      | Evidence or next gate                                                                                                                                                                                                                                                                                             |
| -------------------- | --------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; dependencies open | No migration, model, route, service, parent editor or test found. Read-only SQLite confirms locales exists, but neither tooth_surfaces nor tooth_surface_translations exists. No matching legacy migration/SQL found; no legacy field list verified. Neither dependency has final sign-off.                       |
| 2 — Approve          | Awaiting written approval   | Confirm the three-column additive contract, restrictive parent FKs, locale validation, fallback and authorized edit/removal policy. Approve seed content separately.                                                                                                                                              |
| 3 — Schema           | Blocked                     | After parent schema is implemented and approved, add required surface_id FK to tooth_surfaces.id, required locale_code VARCHAR(20) FK to locales.code, required display_name VARCHAR(80), and composite PK (surface_id, locale_code). Add model/factory and only approved seed data. Verify on disposable SQLite. |
| 4 — Access and logic | Missing                     | Reuse established translation patterns after approval: default-deny write access, active locale and safe name validation, transactional persistence and signed audit, deterministic language fallback without changing parent identity.                                                                           |
| 5 — Screen           | Blocked                     | No parent screen exists. After it is built, verify the embedded editor, validation/empty/loading/denied states and English LTR, Dari and Pashto RTL.                                                                                                                                                              |
| 6 — Test             | Not run                     | No implementation to test. Future regressions should cover create/update audit, pair uniqueness, fallback, denial and rollback.                                                                                                                                                                                   |
| 7 — Close            | Blocked                     | Parent implementation, dependency sign-offs, written scope approval and verification are outstanding. Only this report changed. No migration or database write ran. Stopped before Table 21.                                                                                                                      |

## Table 26 — clinic_settings: R1.3 checklist (5 December 2026)

| Step                 | Status                                                               | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| -------------------- | -------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; numbering dependency open                                  | Existing create/identity-guard migrations, ClinicSetting model, routes in clinics.php, ClinicSettingsService and React index/detail screens. No matching legacy table found in migration/SQL sources searched. Clinics has SQLite sign-off; tooth_numbering_systems sign-off not found.                                                                                                                                                                  |
| 2 — Approve          | Awaiting written approval                                            | Recommend retaining the existing 11-column contract and guarded patient-sharing values. Optional default_calendar_code and default_numbering_system_code are absent; decide separately whether clinic presentation overrides are needed and approve precedence, without changing operational settings. No migration proposed for retained scope.                                                                                                         |
| 3 — Schema           | Existing SQLite schema verified                                      | Batches 26/27, one row, zero scoped FK violations. Unique restrictive clinic_id FK, indexed restrictive dental code FK, immutable row identity and deletion protection. All 11 base fields exist. Differences: bounded INTEGER buffer, dental code VARCHAR(32), paper size VARCHAR(10), SQLite DATETIME and PostgreSQL TIMESTAMP declarations. Existing migration backfills rows; clinic provisioning creates defaults. No duplicate seed/factory added. |
| 4 — Access and logic | Existing platform workflow verified; tenant workflow not established | Separate view/manage gates, Form Request, transactional update and signed clinic audit. Only an active fully mapped numbering system can be selected. Cross-branch patient sharing is DB-locked off and patient grants are DB-required. Existing platform catalog is not a signed-in-clinic self-service boundary; do not broaden access without approval.                                                                                               |
| 5 — Screen           | Partially verified                                                   | Platform clinic index and settings form exist. Interactive English/Dari/Pashto RTL, validation/loading/empty/denied journeys not verified here.                                                                                                                                                                                                                                                                                                          |
| 6 — Test             | SQLite passed for current scope                                      | ClinicSettingsTest and ClinicSettingsAccessTest: 5 passed, 88 assertions on disposable in-memory SQLite. Covers provisioning, audited update, schema guards and viewer/write separation. Not evidence for tenant cross-clinic isolation under a new clinic-admin workflow.                                                                                                                                                                               |

Only this report changed. No schema, access policy or persistent data changed. Stop at the approval gate.

**Tables 26–47, checkpoint 01 recheck:** Table 26 is the first entry in the supplied order. The existing migrations, model, platform routes, Form Request, transactional service, and React screens match the retained scope above. A renewed search of legacy migration and SQL sources found no matching table. Reuse the existing 5-test, 88-assertion disposable SQLite result. Before moving past checkpoint 02, obtain written approval for the existing 11 columns and platform access, decide whether optional clinic presentation overrides are in scope, and resolve the `tooth_numbering_systems` acceptance dependency. Any clinic-admin access change requires separate authorization approval. The patient `gender_code` integration checkpoint does not apply to Clinic Settings. No new tests ran during this recheck.

**Checkpoint 02 accepted.** The owner approved retaining the 11 columns, platform-only view/update gates, validation, database guards and signed audit events. Optional clinic presentation defaults are deferred. SQLite acceptance is separate from mandatory PostgreSQL verification. Checkpoint 03 remains gated on acceptance of Tooth Numbering Systems.

**Tooth Numbering Systems dependency verification:** The existing fixed catalog has immutable codes, protected FDI, required mapping coverage before activation and a guard against switching off a system used as a clinic default. Clinic Settings only accepts active systems with complete mappings. The three directly targeted numbering backend suites passed **14 tests and 238 assertions**, with exit code 0, on verified in-memory SQLite with foreign keys enabled and successful integrity and foreign-key checks. The fixture used ordinary migrations excluding Patients and its sequence. **Four frontend component tests passed** for catalog display, action permissions and localized names. No browser or PostgreSQL verification was performed in this dependency pass. Request owner acceptance of the existing numbering contract for Clinic Settings on SQLite. Clinic Settings browser verification and its own regression run remain pending. No application or persistent data changed. Table 27 remains unopened.

## Table 27 — clinic_legal_entities: R1.3 checklist (5 December 2026)

| Step                 | Status                                                               | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| -------------------- | -------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; Countries dependency open                                  | Existing migration, ClinicLegalEntity model, clinic legal-entity routes, service/query and React page. Legacy create fields: id, clinic_id, country_iso2, legal_name, company_registration_no, tax_registration_no, status, created_at. Clinics has SQLite sign-off; Countries does not.                                                                                                                                                                                    |
| 2 — Approve          | Approved for retained scope                                          | Owner confirmed on 5 December 2026: retain the current schema, draft/registered/retired lifecycle, nullable tax identifier and draft registration details, platform read/write gates, and immutable registered history. No migration or clinic-admin workflow approved.                                                                                                                                                                                                     |
| 3 — Schema           | Existing SQLite schema verified                                      | Batch 28, zero scoped FK violations. All ten names exist; current widths are legal_name 200, registration_number 120 and registration_status 20 instead of 180/40/40. Registration number and date become required for non-drafts; encrypted tax identifier remains nullable. registered_at is DATE; creation/update are required SQLite DATETIME and PostgreSQL TIMESTAMP declarations. Restrictive clinic/country FKs, clinic/status and country indexes, history guards. |
| 4 — Access and logic | Existing platform workflow verified; tenant workflow not established | Form Request, transactional draft save and named register/retire actions with audit. Tax identifier encrypted and excluded from model output, list and flashed input. Per-parent routing and permissions do not establish a new signed-in-clinic administration policy.                                                                                                                                                                                                     |
| 5 — Screen           | Partially verified                                                   | React platform list/forms exist; interactive English/Dari/Pashto RTL and validation/empty/loading/denied states not verified in this pass.                                                                                                                                                                                                                                                                                                                                  |
| 6 — Test             | Existing scope passed                                                | ClinicLegalEntityTest: 2 passed, 62 assertions on disposable in-memory SQLite, covering lifecycle, write protection, encryption, output redaction and audit. Not evidence of clinic-admin isolation for an unimplemented workflow.                                                                                                                                                                                                                                          |
| 7 — Close            | Awaiting final acceptance                                            | Countries dependency and remaining screen evidence are open. Step 2 approval is not final acceptance. Only this report changed. Stopped before clinic_translations.                                                                                                                                                                                                                                                                                                         |

## Table 29 — clinic_branches: R1.3 checklist (5 December 2026)

| Step                 | Status                                                      | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| -------------------- | ----------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; dependencies open                                 | Existing create/legal-entity link migrations, ClinicBranch model, BranchController/routes, BranchService and React branches page. Legacy fields: id, clinic_id, legal_entity_id, code, name, country_iso2, time_zone, currency_code, primary_locale, status, is_main_branch, opened_on, created_at, updated_at. Clinics has SQLite sign-off; legal entities has schema approval only. Countries, currencies and locales lack final sign-off.                                                          |
| 2 — Approve          | Approved for retained scope                                 | Owner confirmed on 5 December 2026: retain draft/active/suspended/closed, current field mappings, setup nullability and activation gates. Keep calendar presentation in branch_settings.local_calendar_code. No week_start_day, audit_logs branch FK, or other migration approved; no disposable PostgreSQL target supplied.                                                                                                                                                                          |
| 3 — Schema           | Existing SQLite contract verified                           | Fourteen base fields. Current code/name/status widths 32/160/20; country_iso2, currency_code and default_locale_code map to proposed fields. Legal entity and branch configuration are nullable during setup; active status requires configuration and a registered same-clinic entity. Timestamps are nullable. Composite tenant legal-entity FK, per-clinic code uniqueness and partial one-main index exist. Read-only scoped FK check returned no violations. No factory/seed or migration added. |
| 4 — Access and logic | Existing platform workflow verified; new scope not approved | Audited transactional updates, IANA time zone and dependency validation, draft to active/closed, active/suspended transitions and terminal closed status. Provisioning creates a main branch; handover is transactional. Partial unique index enforces at most one, not existence. Current platform access is not a new clinic-admin self-service contract. No audit_logs branch FK; any extension needs separate approval.                                                                           |
| 5 — Screen           | Partially verified                                          | React branch workflow and status/main controls exist. Interactive English/Dari/Pashto RTL/LTR, validation, loading, empty and denial states remain open.                                                                                                                                                                                                                                                                                                                                              |
| 6 — Test             | SQLite passed; PostgreSQL required                          | BranchTest and ClinicAccessAcceptanceTest: 24 tests, 305 assertions passed on disposable in-memory SQLite. Covers audited changes, same-tenant entity enforcement, duplicate protection, lifecycle, main-branch handling and tested clinic/branch denials. No PostgreSQL target approved or tested.                                                                                                                                                                                                   |
| 7 — Close            | Awaiting final acceptance                                   | Step 2 approval is not final acceptance. Dependency sign-offs, UI checks, mandatory disposable PostgreSQL verification and final owner acceptance remain open. Only this report changed; stopped before branch_translations.                                                                                                                                                                                                                                                                          |

## Table 31 — branch_working_hours: R1.3 checklist (5 December 2026)

| Step                 | Status                                                       | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                            |
| -------------------- | ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 1 — Inspect          | Complete; branch dependency open                             | Existing migration, BranchWorkingHour model, scoped routes/controller, Form Request, BranchWorkingHoursService and React weekly editor. No matching legacy migration or SQL found. Clinics has SQLite sign-off; clinic_branches has Step 2 approval, not final acceptance.                                                                                                                       |
| 2 — Approve          | Approved for retained scope                                  | Owner confirmed on 5 December 2026: retain the eight existing fields, whole-week replacement, stored weekdays 0–6 (Monday–Sunday; ISO weekday minus one), and same-day-only shifts. No schema migration or continuous overnight support approved.                                                                                                                                                |
| 3 — Schema           | Existing SQLite contract verified                            | Batch 37; generated id, restrictive clinic FK and composite clinic/branch FK, unique branch/weekday/shift and clinic/branch index. Times are canonical local HH:MM VARCHAR(5), not TIME; created_at is SQLite DATETIME / PostgreSQL TIMESTAMP. Shift numbers 1–4, valid ordered times, immutable row identity and non-overlap/no-touch guards. Zero scoped FK violations.                        |
| 4 — Access and logic | Existing platform contract verified; overnight decision open | Transactional audited weekly replacement, permission gates and scoped binding, no explicit delete route, frozen closed parents. Cross-midnight shifts are rejected. Current valid endpoints stop at 23:59; next-day 00:00 is allowed, but exact continuous coverage at midnight cannot be represented with a 24:00 close. Parent scoping does not establish clinic membership-based permissions. |
| 5 — Screen           | Partially verified                                           | Weekly editor rather than a paginated catalog. Component coverage exists; interactive English/Dari/Pashto, directional layout and error/loading/denial journeys not verified here.                                                                                                                                                                                                               |
| 6 — Test             | SQLite passed; PostgreSQL required                           | BranchWorkingHoursTest: 9 passed, 99 assertions on disposable in-memory SQLite. Covers audited saves, wrong-parent rejection, non-overlap, malformed schedules and denied users. Does not establish an unapproved tenant/branch-membership access policy. Approved disposable PostgreSQL and a passing run remain required.                                                                      |

Only the report changed; no migration, schedule or access policy changed.

## user_branch_memberships — R1.3 checklist (5 December 2026)

| Step                 | Status                                                                | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                |
| -------------------- | --------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; Branches dependency open                                    | Existing migration, UserBranchMembership model, branch-scoped routes/controller, BranchMembershipService and React memberships page. Legacy fields: id, clinic_id, branch_id, user_id, starts_at, ends_at, status, is_primary, created_at. Legacy unique tenant/user/branch pair differs from current retained non-overlapping histories. Clinics and Users have SQLite sign-off; Branches does not. |
| 2 — Approve          | Awaiting written approval                                             | Recommend retaining the nine-field schema and active/suspended/revoked states. Active and suspended can move between each other or to revoked; revoked is terminal. Upcoming and expired are derived from date windows, not extra persisted states. No patient-access or permission change proposed.                                                                                                 |
| 3 — Schema           | Existing SQLite schema verified                                       | Batch 43, zero scoped FK violations. Generated id, restrictive clinic/user FKs, composite clinic/branch FK, lookup indexes, one-primary partial uniqueness, immutable identity and overlap/history guards. Status VARCHAR(20), not 40; SQLite UTC DATETIME, PostgreSQL TIMESTAMPTZ in source. No migration, factory or seed added.                                                                   |
| 4 — Access and logic | Existing behavior verified; tenant administration policy not expanded | Separately gated view/manage, validated grant/edit/status, transactional audit, scoped parent lookups. Effective branch access needs eligible account, clinic/branch and current active membership; direct role grants are separately managed. Existing platform administration is not an approval for clinic-admin or patient-access expansion.                                                     |
| 5 — Screen           | Partially verified                                                    | React list, search, filters, pagination and forms exist. Interactive English/Dari/Pashto RTL and validation/empty/loading/denied paths remain open.                                                                                                                                                                                                                                                  |
| 6 — Test             | SQLite passed for current scope                                       | BranchMembershipTest and ClinicAccessAcceptanceTest: 14 passed, 237 assertions on disposable in-memory SQLite. Covers audited grant/update, cross-tenant links, state/history constraints and branch denial without eligible access. No new access policy tested or implemented.                                                                                                                     |

Only this report changed. No migration, persistent data or permissions changed. Stop at the approval gate.

## user_branch_roles — R1.3 checklist (5 December 2026)

| Step                 | Status                               | Evidence or next gate                                                                                                                                                                                                                                                                                                   |
| -------------------- | ------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; membership dependency open | Existing migration, relation-based pivot, scoped routes/controller, BranchRoleAssignments/BranchRoleQuery and membership-linked React page. Legacy migration fields: id, clinic_id, membership_id, role_id, created_at. Roles and Users have SQLite sign-off; user_branch_memberships does not.                         |
| 2 — Approve          | Approved for retained scope          | Owner confirmed on 5 December 2026: retain the four-column schema and explicit assignment/removal workflow. No migration, tenant-admin expansion or patient-access change approved.                                                                                                                                     |
| 3 — Schema           | Existing SQLite contract verified    | Batch 44; required membership_id and role_id composite PK, required indexed assigned_by and assigned_at (SQLite DATETIME, PostgreSQL TIMESTAMPTZ in source). Restrictive FKs, role index, same-clinic custom role guards and immutable pivot updates. No scoped FK violations. No separate factory or grant seed added. |
| 4 — Access and logic | Existing platform workflow verified  | Separate view/manage gates, scoped membership, transactional signed assignment/removal. Revoked membership remains frozen and does not confer access; a replacement membership starts without roles and needs explicit grants. No direct update workflow or approval to expand clinical permissions.                    |
| 5 — Screen           | Partially verified                   | Dedicated membership role page with existing component coverage. Interactive English/Dari/Pashto RTL and validation/loading/empty/denied paths not verified here.                                                                                                                                                       |
| 6 — Test             | SQLite passed                        | BranchRoleTest and ClinicAccessAcceptanceTest: 12 tests, 190 assertions on disposable in-memory SQLite. Grant/removal audit, revoke/regrant isolation, foreign-clinic roles and denied access covered.                                                                                                                  |
| 7 — Close            | Awaiting final acceptance            | Step 2 approval is not final acceptance. Membership sign-off and interactive UI evidence remain open. Only this report changed. Stopped before departments.                                                                                                                                                             |

## Table 36 — positions: R1.3 checklist (5 December 2026)

| Step                 | Status                                | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                          |
| -------------------- | ------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; Departments dependency open | Existing migration, Position model, nested routes/controller, Positions service and React page. No matching legacy migration/SQL found; no legacy fields verified. Clinics has SQLite sign-off; no final Departments sign-off found.                                                                                                                                                                           |
| 2 — Approve          | Approved for retained scope           | Owner confirmed on 5 December 2026: retain the five fields, 120-character title limit, department-scoped uniqueness and status changes rather than deletion. No schema or access-policy change approved.                                                                                                                                                                                                       |
| 3 — Schema           | Existing SQLite contract verified     | Batch 51; generated id, required clinic and department, title VARCHAR(120) with nonblank/length CHECK, required is_active. Restrictive clinic and composite department FKs, unique (clinic_id, id) and (department_id, lower(title)); no dedicated index on (clinic_id, department_id) in create migration. Identity/deletion and active-parent guards; zero scoped FK violations. No migration or seed added. |
| 4 — Access and logic | Existing platform workflow verified   | Scoped nested lookups, separate view/manage gates, request validation, transactional audited create/rename/status. Department ownership cannot change. Existing platform access does not establish a tenant-admin workflow.                                                                                                                                                                                    |
| 5 — Screen           | Partially verified                    | Existing department positions list/forms and component coverage. Interactive English/Dari/Pashto RTL, search/paging and loading/error/denied journeys were not verified in this pass.                                                                                                                                                                                                                          |
| 6 — Test             | SQLite passed for existing scope      | PositionTest: 3 tests, 49 assertions on disposable in-memory SQLite; covers lifecycle, audit, ownership and database denial.                                                                                                                                                                                                                                                                                   |
| 7 — Close            | Awaiting final acceptance             | Step 2 approval is not final acceptance. Departments sign-off and interactive screen evidence remain open. Only this report changed. Stopped before position_translations.                                                                                                                                                                                                                                     |

## Table 40 — dentist_branch_assignments: R1.3 checklist (5 December 2026)

| Step                 | Status                              | Evidence or next gate                                                                                                                                                                                                                                                                                                        |
| -------------------- | ----------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; dependencies open         | Existing combined dentists migration, nested routes, DentistAssignmentController, DentistAssignments query/service and React page. Persistence uses the query builder; no dedicated assignment model found. No matching legacy migration/SQL found. Clinics has SQLite sign-off; Branches and Dentists lack final sign-off.  |
| 2 — Approve          | Approved for retained scope         | Owner confirmed on 5 December 2026: retain all seven existing fields and the active/ended/cancelled lifecycle. Future starts use dates; no stored planned state, migration or access-policy change approved.                                                                                                                 |
| 3 — Schema           | Existing schema inspected           | Workspace table exists. Migration defines generated id, required clinic/dentist/branch, starts_on and status, optional ends_on; status VARCHAR(12), not 40. Restrictive composite tenant FKs, clinic-leading dentist and branch indexes, date/overlap checks and history/delete guards. No factory, seed or migration added. |
| 4 — Access and logic | Existing platform workflow verified | Gated view/manage, scoped parent selection, transactional audited create/date edit/end/cancel. Eligible dentist and covering employee assignment required. Ended/cancelled history is frozen. Existing verification does not establish a broader tenant-admin or branch-membership access contract.                          |
| 5 — Screen           | Partially verified                  | React assignment list and form exist. Interactive English/Dari/Pashto RTL and loading/error/empty/denied journeys were not verified in this pass.                                                                                                                                                                            |
| 6 — Test             | SQLite passed for current scope     | DentistTest: 5 passed, 110 assertions on disposable in-memory SQLite. Covers assignment eligibility, history/ownership protections and view/write separation alongside dentist lifecycle/audit cases.                                                                                                                        |
| 7 — Close            | Awaiting final acceptance           | Step 2 approval is not final acceptance. Dependency sign-offs and interactive UI evidence remain open. Only this report changed. Stopped before service_categories.                                                                                                                                                          |

**Resumption inspection:** The latest checklist proposes `planned/active/ended`, while the approved implementation creates `active` assignments, represents future starts by `starts_on`, and retains `ended` and `cancelled` history. It also proposes tenant-admin access scoped to branch membership, while the current routes and service use platform view/manage gates. Obtain explicit approval for any replacement lifecycle, including activation rules and treatment of retained cancelled rows, or any new tenant access policy. The existing two clinic-leading indexes and seven-column schema need no additive change for the retained workflow. Clinics has SQLite sign-off. No acceptance for Clinic Branches or Dentists was found. The existing five-test, 110-assertion SQLite result was reused, and no new tests or persistent writes were performed. Interactive localization and state verification remain open.

## clinic_service_prices — R1.3 checklist (5 December 2026)

| Step                 | Status                           | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                           |
| -------------------- | -------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; implementation missing | No matching migration, model, route, service, page or test found. Read-only workspace inspection found currencies but neither clinic_services, clinic_service_prices nor invoice_items. No matching legacy migration/SQL found; no legacy fields verified. Clinics has SQLite sign-off; Currencies lacks final acceptance and Clinic Services is absent from the workspace schema.              |
| 2 — Approve          | Awaiting written approval        | Confirm all eight fields, effective-period semantics, allowed currency precision and rounding, no unsafe overwrite, and the price snapshot boundary for invoices. Do not invent monetary or access rules.                                                                                                                                                                                       |
| 3 — Schema           | Blocked on parent and approval   | Proposed: generated id PK, required clinic_id and clinic_service_id with composite tenant reference, required currency_code CHAR(3), unit_price NUMERIC(19,4), effective_from DATE, nullable effective_to DATE, required is_active, and clinic/service/currency lookup index. Verify precision handling and overlap enforcement on disposable SQLite and PostgreSQL before acceptance.          |
| 4 — Access and logic | Missing                          | Proposed default-deny tenant policy, validated transactions, signed audit, effective-date validation, database-level protection against overlapping active periods for the same clinic/service/currency, and stable historical price snapshots. PostgreSQL exclusion constraint and a SQLite equivalent need reviewed implementation; invoice snapshots need a separate downstream integration. |
| 5 — Screen           | Missing                          | No pricing list/forms found. Build only after scope approval; verify English/Dari/Pashto RTL and validation, loading, empty and denied states.                                                                                                                                                                                                                                                  |
| 6 — Test             | Not run; implementation absent   | Verify audited writes, invalid/cross-tenant links, effective dates and overlap races, approved currency rounding, denied cross-clinic access and invoice snapshot preservation. Approved disposable PostgreSQL and a passing run are required for closure.                                                                                                                                      |
| 7 — Close            | Blocked                          | Parent implementation and dependency sign-offs, written financial/access contract, verification and final acceptance are outstanding. Only this report changed. Stopped before genders.                                                                                                                                                                                                         |

## Table 48 — genders: R1.4 checklist (6 December 2026)

| Step                 | Status                       | Evidence or next gate                                                                                                                                                                                                                                                                                                                                                                                                                  |
| -------------------- | ---------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1 — Inspect          | Complete; legacy field found | New app source search and read-only workspace SQLite inspection found no genders catalog, patients table or gender/sex field. Legacy migration `2026_10_13_120859_create_patient_registration_tables.php` defines nullable `patients.sex_code VARCHAR(20)`; no separate genders table or gender_code field was found in the legacy migration/SQL search. No live legacy records were read. No prerequisite for the standalone catalog. |
| 2 — Approve          | Awaiting written approval    | Confirm that the proposed catalog represents gender, not legacy sex_code; do not assume semantic equivalence or automatically map values. Approve canonical seed codes/labels, code immutability, deactivation policy and which roles may view/write.                                                                                                                                                                                  |
| 3 — Schema           | Missing                      | Propose required `code VARCHAR(40)` as the stable primary key, required `english_name VARCHAR(160)` and required `is_active BOOLEAN`. Add model, factory and only approved seed content after approval. Future patients.gender_code FK is a separate integration.                                                                                                                                                                      |
| 4 — Access and logic | Missing                      | Implement only approved default-deny catalog read/write, validated transactional maintenance and signed audit. Do not log patient demographic values or add a patient migration in this task.                                                                                                                                                                                                                                          |
| 5 — Screen           | Missing                      | After approval, implement catalog list/forms and verify search, paging, validation, empty/loading/denied states and English LTR, Dari/Pashto RTL.                                                                                                                                                                                                                                                                                      |
| 6 — Test             | Not run                      | No implementation to test. After approval, verify schema and audited create/update on disposable SQLite, duplicate/immutable codes and access denial.                                                                                                                                                                                                                                                                                  |

Only the report changed. No migration, application code or persistent records changed; stop at the approval gate.

### Genders — 30-checkpoint development plan

Historical development plan. The implementation record and final acceptance below supersede pending and proposed items in this plan.

| Step | Checkpoint                   | Deliverable or gate                                                                                                                               |
| ---- | ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| 01   | Project inspection           | Complete: no current catalog found; legacy nullable patients.sex_code is a distinct field.                                                        |
| 02   | Schema and FK approval       | Awaiting approval of the code PK, required name/status, seed values, lifecycle and permissions. No outgoing FK for the standalone catalog.        |
| 03   | Migration                    | Add only the approved catalog in a forward migration.                                                                                             |
| 04   | Model                        | Eloquent model with non-incrementing string key and boolean cast.                                                                                 |
| 05   | Factory and seeder           | Test factory and explicitly approved reference data; no legacy patient import.                                                                    |
| 06   | Database tests               | Prove required fields, uniqueness and approved identity/history guards on disposable SQLite.                                                      |
| 07   | Validation                   | Store/update Form Requests for approved code, name and status rules.                                                                              |
| 08   | Service                      | Transactional create, rename and status changes; no unsupported operation.                                                                        |
| 09   | Authorization                | Default-deny view and write permissions at the applicable boundaries.                                                                             |
| 10   | Audit                        | Signed catalog events in the write transaction; verify failure rolls back.                                                                        |
| 11   | Controller/routes            | Protected list/detail and approved write endpoints; no delete endpoint if prohibition is approved.                                                |
| 12   | Listing                      | Server-side query with explicit field projection.                                                                                                 |
| 13   | Search                       | Code and English name.                                                                                                                            |
| 14   | Sorting                      | Allowlisted fields with stable code tie-break.                                                                                                    |
| 15   | Filtering                    | All, active and inactive.                                                                                                                         |
| 16   | Pagination                   | Bounded page size and retained query filters.                                                                                                     |
| 17   | React interface              | Catalog list, detail view and permitted forms; error, empty, loading and denied states.                                                           |
| 18   | Sidebar                      | Permission-controlled navigation.                                                                                                                 |
| 19   | Multilingual                 | English, Dari and Pashto UI labels and validation; reference label localization requires approved content and design.                             |
| 20   | RTL/LTR                      | Browser verification of layout and interaction in all three languages.                                                                            |
| 21   | Reports                      | Pending owner decision; no PDF/Excel by default.                                                                                                  |
| 22   | Patient integration contract | Separately approve future patients.gender_code FK, required/optional behavior and inactive-code rules. No automatic mapping from legacy sex_code. |
| 23   | Backend testing              | Validate CRUD, authorization, duplicate protection, audit integrity and rollback.                                                                 |
| 24   | Frontend testing             | Component and disposable-browser tests for forms, query controls, permission states and language direction.                                       |
| 25   | TypeScript                   | Run the project type check.                                                                                                                       |
| 26   | Production build             | Build and verify the assets.                                                                                                                      |
| 27   | Database acceptance          | Verify isolation, migration and constraints on in-memory SQLite.                                                                                  |
| 28   | CRUD acceptance              | Verify all approved operations, including prohibited deletion if retained.                                                                        |
| 29   | Documentation                | Record scope, decisions, verification and limitations in this report.                                                                             |
| 30   | Final acceptance             | Obtain written owner sign-off and stop.                                                                                                           |

**Proposed CRUD:** Create with a unique immutable code; read detail and paginated list; update English name and active status; prohibit deletion subject to approval. Activate for new registrations; deactivate to prevent new selection while preserving existing references and historical display. The registration behavior is a future integration contract, not implemented functionality.

### Genders — implementation and verification (6 December 2026)

- **Owner approval:** Approved the three-column contract with a true default, four seed rows (male, female, other, unknown), immutable codes, no hard deletion, default-deny access and signed mutations. Patient integration, legacy sex-code mapping, PDF/XLSX and a translation table are excluded. This supersedes the approval-pending plan above.
- **Schema and data (03–06, 27):** Added `2026_12_06_000000_create_genders_table.php`, Gender model/factory and standalone GenderSeeder. The seeder adds only missing approved rows and signs new seed events. SQLite protects code, names, status and retained history, including replacement. Fresh disposable migration, default/status guards and idempotent seeding passed. No persistent migration or seed was run; a read-only check confirmed the workspace still has no genders table.
- **Backend (07–16, 23, 28):** Added GenderCatalog, GenderQuery, Form Requests and controller/routes. Platform readers and maintainers have separate gates; clinical read uses an explicit effective branch permission and has no write endpoints. No roles, permissions or patient access were granted by this change. Verified audited create/rename/activate/deactivate, signatures, rollback, immutability, denied deletion, branch grant/revocation and default denial: **16 tests, 301 assertions** on verified in-memory SQLite, including PermissionCatalogTest and ClinicAccessAcceptanceTest.
- **Frontend (17–20, 24–26, 28):** Added React catalog/detail/forms, gated platform sidebar, and Dari/Pashto labels and validation. Six component/sidebar tests passed; TypeScript and production build passed (optional fontaine warning). Actual Edge runs on a separate verified disposable SQLite file passed English LTR, Dari RTL and Pashto RTL at 1440 and 375 px, testing create, duplicate validation, rename, deactivation/reactivation, search/filter/sort controls, detail persistence and the denied screen. A separate browser run verified loading, 10-row pagination, and retained search on page 2. No browser page errors observed.
- **Limits (21–22, 29–30):** No patient integration, exports or translation table. Clinical access was verified in backend tests with an explicit test grant; browser runs covered the platform UI. Deployment, role provisioning and PostgreSQL were not performed. Implementation and applicable SQLite/browser verification are complete for the approved scope; final owner acceptance is pending. Table 49 — patients was not started.

### Genders — final owner acceptance (6 December 2026)

**DEVELOPMENT COMPLETE AND ACCEPTED.** The owner accepted the disposable SQLite, component and browser evidence above. This supersedes the pending status in the implementation record; the original evidence is retained without rerunning tests.

| Checkpoints | Final status              | Accepted scope                                                                                                                               |
| ----------- | ------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| 01–10       | ACCEPTED                  | Inspection, schema approval, additive migration, model, factory/seed, constraints, validation, transactions, authorization and signed audit. |
| 11–20       | ACCEPTED                  | Protected routes, listing, search, sorting, filtering, pagination, React forms, gated navigation, localization and RTL/LTR.                  |
| 21          | NOT APPLICABLE — APPROVED | PDF and Excel reports are excluded.                                                                                                          |
| 22          | NOT APPLICABLE — APPROVED | Patient integration and legacy sex_code mapping are excluded.                                                                                |
| 23–30       | ACCEPTED                  | Backend/frontend verification, TypeScript, build, disposable SQLite, permitted CRUD, documentation and final owner acceptance.               |

**Tracker total:** 28 of 30 checkpoints accepted; 2 approved non-applicable. A separate gender translation table is also **NOT APPLICABLE — APPROVED**; interface localization remains accepted.

**Deployment gate:** This sign-off does not authorize a persistent migration, persistent seeding, production deployment or automatic permission assignment. Each requires separate approval. Stopped at Genders closure; no Patients development was started by this acceptance task.

#### Genders missing-table deployment preflight (6 December 2026)

- The local Laravel connection resolves to `database/database.sqlite` on SQLite, without cached configuration or read/write overrides. The active database is missing `genders`, and the approved Genders create migration is pending. Source database integrity is OK with zero foreign-key violations.
- Created online SQLite backup `database/database.sqlite.before-genders-1796529733803.backup`. Reopened read-only: integrity OK, zero foreign-key violations, 84 tables, 93 migration entries. SHA-256: `ca8a7cf2cd18ad1246d0893fe1b8596caef4f687071f6c5f8ea150d7f55888f9`. The backup is Git-ignored.
- The existing migration creates only the catalog and its guards. The standalone GenderSeeder preserves existing rows and transactionally signs approved seed events. Service Categories, Service Category Translations, Patients and Patient Number Sequences migrations are also pending and must not be run as part of this repair.
- All three Genders permissions are defined in source but absent from active SQLite. Read-only catalog sync preview includes eight unrelated additions; do not apply the unscoped sync. Permission provisioning is separate from this missing-table repair, and no permission assignments are authorized.
- Awaiting explicit approval to apply only the Genders migration and run only GenderSeeder against the active SQLite database. No persistent migration, seed or permission sync was applied; post-deployment integrity and browser checks remain pending.

#### Catalog deployment reconciliation (6 December 2026)

- **Live state supersedes the preflight:** Laravel resolves the local SQLite connection to the persistent `database/database.sqlite`, without cached configuration and with foreign keys enabled. The Genders, Service Categories and Service Category Translations migrations are already recorded in batches 63, 64 and 65 respectively; all three tables are present. Only Patients and Patient Number Sequences remain pending. Neither was deployed.
- **Seed and permissions:** All four approved Genders rows exist and are active; all four console seed event signatures verify. The two service category tables are empty and no approved seeders were found for them. All six relevant permission definitions exist, with zero linked role assignments. Read-only catalog sync preview reported no additions, updates or unlisted entries. No reseed, sync apply, grant or persistent write was performed.
- **Integrity and backup:** Verified the live primary/unique keys, lookup indexes, restrictive parent foreign keys and history/identity guards. SQLite integrity check was OK and foreign-key check returned zero violations. Created and reopened `database/database.sqlite.catalog-verification-1796546967547.backup` read-only: all three ledger entries present, integrity OK, zero FK violations. SHA-256: `9408fcbcef7d324f21a8ac6feedfc13bc016d6505085ec8e5480779ee2465c07`. Backup is Git-ignored.
- **Application verification:** Registered routes match the approved operations. Added a service-category translation HTTP regression verifying denied writes, validation, create/edit/remove, localized listing, and event/detail signatures. Final isolated backend run: **35 tests, 532 assertions**, covering both catalogs, translations, permission catalog and database integrity. The in-memory harness used ordinary migrate, excluding the two patient migrations; no fresh, reset or wipe command ran. **9 frontend tests** passed for the two pages and sidebar. No new authenticated browser session on the persistent instance was performed; prior disposable Genders browser evidence remains recorded above.
- **Status:** The missing-table condition is resolved on the verified connection. No catalog deployment repair remains there. If a running process still reports the old error, verify that process's effective SQLite file. User access still requires the existing authorization rules; service-category reference content and any role grants require separate decisions.

## Table 49 — Patients: S01 development tracker (6 December 2026)

| Step                       | Development checkpoint                                | Status                    | Evidence                                                                                                                                                                                                                                                                                                                                                           | Remaining issue                                                                                                                | Required action                                                                          |
| -------------------------- | ----------------------------------------------------- | ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------- |
| 01                         | Project inspection                                    | VERIFIED                  | No patient module or table in new app at inspection. Legacy registry, registration, audited reads and update services exist; legacy patients uses patient_number, given_name, family_name, father_name, date_of_birth, sex_code, preferred_locale, is_active, created_by_user_id, registered_at and timestamps with id and clinic_id. No legacy patient rows read. | No migration of legacy patient data in scope.                                                                                  | Retain inspection as baseline.                                                           |
| 02                         | Dependencies                                          | VERIFIED                  | Clinics and Users have SQLite sign-off. Genders development has final acceptance.                                                                                                                                                                                                                                                                                  | Branches and Locales lack final acceptance; workspace Genders migration and seed not deployed.                                 | Keep persistent integration and final acceptance blocked.                                |
| 03                         | Schema and business rules                             | ACCEPTED                  | Written owner approval for 18 core fields, restrictive references, clinic-unique immutable patient number and registration branch, approved precision/blood values, default-deny branch-scoped access and named lifecycle.                                                                                                                                         | Sequence and PostgreSQL search objects require separate design approvals.                                                      | Approve designs below before dependent implementation.                                   |
| 04                         | Additive migration                                    | PARTIALLY IMPLEMENTED     | Base migration and PatientSchemaTest added. 3 tests / 51 assertions passed on verified in-memory SQLite including empty rollback/replay, immutable tenant/identity, reference and lifecycle constraints, and populated rollback refusal. Clinic-leading indexes cover clinic-only lookups without a redundant single-column index.                                 | PostgreSQL replay and separately approved search objects remain open. No persistent migration or seed ran.                     | Obtain disposable PostgreSQL approval and resolve earlier migration-chain compatibility. |
| 05                         | Model and enums                                       | VERIFIED                  | Patient model has approved relationships, enum and immutable date/time casts; mass assignment is closed by default and sensitive fields are hidden from default serialization. Model tests verify these boundaries.                                                                                                                                                | Not a substitute for endpoint policy and explicit field projection.                                                            | Retain protections in authorized services.                                               |
| 06                         | Factory and seeder                                    | VERIFIED                  | PatientFactory uses synthetic identities and explicit test registration context. SyntheticPatientSeeder requires uncached testing configuration, in-memory SQLite and FK enforcement. Tests create four synthetic fixtures across two clinics, including nullable data, different states and partial birth dates.                                                  | No persistent seed or production allocator.                                                                                    | Keep the synthetic seeder out of deployment.                                             |
| 07                         | Database constraints                                  | PARTIALLY IMPLEMENTED     | Expanded PatientSchemaTest checks required fields, restrictive FKs and composite tenant ordering, number/identity guards, lifecycle, date precision and rollback.                                                                                                                                                                                                  | PostgreSQL evidence remains mandatory.                                                                                         | Use approved disposable PostgreSQL after migration-chain clearance.                      |
| 08                         | Patient number allocation                             | VERIFIED                  | Owner approved the two-column counter design. Allocator and retention guards implemented and verified on disposable SQLite, including six committed registrations from two concurrent worker connections.                                                                                                                                                          | PostgreSQL SQL is implemented but not exercised; registration endpoint is not wired.                                           | Re-run concurrency on approved PostgreSQL at Step 43.                                    |
| 09                         | Patient write validation                              | PARTIALLY IMPLEMENTED     | Unrouted StorePatientRequest and UpdatePatientRequest cover validated demographic fields, active catalog references, date/precision pairing, and rejection of client-supplied identifiers or state. Isolated request tests passed.                                                                                                                                 | Named action requests, localization, authorized branch resolution and safe response handling require the application workflow. | Complete alongside the gated registration/lifecycle service.                             |
| 17, 26, 35                 | Merge, optional preferences, reports                  | NOT APPLICABLE — APPROVED | Owner exclusions; merged is reserved, with no transition to it.                                                                                                                                                                                                                                                                                                    | Legacy migration/mapping, hard deletion, branch sharing and clinical history are also excluded.                                | Do not implement excluded paths.                                                         |
| 10–16, 18–25, 27–34, 36–46 | Remaining implementation, verification and acceptance | BLOCKED                   | No production-facing patient routes, permission grants or UI added. Existing signed audit detail rows support signed field/value metadata.                                                                                                                                                                                                                         | Dependency sign-offs and PostgreSQL verification outstanding.                                                                  | Resume at Step 10 after clearing the integration gate. Stop before Table 50.             |

### Allocator design and PostgreSQL approvals

- **Per-clinic numbering — approved and implemented:** `patient_number_sequences` has only `clinic_id BIGINT` (PK and restrictive clinic FK) and positive `last_value BIGINT`. PostgreSQL uses INSERT ON CONFLICT with RETURNING. SQLite uses UPDATE RETURNING as its first write, then inserts only if no counter exists under the same write transaction; this lets its insert guard block replacement. Triggers protect counter ownership, monotonic increment and retention. No patients columns changed. Allocation requires a caller transaction; the future registration service must persist the patient and signed audit in that transaction, retry bounded contention and expose the number only after commit. A rollback does not issue a number. Existing patients block initialization rather than resetting their numbering.
- **PostgreSQL search — exact design awaiting approval:** DBA-provision `pg_trgm` on UTF-8 PostgreSQL. Add a separate migration with three indexes named `patients_first_name_trgm_idx`, `patients_last_name_trgm_idx` and `patients_father_name_trgm_idx`. For each corresponding field, use `CREATE INDEX ... ON patients USING gin ((lower(btrim(regexp_replace(normalize(field, NFC), '[[:space:]]+', ' ', 'g')))) gin_trgm_ops)`. Use the same expression under authorized branch scope with bound, escaped search patterns; no name query without sensitive-read permission. No normalized-name columns or original-name rewrites. Verify NFC, whitespace, case and collation with English/Dari/Pashto fixtures and measure the PostgreSQL query plan; verify SQLite separately.
- **Disposable PostgreSQL target — proposed, not provisioned or approved:** isolated loopback instance at `127.0.0.1:55449`, database `dental_patients_s01_disposable`, dedicated test role, no production credentials or copied patient data. An owner-approved equivalent target is acceptable. The existing permission catalog guard migration is SQLite-only, so full PostgreSQL migration replay also needs an approved compatibility plan; do not skip or modify applied migrations silently.
- **Audit integration:** Use existing signed `audit_log_changes` details for registration branch ID, trusted operating branch ID if available, changed field names and approved status transitions. Each detail is tied to the parent audit ID and signed by existing code. Patient writes must fail closed if required details cannot be stored. No audit schema or signing change proposed.

Read-only workspace recheck found no patients, genders or patient number sequence table. No patient business logic, permission grant, deployment, or Table 50 change was made.

**Latest verification and stop point:** PatientRequestValidationTest, PatientNumberAllocatorTest, PatientNumberConcurrencyTest, PatientSchemaTest and GenderCatalogTest passed **15 tests / 286 assertions**. SQLite isolation checks covered in-memory fixtures and the temporary shared file used by concurrent workers. Tests verify independent numbering, rollback without issuance, overflow, six-digit expansion, counter replacement/reset prevention, immutable patient numbers and unique committed registrations. Steps 01, 02, 03, 05, 06 and 08 are verified/accepted (6/46 = 13.0%); Steps 04, 07 and 09 have partial evidence, and three checkpoints are approved non-applicable. No end-to-end Patients CRUD, frontend/browser, TypeScript/build or PostgreSQL acceptance is claimed. Stop before Step 10: Branches and Locales sign-offs are open; persistent Genders deployment and PostgreSQL approvals are separate gates. The persistent workspace still has none of the three new tables.

### S01 Patients — Step 09: Request Validation

Date: 2026-12-06
Status: VERIFIED — AWAITING OWNER ACCEPTANCE

Verification:

- Focused validation: 6 tests, 238 assertions.
- Patients regression: 16 tests, 391 assertions.
- Failures: 0.
- Errors: 0.
- PHPUnit exit code: 0.
- Database: disposable SQLite.

Verified functionality:

- Required fields and maximum lengths.
- Blood group validation.
- Birth date and precision validation.
- Gender and locale validation.
- English, Dari and Pashto Unicode input.
- Unsafe Unicode rejection.
- Protected identity and actor fields.
- Unexpected field rejection.

Modified file:

- tests/Feature/PatientRequestValidationTest.php

Remaining blockers:

- Branches final acceptance.
- Locales final acceptance.
- Genders persistent deployment.
- Service-level authorization.
- PostgreSQL acceptance.

Next checkpoint: Step 10 — Patient Service.

### Table 49 resumption inspection

- The existing Patients code includes the 18-column migration, approved sequence migration and allocator, model, status enum, factory, synthetic seeder and unrouted store/update Form Requests. The Patients service directory contains only the allocator. PatientService, lifecycle and duplicate workflows, signed mutation auditing, policies and permissions, routes, queries and React pages remain open.
- The legacy registration migration uses `patient_number`, `given_name`, `family_name`, `date_of_birth`, `sex_code`, `preferred_locale`, `is_active`, `created_by_user_id` and `registered_at`. The approved v5.1 design adds a registration branch, catalog references and explicit lifecycle states. The comparison used schema source without reading patient records.
- Clinics and Users have documented SQLite sign-off. Genders has final development acceptance, and the catalog deployment reconciliation above confirms its persistent migration and four approved seeds. This closes the earlier Genders deployment blocker. Branches and Locales still lack documented final acceptance, so Step 10 is blocked under the owner’s dependency rule.
- PostgreSQL trigram design, the disposable target and migration-chain compatibility approval remain open. The prior disposable SQLite regression evidence stands at 16 tests and 391 assertions. This inspection made no application changes and ran no new tests or database writes.
- Six of 46 checkpoints are verified or accepted (13.0%). Step 09 has verification evidence and awaits owner acceptance. Three checkpoints are approved non-applicable. Resume with Step 10 after the dependency gate clears.

### Patients Step 10 dependency review

- **Clinic Branches, reviewed first:** The existing schema, retained platform workflow, permission gates and signed mutations have evidence in the Table 29 checklist. The prior disposable SQLite result was 24 tests and 305 assertions. A fresh component-only run passed all six Branches tests, including empty, read-only and closed-clinic states. The temporary Vitest configuration bypassed PHP route generation for this mocked component suite. Interactive English, Dari and Pashto workflows, RTL/LTR, validation, loading and access-denied screens remain unverified. PHP was unavailable on the shell PATH, so no new Laravel-backed browser or SQLite tests ran. No application change was indicated by the run.
- **Clinic Branches approval gates:** Table 29 still lists final acceptance for legal entities, countries, currencies and locales as open, as well as mandatory PostgreSQL verification. No approved disposable PostgreSQL target was found. Four of seven checklist stages have evidence for the retained scope (57.1% coverage at the stage level). Screen and database verification are partial and final acceptance is open. To continue on SQLite alone, owner approval must explicitly define the dependency sign-offs and whether PostgreSQL can be deferred for this scope.
- **Locales, inspection only:** Table 01 remains at 14 of 23 verified (60.9%). Outstanding decisions cover the schema and direct-write constraints, deletion policy, reader/writer authorization, audit detail and refusal policy, export scope and whether PostgreSQL is required. Outstanding verification covers locale mutation rollback and attribution, plus create/edit/status, errors and RTL/LTR in English, Dari and Pashto. No Locales implementation started while Clinic Branches remains at its gate.
- **Patients Step 09, submitted for owner acceptance:** Prior disposable SQLite recorded six focused validation tests with 238 assertions and 16 total Patients regression tests with 391 assertions, with zero failures and errors. Evidence covers required fields, limits, blood groups, birth-date precision, active catalog references, Unicode input and rejection, and protection against supplied identity, actor and unexpected fields. Service-level authorization remains a later checkpoint. Patients remains at six of 46 verified or accepted (13.0%) pending acceptance and dependency closure.

### Owner decisions and first Clinic Branches prerequisite

- **Countries SQLite verification complete, awaiting owner acceptance:** The owner approved the retained schema, authorization, signed audit and disabled exports. Current browser evidence covers English LTR, Dari RTL and Pashto RTL mutation flows and duplicate rejection, plus pagination, empty search, access denial and both disabled exports. SQLite integrity passed with zero FK violations and all 12 mutation signatures verified. Four frontend query tests passed, and the previous 66 backend tests with 759 assertions were reused. Countries stands at 22 of 23 checkpoints with SQLite approval or verification evidence (95.7%). PostgreSQL remains open. Details are in the [Countries review](Dental-MIS-v5.1-CRUD-countries.md).

- **Patients Step 09 accepted:** The owner accepted the six focused tests and 238 assertions and the 16 regression tests and 391 assertions. Seven of 46 checkpoints are verified or accepted (15.2%). Step 10 requires SQLite acceptance for Clinic Branches and Locales. PostgreSQL remains mandatory for final acceptance.
- **Clinic Branches verification scope:** The owner authorized continuation on disposable SQLite and deferred PostgreSQL verification while retaining mandatory prerequisite sign-offs. Branches depends on Clinic Legal Entities, which in turn requires Countries. Countries is the first unresolved prerequisite on this path. Currencies and Locales acceptance remain open.
- **Countries approval checkpoint:** The existing four-column schema, nullable unique ISO3, existing read and write gates, signed audit events, and protected routes have documented evidence. The earlier review reports 14 of 23 checkpoints verified (60.9%) and 66 disposable SQLite tests with 759 assertions. No new test ran at this approval checkpoint. To continue, confirm the existing schema and no-delete contract, decide whether to add database-level guards, and approve the read audience, audit detail/refusal policy, and export policy. Confirm whether Countries can receive a separate SQLite acceptance while its mandatory PostgreSQL verification remains open. Then complete interactive verification in English, Dari and Pashto before seeking acceptance. See [Countries inspection](Dental-MIS-v5.1-CRUD-countries.md).

## Tables 26–47 — CRUD inspection (6 December 2026)

### Scope and results

The current working tree, including pre-existing uncommitted changes, was the code baseline. The legacy comparison was limited to schema and source in `D:/dental/dentalMIS`. Matching legacy CREATE definitions were found for Tables 27, 29, 32 and 33. No exact CREATE match was located for the other tables in legacy migration and SQL sources. No legacy data or external deployment was queried. The five service tables below are described in the approved design. The main draft heading and early Table 41 deployment statement predate the approval and deployment reconciliation.

**New evidence from this inspection**

- Read-only SQLite opened `database/database.sqlite` with Node’s SQLite driver, enabled foreign keys for the inspection connection and used `PRAGMA query_only=ON`. All 17 present tables returned zero scoped foreign-key violations and `PRAGMA quick_check` returned `ok`. Primary keys, indexes, triggers and the migration ledger were checked. Tables 43–47 were absent. The local clinic, branch, department, position and service category translation tables and the base service category table were empty. This verifies the local file, not an external environment or a new application migration run.
- **50 frontend tests passed across 15 files.** The targeted run used an ephemeral Vitest configuration to bypass PHP route generation, with the repo’s existing generated routes. Tests render mocked components and lack real authorization and shared-prop behavior. The dentist suite also renders the assignment page and checks actions for active versus ended rows.
- **TypeScript passed** with `npm.cmd run types:check` on the current tree. This checks existing generated route typings. Production build and fresh Wayfinder generation were not run because PHP was unavailable on PATH. No new Laravel suite, authenticated browser test or PostgreSQL run was performed. Earlier test, browser and deployment evidence is expressly identified below. No database writes or application edits were made.
- English is provided through source keys. A source scan of literal React translation calls on the inspected page paths found corresponding entries in both `lang/fa-AF.json` and `lang/ps-AF.json`. Dynamic messages, language switch, native wording quality, responsive layout and real failure states need browser review. Empty content tables indicate an approved content or rollout decision may be needed, independently of interface dictionaries.

**CT-1 · HR translation pages overwrite shared Inertia props (Tables 35 and 37).** The middleware shares `locales` and `translations` at `app/Http/Middleware/HandleInertiaRequests.php:50` and `:53`. The HR controller sends a page paginator and locale options under the same keys at `app/Http/Controllers/Platform/HrNameTranslationController.php:35` and `:36`. The existing locale switcher reads the shared list at `resources/js/components/locale-switcher.tsx:14` and `:49`. The translation hook reads the shared dictionary at `resources/js/lib/i18n.ts:21` and falls back to the English key at `:12`. The response shape therefore displaces the expected interface dictionary and locale list. English fallback and incorrect switcher data follow from the source. The exact rendered symptoms were not reproduced in a live browser. `tests/frontend/hr-name-translations.test.tsx:10` stubs the hook and misses the collision. The earlier review flagged the same source issue at `P05-module-review.md:324`. Use distinct page prop names and verify the real shared data in an approved remediation pass.

### Checkpoints and calculation

Each applicable checkpoint has equal weight. Verified means current source or runtime evidence for the checkpoint at its stated level. Source checks verify wiring and implemented contracts, while backend runs, UI behavior and PostgreSQL parity have separate checkpoints. A test file without a traceable passing result does not close 21a. The historical counts for shared suites are cited without attributing the full suite independently to every table. Remaining includes all open checks, approvals and implementation. Percentages use verified ÷ (verified + remaining), rounded to one decimal. Exclusions are listed per table and never counted as completed.

| IDs       | Checkpoints                                                                                                                                                                   |
| --------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 01–07     | Current/legacy inspection, prerequisite acceptance, migration/shape, PK/FK, constraints/indexes, model/relationship or existing equivalent persistence, factory/seed strategy |
| 08–14     | Input validation, business logic, permission wiring, tenant/branch ownership checks, source-level data protections, signed audit integration, controller/routes               |
| 15–20     | Applicable listing controls, React workflow, navigation, language coverage through authenticated workflows, responsive and RTL/LTR behavior, approved PDF/Excel               |
| 21a / 21b | Passing backend suite / passing scoped frontend component suite                                                                                                               |
| 22a / 22b | TypeScript / production build with route generation                                                                                                                           |
| 23        | Interactive authenticated browser including errors, denial, empty/loading states and write transitions                                                                        |
| 24a / 24b | SQLite schema or runtime compatibility / PostgreSQL runtime parity on approved disposable database                                                                            |
| 25        | Persistent deployment in the local workspace SQLite file                                                                                                                      |
| 26 / 27   | Reconciled handoff documentation and evidence / final owner acceptance                                                                                                        |

Factory/seed requirements are excluded for established modules without an approved separate factory/seed deliverable. Existing tests use fixtures, and settings has provisioning/backfill. For 41 the factory exists and no seed data is approved. For 42–47 the draft delivery checklist includes a factory strategy and it remains open. Platform reference catalogs have no tenant-owned rows, so 11 is excluded for 41–44. Translation editors for 28/30 and the weekly editor for 31 exclude independent listing controls from the denominator. Clinic root exports at `routes/clinics.php:435–436` do not establish approved Table 28 translation exports. No table-specific PDF/Excel approval was located for this scope. No new permission grant or clinical self-service approval is inferred from platform routes. Existing platform administration, route-level access, database ownership checks and broader clinic-admin policy are separately evaluated.

### Consolidated status

| No. | Module                        | Verified tasks | Remaining tasks | Issues                                            | Blockers                                                                                                                                             | Completion % | Status  |
| --- | ----------------------------- | -------------: | --------------: | ------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- | -----------: | ------- |
| 26  | clinic_settings               |             20 |               8 | Numbering acceptance and browser run              | Tooth Numbering Systems SQLite acceptance. Clinics has SQLite sign-off.                                                                              |        71.4% | Partial |
| 27  | clinic_legal_entities         |             20 |               8 | Legacy field mapping and redaction UI             | Countries SQLite owner acceptance. Clinics SQLite accepted.                                                                                          |        71.4% | Partial |
| 28  | clinic_translations           |             18 |               9 | Identity guard gap + empty content                | Clinics and Locales; confirm clinic supported-locale/fallback contract.                                                                              |        66.7% | Partial |
| 29  | clinic_branches               |             20 |               8 | Prerequisite sign-offs and handover parity        | Clinic Legal Entities, Countries, Currencies, Locales. Clinics SQLite accepted.                                                                      |        71.4% | Partial |
| 30  | branch_translations           |             18 |               9 | Empty content and fallback verification           | Branches, Locales and branch/clinic locale configuration.                                                                                            |        66.7% | Partial |
| 31  | branch_working_hours          |             19 |               8 | Same-day boundary and browser verification        | Branches acceptance.                                                                                                                                 |        70.4% | Partial |
| 32  | user_branch_memberships       |             20 |               8 | History contract and concurrency                  | Branches acceptance. Users and Clinics have SQLite sign-off.                                                                                         |        71.4% | Partial |
| 33  | user_branch_roles             |             20 |               8 | Legacy actor mapping and regrant verification     | Memberships acceptance and approved Roles/Users contract.                                                                                            |        71.4% | Partial |
| 34  | departments                   |             19 |               9 | Unicode uniqueness parity                         | Clinics SQLite accepted. Shared permissions/audit and final HR scope acceptance.                                                                     |        67.9% | Partial |
| 35  | department_translations       |             19 |               9 | CT-1 + translation verification                   | Departments and Locales; clinic supported language configuration.                                                                                    |        67.9% | Partial |
| 36  | positions                     |             20 |               8 | Parent acceptance and Unicode parity              | Departments acceptance.                                                                                                                              |        71.4% | Partial |
| 37  | position_translations         |             19 |               9 | CT-1 + translation verification                   | Positions, Departments and Locales; clinic supported language configuration.                                                                         |        67.9% | Partial |
| 38  | employees                     |             19 |               9 | Personnel visibility and assignment coupling      | Departments/Positions, clinic users and clinic account eligibility. Branch assignments are prerequisite to some downstream Dentist behavior.         |        67.9% | Partial |
| 39  | dentists                      |             20 |               8 | License/registration parity and audience          | Employees, Countries, License Types and related employment eligibility.                                                                              |        71.4% | Partial |
| 40  | dentist_branch_assignments    |             20 |               8 | Later proposal differs from retained lifecycle    | Dentists, Clinic Branches and employee assignment coverage.                                                                                          |        71.4% | Partial |
| 41  | service_categories            |             21 |               8 | Browser coverage and delegated grants             | Shared platform access/audit contract and final catalog acceptance; deployed Table 42 is a runtime listing dependency (ServiceCategories.php:33–56). |        72.4% | Partial |
| 42  | service_category_translations |             20 |               9 | Empty content and authenticated translation flows | Table 41 final acceptance and Locales sign-off.                                                                                                      |        69.0% | Partial |
| 43  | services                      |              1 |              27 | No implementation or local table                  | Table 41 final acceptance and the recorded 41 → 42 → 43 sequence.                                                                                    |         3.6% | Missing |
| 44  | service_translations          |              1 |              27 | No implementation or local table                  | Table 43 missing; Locales acceptance remains open.                                                                                                   |         3.6% | Blocked |
| 45  | clinic_services               |              1 |              28 | No implementation or local table                  | Table 43 missing; approved sequence places it after 44. Clinics SQLite sign-off exists.                                                              |         3.4% | Blocked |
| 46  | clinic_service_translations   |              1 |              28 | No implementation or local table                  | Table 45 missing; Locales and clinic supported language acceptance remain open.                                                                      |         3.4% | Blocked |
| 47  | clinic_service_prices         |              1 |              28 | No implementation or local table                  | Table 45 missing; Currencies acceptance open; approved sequence follows 46.                                                                          |         3.4% | Blocked |

**Implementation and acceptance order**

1. **First actionable item.** Obtain the owner’s separate SQLite acceptance for **Countries**. The Countries review documents 22/23 checkpoints with SQLite approval or verification evidence and an open final approval. No new implementation is needed for this step. It unblocks the Table 27 prerequisite and then the Table 29 approval path. In parallel, submit the already tested **Tooth Numbering Systems** dependency for SQLite acceptance so Table 26 can progress.
2. With Clinics already signed off for SQLite, close Countries → **27** → **29** and close Currencies and Locales in parallel. Verify **28** after the retained locale/fallback dependencies and **26** after numbering. After **29**, verify **30**, **31** and **32**. Follow **32** and Roles/Users with **33**.
3. Follow Clinics → **34** → **36** → **38** → **39** → **40**. **35** can follow Departments and Locales. **37** can follow Positions and Locales. Address CT-1 once across both screens. **39** also needs Countries and License Types. **40** also needs accepted Branches and employee branch assignment coverage.
4. For the service catalog, complete sign-offs **41 → 42**, then the approved implementation sequence **43 → 44 → 45 → 46 → 47**. The current 41 listing also reads the deployed Table 42. Confirm Locales before translation acceptance and Currencies before prices. Invoice and treatment price snapshots require their own integration approval.
5. Record a separate disposable PostgreSQL run and final owner acceptance. Earlier authorization to continue with SQLite defers PostgreSQL for Branches while prerequisite sign-offs proceed. It leaves PostgreSQL acceptance open. No implementation is authorized by this report.

### Table-by-table assessment

#### Table 26 — clinic_settings

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** ClinicSetting; UpdateClinicSettingsRequest; ClinicSettingsService; ClinicSettingsController; clinic settings index and detail, sidebar at app-sidebar.tsx:388. One settings row per clinic, restrictive clinic/dental numbering keys, dental lookup index, identity and delete guards. Provisioning/backfill creates defaults. Query supports search, filtering, sorting and pagination. Updates are transactional and signed. Migration `database/migrations/2026_11_29_020000_create_clinic_settings_table.php` (local batch 26/27); routes `routes/clinics.php:218`; page `resources/js/pages/platform/tenants/clinic-settings/{index,show}.tsx`.
- **Exact issues.** No confirmed break in the approved 11-field workflow. Calendar and numeral presentation overrides are deferred. Cross-branch patient access remains locked off and grants required. Numbering compatibility depends on complete mappings and an active system.
- **Remaining development tasks.** Close numbering dependency, rerun settings regressions and exercise read/write and denial journeys.
- **Missing verification.** ClinicSettingsTest + ClinicSettingsAccessTest: 5 tests, 88 assertions; historical numbering suite 14 tests, 238 assertions. The current pass ran `tests/frontend/clinic-settings.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Tooth Numbering Systems SQLite acceptance. Clinics has SQLite sign-off.
- **Required owner approvals.** Retained contract approved at checkpoint 02. Record numbering and final settings acceptance; obtain approval separately for scope changes.
- **Recommended next action.** Obtain explicit SQLite acceptance for the numbering catalog using the recorded evidence.

#### Table 27 — clinic_legal_entities

> **Update 7 December 2026:** accepted by the owner for the SQLite scope only. The figures below are the 6 December baseline; see the last section of this report.

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** ClinicLegalEntity, legal-entity Form Request/service/query and platform list/forms with direct sidebar link. Restrictive clinic and country FKs, clinic/id identity key, status/country indexes. Draft creation/editing, registration and retirement preserve history. Tax identifier encrypted, hidden and excluded from flashed input. Filtered, sorted, paginated list and signed mutations. Migration `database/migrations/2026_11_29_040000_create_clinic_legal_entities_table.php` (local batch 28); routes `routes/clinics.php:104`; page `resources/js/pages/platform/tenants/clinic-legal-entities/index.tsx`.
- **Exact issues.** Legacy migration 2026_10_14_042729_create_v4_clinic_legal_entities_and_branches_tables.php:12 uses country_iso2, company_registration_no, tax_registration_no and status. Current country_code, registration_number, tax_identifier_encrypted and registration_status require explicit mapping for any import. Current 200/120/20 widths reflect the retained contract; registration date/number required outside drafts.
- **Remaining development tasks.** Get Countries SQLite sign-off, verify browser lifecycle, redaction and delegated view/write behavior, then submit for acceptance.
- **Missing verification.** ClinicLegalEntityTest: 2 tests, 62 assertions. The current pass ran `tests/frontend/clinic-legal-entities.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Countries SQLite owner acceptance. Clinics SQLite accepted.
- **Required owner approvals.** Retained schema and platform lifecycle approved. Final acceptance and any import policy remain open.
- **Recommended next action.** Submit Countries for SQLite owner acceptance.

#### Table 28 — clinic_translations

- **Current status.** Partial
- **Verified completion percentage.** 66.7% (18/27)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 16, 17, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 21a, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07, 15

- **Existing implementation.** ClinicTranslation and Clinic relation, SaveClinicTranslationRequest, ClinicTranslations and inline clinic editor. Composite clinic/locale PK, restrictive FKs and locale index, name 160 and optional description 4000. Scoped signed PUT/DELETE and enabled locale fallback. Full translation rows only supplied to managers (app/Http/Controllers/Platform/ClinicController.php:33). Parent list provides navigation and listing controls. Migration `database/migrations/2026_11_29_090000_create_clinic_translations_table.php` (local batch 31); routes `routes/clinics.php:432`; page `resources/js/pages/platform/tenants/clinics/index.tsx`.
- **Exact issues.** Database has no translation identity trigger unlike branch and HR translations. Direct key updates within valid FK/PK combinations can bypass the HTTP identity and audit boundary. No dedicated translation listing or export approved. Local content is empty.
- **Remaining development tasks.** Confirm whether to add database identity immutability; verify parent editor and localized fallback, management denial and removal.
- **Missing verification.** ClinicTranslationTest.php:34,79,96 covers fallback/audit, restricted reads and composite integrity. No isolated historical result located. The current pass ran `tests/frontend/clinics.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Clinics and Locales; confirm clinic supported-locale/fallback contract.
- **Required owner approvals.** Approve retained inline workflow and database guard decision; approve any starter content.
- **Recommended next action.** Confirm whether to add database identity immutability; verify parent editor and localized fallback, management denial and removal.

#### Table 29 — clinic_branches

> **Update 7 December 2026:** SQLite verification finished and waiting for owner acceptance. The figures below are the 6 December baseline; see the last section of this report.

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** ClinicBranch and Clinic relations, BranchController and BranchService, rules for active configuration and registered same-clinic legal entity, status/main controls in the clinic Branches page. Per-clinic code uniqueness, composite ownership FK and partial one-main index. Signed create/update/status/main, search, filter, sort, paging. Migration `database/migrations/2026_11_28_090000_create_clinic_branches_table.php` (local batch 22/32); routes `routes/clinics.php:437`; page `resources/js/pages/platform/tenants/clinics/branches/index.tsx`.
- **Exact issues.** Legacy migration 2026_10_14_042729_create_v4_clinic_legal_entities_and_branches_tables.php:46 uses primary_locale instead of default_locale_code. Partial unique index ensures at most one main; normal provisioning/handover handles existence. No week_start_day or audit branch FK approved. Recheck in-flight search changes at BranchQuery.php:64 and real search with punctuation and multilingual names.
- **Remaining development tasks.** Resolve prerequisite approvals, run clinic/branch authorization, search and handover regressions, then browser acceptance.
- **Missing verification.** BranchTest + ClinicAccessAcceptanceTest: 24 tests, 305 assertions. The current pass ran `tests/frontend/branches.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Clinic Legal Entities, Countries, Currencies, Locales. Clinics SQLite accepted.
- **Required owner approvals.** Retained scope approved; disposable SQLite continuation authorized, PostgreSQL deferred and still open. Final acceptance remains.
- **Recommended next action.** Finish Countries → Legal Entities and close Currencies and Locales sign-offs.

#### Table 30 — branch_translations

- **Current status.** Partial
- **Verified completion percentage.** 66.7% (18/27)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 16, 17, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 21a, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07, 15

- **Existing implementation.** BranchTranslation and branch relation, SaveBranchTranslationRequest, BranchTranslations and scoped controller with separate view/manage. Composite branch/locale PK and tenant branch FK, locale/clinic indexes and immutable identity. Ordered locale list reached from branch workflow, signed save/remove, with fallback covered in test source. Migration `database/migrations/2026_11_29_120000_create_branch_translations_table.php` (local batch 39); routes `routes/clinics.php:341`; page `resources/js/pages/platform/tenants/clinics/branches/translations/index.tsx`.
- **Exact issues.** Editor is a locale-sorted list (BranchTranslationController.php:25). No search, filter or pagination; no evidence those are required for the per-branch locale set. No local translated content. Enabled-locale and closed-parent behavior need acceptance.
- **Remaining development tasks.** Verify scoped editing, removal, fallback and invalid/disabled locale states in browser; confirm listing scope.
- **Missing verification.** BranchTranslationTest.php:76–185 covers schema, audit, closed parents, HTTP scope and fallback. No isolated historical result located. The current pass ran `tests/frontend/branch-translations.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Branches, Locales and branch/clinic locale configuration.
- **Required owner approvals.** Confirm existing locale list and fallback; approve any localized reference content and sign off.
- **Recommended next action.** Verify scoped editing, removal, fallback and invalid/disabled locale states in browser; confirm listing scope.

#### Table 31 — branch_working_hours

- **Current status.** Partial
- **Verified completion percentage.** 70.4% (19/27)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07, 15

- **Existing implementation.** BranchWorkingHour, SaveBranchWorkingHoursRequest, BranchWorkingHoursService and weekly branch editor. Composite ownership FK, unique branch/weekday/shift, clinic index and overlap/identity guards. Validated signed weekly replacement. Stored weekday 0–6, shift number 1–4 and HH:MM local wall time. Migration `database/migrations/2026_11_29_110000_create_branch_working_hours_table.php` (local batch 37); routes `routes/clinics.php:308`; page `resources/js/pages/platform/tenants/clinics/branches/working-hours/index.tsx`.
- **Exact issues.** Approved same-day model cannot represent a continuous shift through midnight (24:00 unavailable). Overlap and touching times refused. Closed parents frozen. No separate delete route; weekly replacement is the write contract.
- **Remaining development tasks.** Verify schedule editor, validation/denial and empty week in browser. Close branch dependency and run PostgreSQL overlap/date behavior.
- **Missing verification.** BranchWorkingHoursTest: 9 tests, 99 assertions. The current pass ran `tests/frontend/branch-working-hours.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Branches acceptance.
- **Required owner approvals.** Retained whole-week and same-day contract approved. Overnight behavior requires separate approval if requested. Final acceptance open.
- **Recommended next action.** Verify schedule editor, validation/denial and empty week in browser. Close branch dependency and run PostgreSQL overlap/date behavior.

#### Table 32 — user_branch_memberships

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** UserBranchMembership, SaveBranchMembershipRequest, BranchMembershipQuery/Service, BranchMembershipAccess and branch editor. Generated ID, restrictive users/clinic FKs, composite branch FK, partial primary uniqueness and temporal guards. Signed grant/edit/status, eligibility and searchable, sortable, filtered and paginated history. Migration `database/migrations/2026_11_30_090000_create_user_branch_memberships_table.php` (local batch 43); routes `routes/clinics.php:368`; page `resources/js/pages/platform/tenants/clinics/branches/memberships/index.tsx`.
- **Exact issues.** Legacy 2026_10_14_045924_create_v4_user_branch_memberships_table.php:23 uses one unique tenant/user/branch pair. Current dated, non-overlapping history and terminal revoked state must be preserved if mapping historical rows. Upcoming/expired derived. Owner has yet to approve retained contract.
- **Remaining development tasks.** Approve current lifecycle; verify concurrent overlap and reassignment, scoped access and revoked history in supported engines and browser.
- **Missing verification.** BranchMembershipTest + ClinicAccessAcceptanceTest: 14 tests, 237 assertions. The current pass ran `tests/frontend/branch-memberships.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Branches acceptance. Users and Clinics have SQLite sign-off.
- **Required owner approvals.** Approve dated history, existing platform audience and any import mapping, then final acceptance. No patient access expansion assumed.
- **Recommended next action.** Approve current lifecycle; verify concurrent overlap and reassignment, scoped access and revoked history in supported engines and browser.

#### Table 33 — user_branch_roles

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Membership-role relation pivot and BranchRoleAssignments/BranchRoleQuery. Composite membership/role PK, restrictive role/membership/assigner FKs and role/assigner indexes. Scoped signed grant/remove, separate read/manage gates and searchable, sortable and paginated membership role list. Migration `database/migrations/2026_11_30_100000_create_user_branch_roles_table.php` (local batch 44); routes `routes/clinics.php:382`; page `resources/js/pages/platform/tenants/clinics/branches/memberships/roles.tsx`.
- **Exact issues.** Legacy 2026_10_14_073651_create_v4_user_branch_roles_table.php:18 has id, clinic_id and created_at; current pivot derives tenant, requires assigned_by and assigned_at. No safe automatic actor attribution established for imports. Revoked memberships freeze existing grants and confer no access; replacement memberships need explicit grants.
- **Remaining development tasks.** Verify viewer vs management, cross-clinic denial, revoke/regrant and history in browser and PostgreSQL. Confirm import policy if needed.
- **Missing verification.** BranchRoleTest + ClinicAccessAcceptanceTest: 12 tests, 190 assertions. The current pass ran `tests/frontend/branch-roles.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Memberships acceptance and approved Roles/Users contract.
- **Required owner approvals.** Retained pivot approved. Any historical actor mapping or audience change requires approval; final acceptance open.
- **Recommended next action.** Verify viewer vs management, cross-clinic denial, revoke/regrant and history in browser and PostgreSQL. Confirm import policy if needed.

#### Table 34 — departments

- **Current status.** Partial
- **Verified completion percentage.** 67.9% (19/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 21a, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Department model and nested clinic routes at routes/clinics.php:284, shared platform/clinic list, controller validation and Departments service. Generated PK, restrictive clinic FK, clinic/id uniqueness and case-normalized unique clinic/name. Signed create, rename and deactivate/reactivate. Sidebar and searchable, sortable, filtered list with pagination. Migration `database/migrations/2026_11_30_170000_create_departments_table.php` (local batch 49); routes `routes/clinics.php:121`; page `resources/js/pages/platform/tenants/clinics/departments/index.tsx`.
- **Exact issues.** No exact legacy table definition found. Case-normalized database uniqueness uses lower(name); non-ASCII case-folding parity is unverified. Deactivation is supported; deletion is guarded.
- **Remaining development tasks.** Confirm lifecycle/title rules and test Unicode search/uniqueness and active-child constraints, then complete browser verification.
- **Missing verification.** DepartmentTest.php:34–105 covers lifecycle/audit, tenant scope, denied access and database guards. No isolated historical result located. The current pass ran `tests/frontend/departments.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Clinics SQLite accepted. Shared permissions/audit and final HR scope acceptance.
- **Required owner approvals.** Confirm retained department contract and final acceptance.
- **Recommended next action.** Confirm lifecycle/title rules and test Unicode search/uniqueness and active-child constraints, then complete browser verification.

#### Table 35 — department_translations

- **Current status.** Partial
- **Verified completion percentage.** 67.9% (19/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 21a, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Query builder tables, HrNameTranslations and HrNameTranslationController with inline validation. Composite department/locale PK, composite tenant FK, locale/clinic indexes, identity guard. Parent-linked locale editor supports search/filter/sort/paging and signed PUT/DELETE. Migration `database/migrations/2026_12_01_010000_create_hr_name_translations_tables.php` (local batch 55); routes `routes/clinics.php:200`; page `resources/js/pages/platform/tenants/clinics/departments/translations.tsx`.
- **Exact issues.** Inertia page keys overwrite shared language data (CT-1 below). Component test stubs localization, so the green suite does not validate that integration. Local business translation rows are empty.
- **Remaining development tasks.** After approval fix CT-1 and verify actual language switch, localized form, fallback and denial end to end. Add regression using the real shared prop names.
- **Missing verification.** HrNameTranslationTest.php:44–101 covers both HR translation kinds. No isolated historical pass located. The current pass ran `tests/frontend/hr-name-translations.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Departments and Locales; clinic supported language configuration.
- **Required owner approvals.** Confirm retained translation/fallback policy and final acceptance. Authorize separate remediation pass.
- **Recommended next action.** Record CT-1 for an approved remediation pass.

#### Table 36 — positions

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Position model, SavePositionRequest and Positions service with department-linked screen. Composite ownership FK, department/title uniqueness, active-parent checks, query filtering/search/sort/page and signed create, rename/status. Employee migration adds clinic/department/id index at 2026_11_30_220000_create_employees_table.php:21. Migration `database/migrations/2026_11_30_190000_create_positions_table.php` (local batch 51); routes `routes/clinics.php:273`; page `resources/js/pages/platform/tenants/clinics/departments/positions/index.tsx`.
- **Exact issues.** Current title limit is 120 with department-scoped uniqueness; this is approved. No exact legacy schema found. Unicode lower(title) uniqueness and search parity still need evidence.
- **Remaining development tasks.** Close Departments acceptance, verify list, denial and active-parent/UI behavior, run PostgreSQL parity.
- **Missing verification.** PositionTest: 3 tests, 49 assertions. The current pass ran `tests/frontend/positions.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Departments acceptance.
- **Required owner approvals.** Retained schema and lifecycle approved. Final acceptance open.
- **Recommended next action.** Close Departments acceptance, verify list, denial and active-parent/UI behavior, run PostgreSQL parity.

#### Table 37 — position_translations

- **Current status.** Partial
- **Verified completion percentage.** 67.9% (19/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 21a, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Shared HR translation controller/editor and query service, scoped via clinic and department to position. Composite position/locale PK, tenant FK and identity guard, locale/clinic indexes, signed save/delete, search/filter/sort/pagination. Migration `database/migrations/2026_12_01_010000_create_hr_name_translations_tables.php` (local batch 55); routes `routes/clinics.php:200`; page `resources/js/pages/platform/tenants/clinics/departments/translations.tsx`.
- **Exact issues.** Shares CT-1 with Table 35. Existing mocked RTL component cannot prove that shared dictionary and language options survive. Local business translation rows are empty.
- **Remaining development tasks.** After approval fix shared props once and verify position-specific routing, locale and cross-parent denial independently of departments.
- **Missing verification.** HrNameTranslationTest.php:44–101; no isolated historical pass located. The current pass ran `tests/frontend/hr-name-translations.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Positions, Departments and Locales; clinic supported language configuration.
- **Required owner approvals.** Confirm retained policy and final acceptance. Authorize separate remediation pass.
- **Recommended next action.** Record CT-1 for an approved remediation pass.

#### Table 38 — employees

- **Current status.** Partial
- **Verified completion percentage.** 67.9% (19/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 21a, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Employee model, SaveEmployeeRequest, Employees service, global read and clinic-specific write forms. Generated PK, clinic/employee number and user-link uniqueness, composite clinic/department/position ownership and history triggers. Signed hire, edit and termination. Search/filter/sort/page and platform sidebar. Migration `database/migrations/2026_11_30_220000_create_employees_table.php` (local batch 53); routes `routes/clinics.php:141`; page `resources/js/pages/platform/tenants/clinics/employees/index.tsx`.
- **Exact issues.** No exact legacy table definition found. Employee names and optional user link are sensitive administrative data. Existing platform listing is intentionally cross-clinic for authorized readers; confirm delegated audience and exported fields before any expansion. Assignment eligibility depends on the related employee branch assignment workflow.
- **Remaining development tasks.** Review least-privilege and presentation of user links, and verify all status transitions and assignment coupling in browser and PostgreSQL.
- **Missing verification.** EmployeeTest.php:42–142 covers hire/search/terminate, links, assignments, denials and database guard behavior. No isolated historical pass located. The current pass ran `tests/frontend/employees.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Departments/Positions, clinic users and clinic account eligibility. Branch assignments are prerequisite to some downstream Dentist behavior.
- **Required owner approvals.** Approve personnel read/write audience, identity/history rules and final acceptance.
- **Recommended next action.** Review least-privilege and presentation of user links, and verify all status transitions and assignment coupling in browser and PostgreSQL.

#### Table 39 — dentists

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** DentistController inline validation and Dentists query/service, global list and clinic registration/update. Query-builder persistence. Composite employee and country/license type FKs, generated PK and country/case-normalized registration uniqueness. Signed lifecycle events and searchable/filterable/sortable paginated React list with sidebar. Migration `database/migrations/2026_12_01_000000_create_dentists_tables.php` (local batch 54); routes `routes/clinics.php:171`; page `resources/js/pages/platform/tenants/clinics/dentists/index.tsx`.
- **Exact issues.** No exact legacy CREATE definition found. No dedicated Eloquent model/factory; existing workflow uses the query builder. Confirm policy for professional registration visibility and durable uniqueness across clinics. No PostgreSQL evidence for license/date/uniqueness behavior.
- **Remaining development tasks.** Verify registration/status errors, view-only audience and assignment dependency, then test license/country and uniqueness parity.
- **Missing verification.** DentistTest: 5 tests, 110 assertions shared with Table 40. The current pass ran `tests/frontend/dentists.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Employees, Countries, License Types and related employment eligibility.
- **Required owner approvals.** Confirm professional fields visibility and license/history rules; final acceptance.
- **Recommended next action.** Verify registration/status errors, view-only audience and assignment dependency, then test license/country and uniqueness parity.

#### Table 40 — dentist_branch_assignments

- **Current status.** Partial
- **Verified completion percentage.** 71.4% (20/28)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 07

- **Existing implementation.** Query builder and scoped DentistAssignmentController/DentistAssignments. Composite dentist and branch FKs, generated PK, dentist and branch lookup indexes, range/overlap/history guards. Validated signed create, edit, end and cancel. List, search/filter/sort/page and navigation from dentist or global assignment list. Migration `database/migrations/2026_12_01_000000_create_dentists_tables.php` (local batch 54); routes `routes/clinics.php:174`; page `resources/js/pages/platform/tenants/clinics/dentists/assignments.tsx`.
- **Exact issues.** Approved active/ended/cancelled differs from later proposed planned/active/ended. Future starts use starts_on; cancelled history persists. Requires eligible dentist and covering employee branch assignment. No dedicated model/factory.
- **Remaining development tasks.** Verify date boundaries, coverage and overlap/concurrency in supported databases and localized UI. Reconcile checklist language to retained approval.
- **Missing verification.** DentistTest: 5 tests, 110 assertions shared with Table 39. The current pass ran `tests/frontend/dentists.test.tsx` with mocks, including the assignment-page action check at line 117. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Dentists, Clinic Branches and employee assignment coverage.
- **Required owner approvals.** Retained seven columns and statuses approved. Any planned state or membership-scoped administration requires separate authorization. Final acceptance open.
- **Recommended next action.** Verify date boundaries, coverage and overlap/concurrency in supported databases and localized UI. Reconcile checklist language to retained approval.

#### Table 41 — service_categories

- **Current status.** Partial
- **Verified completion percentage.** 72.4% (21/29)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 07, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 11

- **Existing implementation.** ServiceCategory model and factory, ServiceCategories, controller validation, permission-gated master-data page and sidebar. Generated PK, restrictive self-parent FK, parent index, case-insensitive unique immutable code and no-delete/cycle guards. Signed create/edit/deactivate/reactivate. Search/filter/sort/page includes localized entries through 42. Migration `database/migrations/2026_12_05_000000_create_service_categories_table.php` (local batch 64); routes `routes/service-categories.php:9`; page `resources/js/pages/platform/master-data/service-categories/index.tsx`.
- **Exact issues.** Live table exists and is empty, superseding the older draft's unapplied statement. Existing browser record leaves edit, deactivate, delegated viewer and mobile open. PostgreSQL trigger and concurrent reparenting parity unverified.
- **Remaining development tasks.** Finish interaction and native-language/mobile review, confirm delegated grants and reference-content plan if needed, run PostgreSQL migration/guard tests.
- **Missing verification.** ServiceCategoryTest previously 4 tests, 65 assertions. Later joint catalog run 35 tests, 532 assertions. Historic disposable browser created categories, checked duplicate refusal, search and EN/FA/PS with RTL. The current pass ran `tests/frontend/service-categories.test.tsx` with mocks. Complete the remaining browser scenarios identified above. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Shared platform access/audit contract and final catalog acceptance; deployed Table 42 is a runtime listing dependency (ServiceCategories.php:33–56).
- **Required owner approvals.** S1–S8 approved. Final Table 41 approval pending. Granting roles or adding starter content requires separate approval.
- **Recommended next action.** Complete the outstanding browser states and submit Table 41 for acceptance.

#### Table 42 — service_category_translations

- **Current status.** Partial
- **Verified completion percentage.** 69.0% (20/29)
- **Verified checkpoints.** 01, 03, 04, 05, 06, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 21a, 21b, 22a, 24a, 25
- **Open checkpoints.** 02, 07, 18, 19, 22b, 23, 24b, 26, 27
- **Excluded checkpoints.** 20, 11

- **Existing implementation.** ServiceCategoryTranslation model and relations, dedicated Form Request/service, inline category dialog, restricted translation payload and separate translation management permission. Composite category/locale PK, restrictive FKs, locale index and identity guard. Signed transactional PUT/DELETE and resolved category name/search integration. Migration `database/migrations/2026_12_05_010000_create_service_category_translations_table.php` (local batch 65); routes `routes/service-categories.php:20`; page `resources/js/pages/platform/master-data/service-categories/index.tsx`.
- **Exact issues.** Deployed but empty. The historical catalog account check records no linked role grants in this area. No independent translation list is required by the recorded inline workflow. No browser translation mutation evidence found.
- **Remaining development tasks.** Verify EN/FA/PS translation edit/removal, search/fallback and restricted actions through authenticated UI, then PostgreSQL parity.
- **Missing verification.** Prior 35-test/532-assertion joint catalog run included translation HTTP, denied write, validation, listing and event/detail signatures. The current pass ran `tests/frontend/service-categories.test.tsx` with mocks. Authenticated, localized CRUD and responsive/error-state journeys still need evidence. Current production build and PostgreSQL parity are open.
- **Dependency blockers.** Table 41 final acceptance and Locales sign-off.
- **Required owner approvals.** S1–S8 approved for scope. Confirm translation content and any role grants separately, then final acceptance.
- **Recommended next action.** Verify authenticated translation writes and fallback with a disposable fixture after Table 41 sign-off.

#### Table 43 — services

- **Current status.** Missing
- **Verified completion percentage.** 3.6% (1/28)
- **Verified checkpoints.** 01
- **Open checkpoints.** 02, 03, 04, 05, 06, 07, 08, 09, 10, 12, 13, 14, 15, 16, 17, 18, 19, 21a, 21b, 22a, 22b, 23, 24a, 24b, 25, 26, 27
- **Excluded checkpoints.** 20, 11

- **Existing implementation.** Approved design only. Platform catalog with generated ID, restrictive category FK, immutable case-insensitive unique code, name, optional 1–1440-minute duration and active flag. See `docs/reviews/services-pricing-schema-draft.md:36` and approval at line 122.
- **Exact issues.** No matching local table, current migration, model/relationship, factory/seed, Form Request/controller validation, service, route, table-specific authorization, audit, CRUD/listing, React page, navigation, translations or scoped tests were located. No runtime defect or vulnerability can be verified for absent endpoints.
- **Remaining development tasks.** Migration/guards, category relationship, factory and no-starter-data policy, validated platform view/manage actions, signed lifecycle, searchable/filterable/paginated UI and localized navigation. Reject new assignment to inactive categories.
- **Missing verification.** Everything downstream of the design review, including two-engine constraints, signed audit/denial tests, EN/Dari/Pashto browser and responsive states, type/build, deployment and acceptance.
- **Dependency blockers.** Table 41 final acceptance and the recorded 41 → 42 → 43 sequence.
- **Required owner approvals.** S1–S8 are already approved. Schedule Table 43 after 41/42 sign-off and confirm migration/deployment target. Final acceptance remains open.
- **Recommended next action.** Close the parent gate and use the approved design as the implementation baseline.

#### Table 44 — service_translations

- **Current status.** Blocked
- **Verified completion percentage.** 3.6% (1/28)
- **Verified checkpoints.** 01
- **Open checkpoints.** 02, 03, 04, 05, 06, 07, 08, 09, 10, 12, 13, 14, 15, 16, 17, 18, 19, 21a, 21b, 22a, 22b, 23, 24a, 24b, 25, 26, 27
- **Excluded checkpoints.** 20, 11

- **Existing implementation.** Approved design only. Composite service/locale PK and restrictive FKs, display name and optional description. See `docs/reviews/services-pricing-schema-draft.md:47` and approval at line 122.
- **Exact issues.** No matching local table, current migration, model/relationship, factory/seed, Form Request/controller validation, service, route, table-specific authorization, audit, CRUD/listing, React page, navigation, translations or scoped tests were located. No runtime defect or vulnerability can be verified for absent endpoints.
- **Remaining development tasks.** Add immutable identity, locale lookup and validated/audited per-language write/remove and fallback; establish platform read/manage permissions and localized service editor with ownership/locale tests.
- **Missing verification.** Everything downstream of the design review, including two-engine constraints, signed audit/denial tests, EN/Dari/Pashto browser and responsive states, type/build, deployment and acceptance.
- **Dependency blockers.** Table 43 missing; Locales acceptance remains open.
- **Required owner approvals.** S1–S8 are already approved. Approve execution after Services and confirm the enabled-locale/fallback policy. Final acceptance remains open.
- **Recommended next action.** Close the parent gate and use the approved design as the implementation baseline.

#### Table 45 — clinic_services

- **Current status.** Blocked
- **Verified completion percentage.** 3.4% (1/29)
- **Verified checkpoints.** 01
- **Open checkpoints.** 02, 03, 04, 05, 06, 07, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 21a, 21b, 22a, 22b, 23, 24a, 24b, 25, 26, 27
- **Excluded checkpoints.** 20

- **Existing implementation.** Approved design only. Generated ID plus (clinic_id, id) unique identity, optional catalog FK for clinic-defined offerings, per-clinic case-insensitive immutable code, display name, optional duration and active flag. See `docs/reviews/services-pricing-schema-draft.md:56` and approval at line 122.
- **Exact issues.** No matching local table, current migration, model/relationship, factory/seed, Form Request/controller validation, service, route, table-specific authorization, audit, CRUD/listing, React page, navigation, translations or scoped tests were located. No runtime defect or vulnerability can be verified for absent endpoints.
- **Remaining development tasks.** Build tenant-safe persistence, platform view/manage authorization and scoped binding, signed lifecycle and searchable clinic forms. Validate catalog eligibility, fallback and custom-service fields, with two-clinic denial tests.
- **Missing verification.** Everything downstream of the design review, including two-engine constraints, signed audit/denial tests, EN/Dari/Pashto browser and responsive states, type/build, deployment and acceptance.
- **Dependency blockers.** Table 43 missing; approved sequence places it after 44. Clinics SQLite sign-off exists.
- **Required owner approvals.** S1–S8 are already approved. Confirm clinic override/read policy and execution after catalog acceptance. Self-service remains a separate decision. Final acceptance remains open.
- **Recommended next action.** Close the parent gate and use the approved design as the implementation baseline.

#### Table 46 — clinic_service_translations

- **Current status.** Blocked
- **Verified completion percentage.** 3.4% (1/29)
- **Verified checkpoints.** 01
- **Open checkpoints.** 02, 03, 04, 05, 06, 07, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 21a, 21b, 22a, 22b, 23, 24a, 24b, 25, 26, 27
- **Excluded checkpoints.** 20

- **Existing implementation.** Approved design only. Composite clinic-service/locale PK, restrictive locale FK and composite (clinic_id, clinic_service_id) tenant FK, name and description. See `docs/reviews/services-pricing-schema-draft.md:68` and approval at line 122.
- **Exact issues.** No matching local table, current migration, model/relationship, factory/seed, Form Request/controller validation, service, route, table-specific authorization, audit, CRUD/listing, React page, navigation, translations or scoped tests were located. No runtime defect or vulnerability can be verified for absent endpoints.
- **Remaining development tasks.** Build scoped model/persistence and locale UI with validated upsert/delete, permissions, fallback and signed mutations. Verify foreign-clinic links, disabled locale and localized search on both engines.
- **Missing verification.** Everything downstream of the design review, including two-engine constraints, signed audit/denial tests, EN/Dari/Pashto browser and responsive states, type/build, deployment and acceptance.
- **Dependency blockers.** Table 45 missing; Locales and clinic supported language acceptance remain open.
- **Required owner approvals.** S1–S8 are already approved. Confirm interaction of clinic and catalog translations and approve execution after Table 45. Final acceptance remains open.
- **Recommended next action.** Close the parent gate and use the approved design as the implementation baseline.

#### Table 47 — clinic_service_prices

- **Current status.** Blocked
- **Verified completion percentage.** 3.4% (1/29)
- **Verified checkpoints.** 01
- **Open checkpoints.** 02, 03, 04, 05, 06, 07, 08, 09, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 21a, 21b, 22a, 22b, 23, 24a, 24b, 25, 26, 27
- **Excluded checkpoints.** 20

- **Existing implementation.** Approved design only. Generated ID, composite clinic/service ownership, currency FK, effective dates and active flag. Approved draft uses NUMERIC(18,4), currency minor units, an explicit upper bound and end-exclusive dates. See `docs/reviews/services-pricing-schema-draft.md:80` and approval at line 122.
- **Exact issues.** No matching local table, current migration, model/relationship, factory/seed, Form Request/controller validation, service, route, table-specific authorization, audit, CRUD/listing, React page, navigation, translations or scoped tests were located. No runtime defect or vulnerability can be verified for absent endpoints.
- **Remaining development tasks.** Build exact money validation, price list/forms, permissions, signed transactions, lookup index and race-safe nonoverlap guards on both engines. Freeze started prices except one end date; allow unstarted removal or deactivation under S5. Test boundaries, concurrency, minor units and visibility. Downstream invoice/treatment price snapshots belong to their own integration.
- **Missing verification.** Everything downstream of the design review, including two-engine constraints, signed audit/denial tests, EN/Dari/Pashto browser and responsive states, type/build, deployment and acceptance.
- **Dependency blockers.** Table 45 missing; Currencies acceptance open; approved sequence follows 46.
- **Required owner approvals.** S1–S8 are already approved. Confirm exact SQLite representation and rounding/reporting decisions with the owner; retain approved precision instead of inheriting the earlier NUMERIC(19,4) proposal. Approve disposable PostgreSQL target. Final acceptance remains open.
- **Recommended next action.** Close the parent gate and use the approved design as the implementation baseline.

## Countries P01.01 SQLite acceptance and Table 27 handoff (6 December 2026)

Countries completed 23/23 SQLite checkpoints under the owner-authorized acceptance condition. Fresh evidence includes 66 Laravel tests and 759 assertions on in-memory SQLite, four frontend query tests, a production build with fresh Wayfinder generation, and authenticated English/Dari/Pashto browser workflows on a disposable file-backed database. All 12 browser mutation signatures verified. PostgreSQL and overall final acceptance remain open. See [Countries review](Dental-MIS-v5.1-CRUD-countries.md).

**Table 27 prerequisite checkpoint.** Clinics and Countries now have separate SQLite acceptance. The recorded Table 27 scope remains the retained ten-field, platform-only draft/register/retire workflow with encrypted tax data. No schema or authorization change is needed to verify it. Clinic Branches still depends on Table 27 acceptance, plus Currencies and Locales. The earlier Table 27 status is preserved above.

- **Table 27 regression checkpoint passed.** Fresh in-memory SQLite run passed 2 Laravel tests and 62 assertions with exit code 0. Coverage includes unauthenticated and unprivileged denial, wrong-clinic binding, validation, draft/register/retire history, encrypted tax storage and payload/audit redaction. Three targeted React component tests passed. The production bundle used for Countries also includes the legal-entities page. Table 27 remains at 5/7 retained-scope stages (71.4%) while interactive verification and owner sign-off are open. PostgreSQL remains separate and mandatory for final closure.

### Table 27 authenticated browser checkpoint (7 December 2026)

- Fresh compiled-app browser run passed draft creation, editing, registration, retirement, removal of edit actions after registration, and tax identifier redaction in English LTR, Dari RTL and Pashto RTL. An authenticated account without the legal-entity read grant received HTTP 403. No uncaught page errors were reported.
- The disposable SQLite fixture contained three retired legal entities and 12 valid signed legal-entity mutations. Integrity was OK, and the foreign-key check returned zero violations.
- The first browser harness used an exact label match for the wrapped clinic select and timed out before submitting. The corrected harness selected the two dropdowns within the dialog and passed. No application change resulted.

- **Responsive and authorization checks passed.** At 390 px the form saved, showed its processing state, and displayed a server error when registration lacked a date. The empty list and empty filtered search worked. A delegated view-only account could read the draft but could not see mutation controls or submit a write (HTTP 403).
- **Table 27 SQLite evidence is ready for owner review.** Six of seven retained-scope stages are complete (85.7%). In the detailed matrix this is 26/28 checkpoints (92.9%), with PostgreSQL runtime verification and owner acceptance open. The existing ten-column schema, platform scope and lifecycle remain the basis of acceptance. No application changes are needed for the verified scope.
- **Stop at the owner gate.** Record explicit separate SQLite acceptance for Table 27 before opening Clinic Branches. Branches also needs separate Currencies and Locales sign-offs. Neither the shared HR Inertia remediation nor Tables 43–47 has reached its implementation stage.

## Tables 26-47 development continuation (7 December 2026)

- **Dependency verification checkpoint.** Countries remains separately accepted for SQLite (23/23), with mandatory PostgreSQL open. Table 27 remains at 26/28 (92.9%) pending explicit separate SQLite acceptance and PostgreSQL. No newer owner acceptance was located. Table 29 still requires Table 27, Currencies and Locales.
- **Fresh disposable SQLite dependency regressions.** Tooth Numbering and Mappings passed 20 tests / 278 assertions. Currency plus country-locale integration passed 70 tests / 858 assertions. Locales passed 56 tests / 1,059 assertions. All exited 0. No prerequisite was closed based on regression evidence alone. Table 26 remains at 20/28 (71.4%) pending numbering sign-off and its own remaining checks. The Currencies retained schema is approved but fiscal validation, access/audit and export scope require decisions where they change the existing contract. Locales requires a written retained-contract decision before acceptance. No PostgreSQL run or database deployment occurred.
- **Tables 35 and 37 remediation checkpoint.** The requested prop fix was handled as a separate checkpoint because it does not depend on Clinic Branches. `HrNameTranslationController.php` now sends the editor paginator and clinic locale options as `nameTranslationRows` and `nameTranslationLocales`. The shared React page consumes those properties. The existing shared dictionary and locale-switcher properties retain their original contract. No schema, access policy or audit change was needed.
- **Regression checkpoint passed.** Modified `app/Http/Controllers/Platform/HrNameTranslationController.php`, `resources/js/pages/platform/tenants/clinics/departments/translations.tsx`, `tests/Feature/HrNameTranslationTest.php` and `tests/frontend/hr-name-translations.test.tsx`. Both route responses are now tested for real shared language props and separate clinic locale eligibility. Departments, Positions and HR translation feature suites passed 13 tests / 297 assertions. Three component suites passed 7 tests. The backend checkpoint raises each translation table from 19/28 to 20/28 (71.4%) pending the remaining verification and approvals.

- **Build checkpoint passed.** TypeScript passed on the working tree. The production build passed with fresh Wayfinder generation in a disposable copy. The build checkpoint raises each HR translation table to 21/28 (75.0%). The first browser harness matched all three controls named Language, so that attempt supplied no interactive verification. The retry targets the shared switcher explicitly.

- **Localization browser regression passed.** Authenticated Edge exercised the actual language switcher on both routes. English LTR, Dari RTL and Pashto RTL showed the correct heading, all interface language options, and each page's clinic translation row. The position row rendered at 390 px, and no uncaught page errors occurred. The disposable SQLite fixture passed integrity and foreign-key checks. This closes the reported prop collision. Broader editor browser CRUD/error coverage, dependency sign-offs, PostgreSQL, and final acceptance remain open. Each table remains at 21/28 (75.0%) in the full matrix.
- **Approval gates.** Request explicit separate SQLite acceptance for Table 27 before opening Clinic Branches and a decision on separate numbering acceptance before resuming Clinic Settings. Obtain the Currencies and Locales retained-scope decisions and complete their remaining workflow verification. The approved service draft remains the starting point for Tables 43-47 after 41 and 42 are accepted. No persistent deployment or applied migration changes were made.

## Owner decisions and Table 29 verification (7 December 2026)

### Owner decisions merged from the separate notes

- **Table 27 clinic_legal_entities: accepted for SQLite only** ([note](table-027-sqlite-acceptance-2026-12-07.md)). 26/28 (92.9%). PostgreSQL and final acceptance stay open.
- **Currencies and Locales: accepted as they are, SQLite only** ([note](currencies-locales-sqlite-acceptance-2026-12-07.md)). Open design questions are not implemented and current behaviour is retained.
- Neither decision approves a persistent migration or deployment. These replace the older "approval gates" bullet above for Table 27, Currencies and Locales.

### Table 29 clinic_branches: ready for SQLite acceptance, 26/28 (92.9%)

Checkpoints 02, 18, 19, 22b, 23 and 26 are now closed. Open: 24b (PostgreSQL) and 27 (final owner acceptance).

**Fixed**

- A refused **Make main branch** showed nothing. The page now shows the server's message and disables the button while saving.
- Validation messages in Dari and Pashto printed the English field key (`name`). Branch create and update now use the translated field labels.
- The shared dialog close button and sidebar toggle had English-only screen-reader labels. Both are translated (affects every page).

**Modified files:** `resources/js/pages/platform/tenants/clinics/branches/index.tsx`, `app/Services/Clinics/BranchService.php`, `resources/js/components/ui/dialog.tsx`, `resources/js/components/ui/sidebar.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`, `tests/Feature/BranchTest.php`.

**Test results (disposable SQLite)**

- `BranchTest`: 18 tests, 225 assertions, passed (includes the new field-name test).
- Branch, clinic-access, main-branch, HR translation, department and position suites before the fix: 45 tests, 695 assertions, passed.
- Full backend suite before the fix: 924 tests, 13,247 assertions, all passed. PHPUnit still exits 1 because of 6 warnings in `UserListingTest` (data provider passes 3 arguments, tests accept 2). This is outside Tables 26–47 and was not changed.
- Frontend after the fix: 51 files, 177 component tests passed. TypeScript and the production build with route generation passed.
- Pint reports style findings in `BranchService.php` that the committed version already has; not reformatted.
- The make-main message has no automated test: component tests render static markup only. It was checked in the browser.

**Browser (compiled app, copy of the project with its own SQLite file, Claude's built-in browser, actions scripted through DOM events)**

- English LTR, Dari RTL, Pashto RTL: invalid input, create, duplicate code, edit with locked code, activate, make main, suspend, reactivate; submit and confirm buttons disabled while saving. Missing-configuration activation refusal was seen in English.
- Closing (final, no actions afterwards), search including a literal `%`, empty result, status filter, name and code sorting, pagination.
- 375 px Pashto: no page overflow, table scrolls inside its frame, dialog usable.
- View-only account: list visible, no action controls, create/update/status/main writes HTTP 403. Account with no grant: HTTP 403.
- 22 branch audit events, 0 invalid signatures, integrity `ok`, 0 foreign-key violations.

**Limits to weigh before accepting**

- Country and currency names stay in English on this screen.
- The 403 page is the framework's English default; the Branches route is not in the app's localized access-denied list.
- The fixture clinic offered only English as a branch default language.

### Tables 35 and 37

The prop-collision fix recorded above was re-run: its backend and component tests pass in the runs listed here. Still open: broader editor browser coverage, Departments and Positions sign-off, PostgreSQL, final acceptance.

### Overall position, Tables 26–47

**370 of 618 applicable checkpoints verified (59.9%).** The current full backend run closes 21a for Tables 28, 30, 34 and 38, and the production build closes 22b for the implemented tables.

| Table | Verified | Table | Verified |
| ----- | -------- | ----- | -------- |
| 26    | 21/28    | 37    | 21/28    |
| 27    | 26/28    | 38    | 21/28    |
| 28    | 20/27    | 39    | 21/28    |
| 29    | 26/28    | 40    | 21/28    |
| 30    | 20/27    | 41    | 22/29    |
| 31    | 20/27    | 42    | 21/29    |
| 32    | 21/28    | 43    | 1/28     |
| 33    | 21/28    | 44    | 1/28     |
| 34    | 21/28    | 45    | 1/29     |
| 35    | 21/28    | 46    | 1/29     |
| 36    | 21/28    | 47    | 1/29     |

**Blockers and approvals needed, in order**

1. Table 29 SQLite acceptance. It unlocks Tables 30, 31, 32 (then 33) and part of 40.
2. Tooth Numbering Systems SQLite acceptance, for Table 26 (20 tests, 278 assertions recorded above).
3. A disposable PostgreSQL target. No table in this scope can be finally accepted without it.
4. Tables 43–47: the schemas and rules S1–S8 are already approved in [the services draft](services-pricing-schema-draft.md); they start after Tables 41 and 42 are accepted.

No persistent migration, deployment, commit or applied-migration change was made.

**Final run on the changed code:** full backend suite 925 tests, 13,258 assertions, all passed (PHPUnit exit 1 from the same `UserListingTest` warnings), plus 4 query tests passed.

## Table 29 owner acceptance (7 December 2026)

Owner reply: **"Accept Table 29"**, to the question whether Clinic Branches is accepted for SQLite only. PostgreSQL is deferred, not waived, so checkpoints 24b and 27 stay open (26/28). No persistent migration, deployment or commit is approved by this reply. Tables 30, 31 and 32 are now unblocked for verification, and 33 follows 32.

## Tables 30–33 SQLite verification (7 December 2026)

### Status

| Table                      | Verified      | Still open                            | SQLite acceptance                                                    |
| -------------------------- | ------------- | ------------------------------------- | -------------------------------------------------------------------- |
| 30 branch_translations     | 25/27 (92.6%) | 24b PostgreSQL, 27 final              | Ready for owner                                                      |
| 31 branch_working_hours    | 25/27 (92.6%) | 24b, 27                               | Ready for owner                                                      |
| 32 user_branch_memberships | 26/28 (92.9%) | 24b, 27                               | Ready for owner. Accepting also approves the dated-history lifecycle |
| 33 user_branch_roles       | 25/28 (89.3%) | 02 (needs Table 32 accepted), 24b, 27 | After Table 32                                                       |

Tables 26–47 together: **389 of 618 checkpoints (62.9%).**

### Fixed

- A refused membership **Reactivate** (for example a deactivated account) showed nothing. The page now shows the server's message.
- Validation messages on translations, working hours, memberships and branch roles printed English field keys. They now use the translated form labels.
- Translations, working hours and memberships screens had no way back. Each now has **Back to branches**.

**Modified files:** `SaveBranchTranslationRequest.php`, `SaveBranchWorkingHoursRequest.php`, `SaveBranchMembershipRequest.php`, `BranchRoleController.php`, the branch `translations`, `working-hours` and `memberships` pages, `lang/fa-AF.json`, `lang/ps-AF.json`, new `tests/Feature/BranchFormLabelsTest.php`.

### Browser (compiled app, project copy with its own SQLite file, built-in browser, scripted DOM events)

- English LTR, Dari RTL, Pashto RTL on all four screens.
- 30: required-field refusal, add, edit, remove, saving state; saved Pashto name shows in the branch list and other languages fall back to the original; a disabled language keeps only **Remove** and refuses writes.
- 31: overlap, touching, backwards and missing times refused; two shifts saved and numbered; four-shift limit; empty week saved.
- 32: required and end-before-start refusals, overlap refusal, grant, edit, suspend, reactivate, revoke, regrant after revoke, search, status and period filters, sorting.
- 33: only this clinic's roles offered, assign, remove, search; revoked membership shows history with no controls.
- Closed branch: no management on the four screens; translation, schedule and grant writes refused. Another clinic's branch: HTTP 404. View-only account: reads work, six write requests HTTP 403. No-grant account: HTTP 403.
- 375 px right-to-left: no page overflow on the four screens.
- 48 branch audit events, 0 invalid signatures, integrity `ok`, 0 foreign-key violations.

### Limits

- Overlapping grants made at the same moment were not exercised; that needs the PostgreSQL run.
- The reactivation message and the back links have no automated test (component tests render static markup); both were checked in the browser.
- Save actions on these screens show no success notice; unchanged.

**Final run:** full backend suite 926 tests, 13,271 assertions, all passed (PHPUnit exit 1 from the same 6 `UserListingTest` warnings); 177 component tests, 4 query tests, TypeScript and production build passed. Nothing committed, migrated or deployed.

## Tables 30-33 owner acceptance (7 December 2026)

Owner reply: **"Accept 30–33"**, SQLite scope only. This includes Table 32's dated-history lifecycle with permanent revocation, which closes checkpoint 02 for Table 33 (now 26/28). PostgreSQL is deferred, not waived; 24b and 27 stay open. No persistent migration, deployment or commit is approved. Tables 26-47: 390 of 618 checkpoints (63.1%).

## Tables 34-40 SQLite verification (7 December 2026)

**Status:** verified on SQLite, awaiting owner acceptance. No migration, deployment or commit.

### Defects found and fixed

- Dentist assignments: changing an end date into another assignment's period was refused with no message.
- Dari and Pashto: length, format, type and choice validation messages appeared in English. Added 15 `validation.*` entries to both dictionaries. This was application-wide, so it also affected the already accepted Tables 29-33.
- Validation messages on the Table 34-40 forms (and employee assignments) used internal field names; they now use the form labels in the interface language.
- Assignment pages repeated one refusal twice (under the field and above the table).
- Positions page had no link back to departments.

**Modified files:** `DepartmentController.php`, `DentistController.php`, `DentistAssignmentController.php`, `EmployeeAssignmentController.php`, `HrNameTranslationController.php`, `SaveEmployeeRequest.php`, `SavePositionRequest.php`, the `dentists/assignments`, `employees/assignments` and `departments/positions` pages, `lang/fa-AF.json`, `lang/ps-AF.json`, `tests/frontend/dentists.test.tsx`, new `tests/Feature/HrFormLabelsTest.php`.

### Browser (compiled app, project copy with its own SQLite file, built-in browser, scripted DOM events)

- 34/36: add, rename, case-insensitive duplicate and length refusals, deactivate with active positions refused, deactivate and reactivate, search (departments).
- 35/37: add (right-to-left input), length refusal and search; remove checked on department translations.
- 38: hire, user link, duplicate and malformed number, edit, non-ASCII search, termination with open assignments refused; employee assignments add, overlap, second primary, backwards dates, edit, cancel, cancel blocked by dentist work.
- 39: register, same number in another case refused, registered employee no longer offered, length refusal, non-ASCII search.
- 40: uncovered branch refused, add, change end date, overlap, end, cancel, declined confirmation changes nothing, cross-clinic list.
- Dari and Pashto, 375 px: eight screens right-to-left, no page overflow, no English interface text (names and entered data excluded).
- View-only account: eight screens read without management, user and employee pick lists empty, a write returned HTTP 403. No-grant account: HTTP 403 on clinic and cross-clinic lists.
- Signed `clinic.%` audit events verified with 0 invalid signatures; SQLite integrity `ok`, 0 foreign-key violations.

### Owner decisions included in acceptance

- 38: authorized readers see employee names across all clinics; the user-account pick list is sent only to managers.
- 39: viewers see registration numbers and license dates; a registration number is unique per country across all clinics.
- 39/40: retain the current license rules and active/ended/cancelled history. License Types (P01.07) has no recorded owner acceptance and remains a dependency.

### Limits

- Unicode case-insensitive uniqueness and search, overlap concurrency and date rules on PostgreSQL are not verified.
- The new Dari and Pashto validation wording has not had a native-speaker review.

**Progress:** 34-40 now 25/28 each (open 02, 24b, 27). Tables 26-47: 418 of 618 checkpoints (67.6%).

**Final run:** full backend suite 927 tests, 13,327 assertions, all passed; 178 component tests, 4 query tests, TypeScript and production build passed.

## Tables 34-40 owner acceptance (7 December 2026)

Owner reply: **"Accept 34–40"**, SQLite scope only, including the audience, registration-uniqueness, license and history decisions recorded above. Checkpoint 02 closes for 34-38 and 40 (26/28 each). Table 39 stays 25/28: License Types (P01.07) has no recorded acceptance. PostgreSQL is deferred, not waived; 24b and 27 stay open. No persistent migration, deployment or commit is approved. Tables 26-47: 424 of 618 checkpoints (68.6%).

## Table 49 - Step 10 continuation (7 December 2026)

- **Dependency gate cleared for SQLite development.** The owner accepted Clinic Branches in the Table 29 record above and accepted Locales in [the retained-scope SQLite decision](currencies-locales-sqlite-acceptance-2026-12-07.md). Clinics, Users and Genders keep their recorded acceptance. The Patients migrations and seed remain undeployed. PostgreSQL compatibility and deployment are separate gates.
- **Transactional service checkpoint.** Added `app/Services/Patients/PatientService.php` with registration through the existing per-clinic allocator, demographic updates, and named deactivate/reactivate/mark-deceased actions. Each write rechecks effective branch permissions, scopes record lookup to the clinic and registration branch, and signs the event and safe details in the same transaction. The audit uses authenticated actor/branch IDs, changed field names, and approved lifecycle values. It omits demographic values. No lifecycle action exists for merged, deletion or restoration.
- **Permission definitions and verification.** Added view, sensitive view, create and update definitions in `app/Models/Permission.php` and `config/permissions.php`; no persistent grants were made. `tests/Feature/PatientServiceTest.php` passed 3 tests and 68 assertions on verified in-memory SQLite (exit 0), covering real branch grants, cross-clinic denial, lifecycle, all audit signatures, no-op update behavior, and rollback of patient and counter after audit failure.
- **Progress.** Seven of 46 checkpoints remain accepted (15.2%). Step 10 has implementation and passing evidence, bringing the evidence-backed count to eight of 46 (17.4%) pending owner confirmation of this new checkpoint. HTTP, explicit patient projections, duplicate warnings, registry UI, localization, interactive browser verification, and PostgreSQL are still open.

## Tables 41-42 SQLite verification (7 December 2026)

**Status:** verified on SQLite, awaiting owner acceptance. No migration, deployment or commit.

### Correction to the 6 December inspection

The inspection recorded an inline translation dialog and translated category names for Table 42. The page had neither: only the server side existed, so checkpoints 15 and 16 were not actually met until this pass.

### Defects found and fixed

- Changing a service category always failed ("The code field must be missing"): the page sent the locked code back with every update.
- No way to add, change or remove category translations on screen. Added `components/service-categories/category-translation-dialog.tsx`.
- The list did not show translated category or parent names.
- Validation messages used internal field names.

**Modified files:** `ServiceCategoryController.php`, `SaveServiceCategoryTranslationRequest.php`, the service categories page, the new dialog component, `tests/Feature/ServiceCategoryTest.php`, `tests/frontend/service-categories.test.tsx`.

### Browser (compiled app, disposable SQLite copy, built-in browser, scripted DOM events)

- 41: create with parent, duplicate code in another case, length refusals, parent cycle refused, change, deactivate, reactivate, inactive parent not offered, search.
- 42: add, length refusal, edit prefill, remove, close with Escape, search by translated name, translated name under the original.
- Dari and Pashto right-to-left; 375 px page and dialog without overflow.
- View-only account: list only, no translation data or languages sent, five writes HTTP 403. Translator without category management: translations only, category change HTTP 403. No-grant account: HTTP 403.
- 11 `service_category.%` audit events, 0 invalid signatures; integrity `ok`, 0 foreign-key violations.

### Limits

- The failed-change defect has no automated regression test (component tests render static markup); checked in the browser.
- PostgreSQL triggers and concurrent re-parenting not verified.

**Run:** full backend suite 928 tests, 13,336 assertions, all passed; 179 component tests, 4 query tests, TypeScript and production build passed.

**Concurrent edits:** patient files (permissions, patient service, controller, routes, pages) were being changed by something outside this session from 09:48 on 7 December. One suite run failed mid-edit; the rerun passed. The component, type and build results predate the patient page edits.

**Progress:** 41 now 26/29, 42 25/29. Tables 26-47: 432 of 618 checkpoints (69.9%).

## Tables 41-42 owner acceptance (7 December 2026)

Owner reply: **"Accept 41–42"**, SQLite scope only. Checkpoint 02 closes (41: 27/29, 42: 26/29). PostgreSQL is deferred, not waived. No persistent migration, deployment or commit is approved. Tables 26-47: 434 of 618 checkpoints (70.2%).

## Tables 26 and 28 SQLite verification (7 December 2026)

**Status:** verified on SQLite, awaiting owner acceptance. No migration, deployment or commit.

**Defect fixed:** in Dari and Pashto, clinic translation and clinic settings messages named fields in English, and the number-range message was wholly English. Added field labels to both requests, `validation.between.numeric` to both dictionaries, and `tests/Feature/ClinicFormLabelsTest.php`.

**Browser** (disposable SQLite copy taken before the patient edits; scripted DOM events):

- 26: list, range and required refusals, save with message, values persisted, patient safeguards locked, view-only read, writes HTTP 403, no-grant HTTP 403, Pashto 375 px without overflow.
- 28: add with multi-line description, required and length refusals, edit prefill, remove, translated name in the Dari list, Pashto dialog at 375 px, view-only account gets no translation rows or languages and writes HTTP 403.
- Signed `clinic.%` audit events 0 invalid; integrity `ok`, 0 foreign-key violations.

The corrected messages were checked by the automated test, not again in the browser.

**Run:** full backend suite 932 tests, 13,420 assertions, all passed (includes patient tests added outside this session).

**Open decisions:** 28 has no database guard against changing a translation's clinic or language, unlike branch and HR translations. 26 still depends on Tooth Numbering Systems acceptance.

**Progress:** 26 now 25/28, 28 24/27. Tables 26-47: 442 of 618 checkpoints (71.5%).

## Tables 26 and 28 owner acceptance and translation guard (7 December 2026)

Owner reply: **"Accept, add guard"**, SQLite scope.

- Added forward migration `2026_12_07_000000_guard_clinic_translation_identity.php` (SQLite and PostgreSQL): a clinic translation can no longer move to another clinic or language. Added the matching test to `ClinicTranslationTest`.
- Verified on throwaway databases: migrate, roll back, migrate again; trigger present; integrity `ok`. The PostgreSQL form has not run.
- Full backend suite: 933 tests, 13,424 assertions, all passed.
- **Not applied to the development database.** Table 28 checkpoint 25 reopens until the owner approves applying it after a verified backup.
- Table 26: checkpoint 02 stays open; Tooth Numbering Systems acceptance was not given.
- PostgreSQL deferred, not waived. No deployment or commit approved.

**Progress:** 26 25/28, 28 24/27. Tables 26-47: 442 of 618 checkpoints (71.5%).

## Table 43 services SQLite verification (7 December 2026)

**Status:** built and verified on SQLite, awaiting owner acceptance. No persistent migration, permission sync, deployment or commit.

**Built to the approved schema (S1-S8):** migration `2026_12_07_010000_create_services_table.php` (code unique ignoring case, duration empty or 1-1440, id and code fixed, no delete, SQLite and PostgreSQL guards), model and factory, `Services` service with signed `service.*` audit, controller and `routes/services.php`, permissions `platform.services.view` and `platform.services.manage`, page, navigation entry, Dari and Pashto text. A new or changed category must be active; a service already under a deactivated category stays editable. No starter data and no export.

**Modified existing files:** `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `HandleInertiaRequests.php`, `bootstrap/app.php`, `global.d.ts`, `app-sidebar.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`.

**Run:** full backend suite 938 tests, 13,532 assertions, all passed (`ServiceTest` 5 tests, 104 assertions); 182 component tests, 4 query tests, TypeScript and production build passed. Migrate, roll back and migrate again passed on a throwaway database. Pint passes on the new files; `AppServiceProvider.php` and `bootstrap/app.php` report the same style findings as the committed versions.

**Browser** (compiled app, disposable SQLite copy, built-in browser, scripted DOM events):

- Add with and without duration, duplicate code in another case, duration over the limit and fractional refused, code locked on change, change, deactivate, reactivate, inactive category not offered, search, category and status filters, sort, empty list.
- Dari and Pashto right-to-left with translated messages; 375 px without overflow.
- View-only account: list only, create and status change HTTP 403. No-grant account: HTTP 403, no navigation entry.
- 5 `service.%` audit events, 0 invalid signatures; integrity `ok`, 0 foreign-key violations.

**Limits:** PostgreSQL guards have not run. Category names in the drop-downs are the original names, as on the category page; the list shows the translated name too.

**Development database:** checked read-only; it has neither the `services` table nor the two permissions.

**Progress:** 43 now 25/28 (open: 24b PostgreSQL, 25 deployment, 27 final acceptance). Tables 26-47: 466 of 618 checkpoints (75.4%). Remaining: 44-47, plus the open items recorded for 26-42.

## Table 43 owner acceptance (7 December 2026)

Owner reply: **"Accept 43"**, SQLite scope only. PostgreSQL is deferred, not waived; 24b, 25 and 27 stay open. No persistent migration, permission sync, deployment or commit is approved. Next: Table 44.

**Progress:** 43 25/28. Tables 26-47: 466 of 618 checkpoints (75.4%).

## Table 44 service_translations SQLite verification (7 December 2026)

**Status:** built and verified on SQLite, awaiting owner acceptance. No persistent migration, permission sync, deployment or commit.

**Built to the approved schema:** migration `2026_12_07_020000_create_service_translations_table.php` (one row per service and language, name up to 180, optional description up to 4000, a row never moves, SQLite and PostgreSQL guards), model and factory, `ServiceTranslations` service with signed `service.translation_*` audit, request with translated field names, controller and routes, permission `platform.service_translations.manage` (separate from service management, needs view as well), and on the Services screen a translations dialog that reuses the shared translation editor, translated names in the list and search by translated name.

**Modified existing files:** `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `routes/services.php`, `Service.php`, `Services.php`, `ServiceController.php`, the services page, `tests/frontend/services.test.tsx`. New test: `tests/Feature/ServiceTranslationTest.php`.

**Run:** full backend suite 943 tests, 13,623 assertions, all passed (`ServiceTranslationTest` 5 tests, 89 assertions); 183 component tests, 4 query tests, TypeScript and production build passed; Pint passed on the new and changed catalog files. Migrate, roll back and migrate again passed on a throwaway database.

**Browser** (compiled app, disposable SQLite copy, built-in browser, scripted DOM events):

- Add with a multi-line description, required and length refusals, edit prefill, clear the description, remove with confirmation and cancel, close with Escape, search by translated name, translated name under the original.
- Dari and Pashto right-to-left; 375 px dialog without overflow.
- View-only account: no translation button, both writes HTTP 403. Translator with view: translations only, status change HTTP 403.
- 4 translation audit events, 0 invalid signatures; integrity `ok`, 0 foreign-key violations.

**Limits:** PostgreSQL guards have not run. A disabled language was checked by the automated test, not in the browser.

**Development database:** checked read-only; it has neither table 43 or 44 nor the new permission.

**Progress:** 44 now 25/28 (open: 24b PostgreSQL, 25 deployment, 27 final acceptance). Tables 26-47: 490 of 618 checkpoints (79.3%). Remaining: 45-47, plus the open items recorded for 26-43.

## Table 44 owner acceptance (7 December 2026)

Owner reply: **"Accept 44"**, SQLite scope only. PostgreSQL is deferred, not waived; 24b, 25 and 27 stay open. No persistent migration, permission sync, deployment or commit is approved. Next: Table 45.

**Progress:** 44 25/28. Tables 26-47: 490 of 618 checkpoints (79.3%).

## Table 45 clinic_services SQLite verification (7 December 2026)

**Status:** built and verified on SQLite, awaiting owner acceptance. No persistent migration, permission sync, deployment or commit.

**Built to the approved schema (S3, S6):** migration `2026_12_07_030000_create_clinic_services_table.php` (code unique within the clinic ignoring case, `UNIQUE (clinic_id, id)`, clinic and code fixed, no delete, duration empty or 1-1440, SQLite and PostgreSQL guards), model and factory, `ClinicServices` service with signed `clinic.service_*` audit, controller, routes in `routes/clinics.php`, permissions `platform.clinic_services.view` and `.manage`, a page for one clinic and for all clinics, navigation entry, Dari and Pashto text. Platform accounts only; a closed clinic is read-only. An empty duration shows the catalog duration. No starter data and no export.

**Choices the draft did not state (confirm at acceptance):** the link to the catalog service may be changed or cleared later (a new choice must be active); one clinic may link the same catalog service to more than one of its services.

**Modified existing files:** `routes/clinics.php` (new routes; Pint also re-sorted its import lines), `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `HandleInertiaRequests.php`, `bootstrap/app.php`, `global.d.ts`, `app-sidebar.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`.

**Run:** full backend suite 948 tests, 13,763 assertions, all passed (`ClinicServiceCatalogTest` 5 tests, 135 assertions); 186 component tests, 4 query tests, TypeScript and production build passed. Migrate, roll back and migrate again passed on a throwaway database.

**Browser** (compiled app, disposable SQLite copy, built-in browser, scripted DOM events):

- All-clinics list and opening a clinic, add linked and own services, duplicate code in another case, duration over the limit, code locked on change, change, deactivate, reactivate, retired catalog service not offered, search, empty list.
- Dari and Pashto right-to-left with translated messages and the catalog service's Dari name; 375 px without overflow.
- View-only account: list only, three writes HTTP 403. No-grant account: both pages HTTP 403, no navigation entry.
- 5 `clinic.service_%` audit events, 0 invalid signatures; integrity `ok`, 0 foreign-key violations.

**Limits:** PostgreSQL guards have not run. The closed clinic and cross-clinic refusals were checked by the automated test, not in the browser.

**Development database:** checked read-only; it has neither the table nor the two permissions.

**Progress:** 45 now 26/29 (open: 24b PostgreSQL, 25 deployment, 27 final acceptance). Tables 26-47: 515 of 618 checkpoints (83.3%). Remaining: 46-47, plus the open items recorded for 26-44.

## Table 45 owner acceptance (7 December 2026)

Owner reply: **"Accept 45"**, SQLite scope only, including the two recorded choices (the catalog link may change, and may repeat within a clinic). PostgreSQL is deferred, not waived; 24b, 25 and 27 stay open. No persistent migration, permission sync, deployment or commit is approved. Next: Table 46.

**Progress:** 45 26/29. Tables 26-47: 515 of 618 checkpoints (83.3%).

## Table 46 clinic_service_translations SQLite verification (7 December 2026)

**Status:** built and verified on SQLite, awaiting owner acceptance. No persistent migration, permission sync, deployment or commit.

**Built to the approved schema:** migration `2026_12_07_040000_create_clinic_service_translations_table.php` (one row per clinic service and language, composite key to the service's clinic, name up to 180, description up to 4000, a row never moves, SQLite and PostgreSQL guards), model and factory, `ClinicServiceTranslations` service with signed `clinic.service_translation_*` audit, controller and routes, permission `platform.clinic_service_translations.manage` (separate, needs view as well), translations dialog on the clinic page, translated names in the lists and search by translated name. A closed clinic is read-only.

**Choice the draft did not state (confirm at acceptance):** a translation can be written only in a language enabled for the clinic, as for department and position translations. An already stored one in a disabled language can only be removed.

**Reuse:** the request is the catalog one (`SaveServiceTranslationRequest`); the dialog moved to `components/service-translations-dialog.tsx` and the Table 44 page now uses it too (re-checked in the browser).

**Modified existing files:** `routes/clinics.php`, `ClinicService.php`, `ClinicServices.php`, `ClinicServiceController.php`, both services pages, `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `tests/frontend/clinic-services.test.tsx`. New test: `tests/Feature/ClinicServiceTranslationTest.php`.

**Run:** full backend suite 952 tests, 13,840 assertions, all passed (`ClinicServiceTranslationTest` 4 tests); 187 component tests, 4 query tests, TypeScript and production build passed. Migrate, roll back and migrate again passed on a throwaway database.

**Browser** (compiled app, disposable SQLite copy, built-in browser, scripted DOM events):

- Add with multi-line description, required and length refusals, edit prefill, close with Escape, search by translated name, remove with confirmation.
- Dari and Pashto right-to-left; 375 px dialog without overflow.
- View-only account: no translation button, writes HTTP 403. Translator with view: translations only, status change HTTP 403; a language disabled for the clinic is not offered and a direct write stored nothing.
- 2 translation audit events, 0 invalid signatures; integrity `ok`, 0 foreign-key violations.

**Limits:** PostgreSQL guards have not run.

**Development database:** checked read-only; it has neither the table nor the permissions.

**Progress:** 46 now 26/29 (open: 24b PostgreSQL, 25 deployment, 27 final acceptance). Tables 26-47: 540 of 618 checkpoints (87.4%). Remaining: 47, plus the open items recorded for 26-45.

## Table 46 owner acceptance (7 December 2026)

Owner reply: **"Accept 46"**, SQLite scope only, including the recorded choice (translations only in languages enabled for the clinic). PostgreSQL is deferred, not waived; 24b, 25 and 27 stay open. No persistent migration, permission sync, deployment or commit is approved. Next: Table 47.

**Progress:** 46 26/29. Tables 26-47: 540 of 618 checkpoints (87.4%).

## Table 47 clinic_service_prices SQLite verification (7 December 2026)

**Status:** built and verified on SQLite, awaiting owner acceptance. No persistent migration, permission sync, deployment or commit.

**Built to the approved schema (S3-S6):** migration `2026_12_07_050000_create_clinic_service_prices_table.php` (composite key to the clinic's service, price 0 or more in NUMERIC(18,4), no overlapping active periods per service and currency, identity fixed, a started price only receives its first end date and cannot be deleted, SQLite and PostgreSQL guards), model and factory, `ClinicServicePrices` service with signed `clinic.service_price_*` audit, request, controller and routes, permissions `platform.clinic_service_prices.view` and `.manage`, prices page with currency and period filters, sorting and paging, a "Prices" link on each clinic service, Dari and Pashto text. Dates are UTC and the end date is not included. No starter data and no export.

**Choices the draft did not state (confirm at acceptance):**

- An inactive clinic service takes no new, changed or reactivated price; its prices can still be ended, deactivated or removed.
- A price whose start date has arrived stays frozen even when it is inactive.
- A closed clinic is read-only.
- The number of decimals allowed by the currency is enforced by the application only, as for subscription prices.
- Any active currency can be used.
- Seeing prices also needs the clinic services view permission, and the page is reached by the "Prices" link (no sidebar entry).

**Modified existing files:** `routes/clinics.php`, `ClinicServiceController.php`, the clinic services page, `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `bootstrap/app.php`, `lang/fa-AF.json`, `lang/ps-AF.json`. New tests: `tests/Feature/ClinicServicePriceTest.php`, `tests/frontend/clinic-service-prices.test.tsx`.

**Run:** full backend suite 958 tests, 13,991 assertions, all passed (6 of them `ClinicServicePriceTest`). The runner exits with code 1 because of three PHPUnit warnings in `UserListingTest` (a data set passes more arguments than the method takes), outside Tables 26-47 and left unchanged. A first run failed while a build was rewriting `public/build` (missing font file); the rerun passed; 190 component tests, 4 query tests, TypeScript and production build passed. Migrate, roll back and migrate again passed on a throwaway database.

**Browser** (compiled app, disposable SQLite copy, built-in browser, scripted DOM events):

- Open from the clinic page, add with and without an end date, edit, deactivate, reactivate, declined and confirmed removal, end a started price.
- Refused: too many decimals, past start, past end date, overlapping period. A started price offers only "End price".
- Dari and Pashto right-to-left with translated field messages; Pashto at 375 px without overflow. One doubled word in a Pashto message was found, fixed in the "Unit price" label and re-checked.
- View-only account: list only, five writes HTTP 403. No-grant account: HTTP 403.
- 7 price audit events, 0 invalid signatures; integrity `ok`, 0 foreign-key violations.

**Limits:** PostgreSQL guards have not run. The closed clinic, inactive service and cross-clinic refusals were checked by the automated test, not in the browser.

**Development database:** checked read-only; it has neither the table nor the two permissions.

**Progress:** 47 now 26/29 (open: 24b PostgreSQL, 25 deployment, 27 final acceptance). Tables 26-47: 565 of 618 checkpoints (91.4%). All Tables 26-47 are now built; the open items recorded for each remain.

## Table 47 owner acceptance (7 December 2026)

Owner reply: **"Accept 47"**, SQLite scope only, including the recorded choices (inactive clinic service, frozen started price, closed clinic read-only, currency decimals enforced by the application, any active currency, view needs clinic services view, "Prices" link). PostgreSQL is deferred, not waived; 24b, 25 and 27 stay open. No persistent migration, permission sync, deployment or commit is approved.

**Progress:** 47 26/29. Tables 26-47: 565 of 618 checkpoints (91.4%). All tables in scope are built. Open: approved disposable PostgreSQL run (24b), local deployment with a verified backup (25), final owner acceptance (27), and the earlier pending acceptances recorded above.

## Local deployment of Tables 28 and 43-47 (7 December 2026)

Owner reply: **"Back up and apply"**. Applied to the development SQLite database.

- **Backup:** `database/backups/database-before-services-20261207-105559.sqlite`, matched the live database table for table; integrity `ok`, 0 foreign-key violations, 87 tables, 96 migration entries. SHA-256 `382f64d32450c6d1b38beddbea9627a3b6f591c46e9f58c70b6440ad0af8b933`.
- **Rehearsal:** same steps on a throwaway copy of the backup first, with the same result.
- **Applied:** the six `2026_12_07_000000`-`050000` migrations and the eight `platform.*service*` permission definitions. No role grants and no starter data.
- **Deliberately left pending (outside this approval):** the two `2026_12_06` patient migrations and the four `clinic.patients.*` permissions. The sync ran through `PermissionCatalog` with the patient definitions filtered out; a plain `permissions:sync --apply` would add them.
- **After:** integrity `ok`, 0 foreign-key violations, 92 tables, 102 migration entries, no existing business row removed or altered (only SQLite ID counters moved). 8 signed `permission.catalog_synced` events, 0 invalid signatures. Running app answers (login 200, services page redirects when signed out).
- **Limit:** the new screens were not clicked through signed in on this database.

**Progress:** checkpoint 25 closes for 28 and 43-47. Tables 26-47: 571 of 618 checkpoints (92.4%).

## Soft delete for removable records (7 December 2026)

Owner reply: **"Removable records only"**. Built and verified on SQLite. **Not yet applied to the development database, which the changed code now requires.** No commit.

**Behaviour:** removing a translation, a clinic or branch contact, an unstarted price (subscription plan or clinic service) or a custom permission now sets `deleted_at`. Removed rows are hidden from lists, search, translated names and copies. Saving the same translation again, or creating a custom permission with the same code, brings the row back. A removed contact value or price period does not block a new one. Audit events are unchanged. Access links (user roles, role permissions, branch roles, country languages), sessions, passkeys and audit logs are not soft-deleted. No restore screen.

**Database:** migration `2026_12_08_000000_add_soft_delete_to_removable_records.php`: `deleted_at` on 24 tables; contact uniqueness and primary indexes ignore removed rows (the two contact tables are copied on SQLite, keeping ids and the id counter); price overlap ignores removed prices and a started price cannot be removed; a permission can be marked removed only where it could be deleted and gains no new role links. Rollback refuses while removed rows exist.

**Code:** `app/Models/Scopes/HidesRemoved.php` (translation models), `SoftDeletes` on contact, price and permission models, and the translation services and queries that read tables directly.

**Run:** full backend suite 963 tests, 14,019 assertions, all passed (new `SoftDeleteTest` 5 tests); existing tests that expected erased rows or the old column lists were updated. Rehearsal on a copy of the development database: integrity `ok`, 0 foreign-key violations, no business row lost or altered; rollback and reapply passed.

**Limits:** PostgreSQL statements have not run. No frontend files changed and no browser run was made. Patient tables are untouched.

## Soft delete local deployment (7 December 2026)

Owner reply: **"Back up and apply"**. Backup `database/backups/database-before-soft-delete-20261207-112255.sqlite` matched the live database table for table (SHA-256 `248ffe7f7b26c2b5e091ac38914b064f5c48fb61532d0ffd9af6ee54ceb12b9b`). Applied only `2026_12_08_000000_add_soft_delete_to_removable_records`. After: integrity `ok`, 0 foreign-key violations, 103 migration entries, no business row lost or altered. Against a copy of the migrated database 40 platform screens loaded for the owner with no server error. The two `2026_12_06` patient migrations stay pending. Signed-in remove and restore actions were not clicked through on this database.

### Table 49 - Step 10 accepted and HTTP verification opened (7 December 2026)

- Owner explicitly accepted Step 10 on disposable SQLite based on 3 tests and 68 assertions. Eight of the 46 detailed checkpoints are now verified and accepted (17.4%). The prior seven approvals and 18-column contract remain in force.
- Reviewed the interrupted controller, routes, registry, profile and editor. Found missing dictionary keys, SQLite name matching that used SQLite's ASCII-only lowercasing, and a duplicate lookup that could fail after a successful registration. These are being addressed within the existing workflow. The pre-change isolated regression passed 19 tests and 459 assertions. TypeScript passed. No persistent deployment or PostgreSQL verification occurred.

#### Table 49 - HTTP, regression and localization checkpoints (7 December 2026)

| Checkpoint                                    | Evidence                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   | Remaining                                                            |
| --------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| Branch authorization and explicit projections | Existing effective branch-membership grants protect all reads and writes; mutation service rechecks permissions. Same-clinic wrong-branch and cross-clinic tests pass. Registry-only readers receive no names or birth details, cannot search by name and receive 403 on mutation routes. The allowed profile uses explicit field projection and serialized date casts.                                                                                                                                                    | PostgreSQL parity and owner review.                                  |
| Write, lifecycle, duplicate and audit         | Staff can register, view, edit, deactivate, reactivate and mark deceased. Deceased is terminal and no merge/delete/restore route exists. Normalized name-only matching warns after creation in the same registration branch and only with sensitive-read permission. The warning check now runs in the registration transaction and reveals no candidate data. A valid duplicate is retained as a separate record. Signed events and details verify; feature tests cover audit failure rolling back the record and number. | PostgreSQL transaction, concurrency and collation verification.      |
| Protected listing and React workflow          | Added the clinic sidebar entry and permission-filtered branch selection. Fixed SQLite NFC/casefold/whitespace name matching; literal wildcard escaping, filters, bounded pagination and stable ordering are covered by HTTP tests. Sensitive page history is encrypted, HTTP caching disabled, and invalid patient forms do not flash submitted input into session.                                                                                                                                                        | PostgreSQL normalized search and indexes.                            |
| Automated and build evidence                  | 26 Laravel tests and 682 assertions (exit 0) across service/HTTP, schema, validation, allocator/concurrency and Genders. 8 frontend component/sidebar tests, TypeScript and production build with Wayfinder passed. Build emitted the existing optional font fallback warning. PHP lint passed on changed patient entry points.                                                                                                                                                                                            | Final release verification on approved PostgreSQL.                   |
| Authenticated browser                         | Compiled Edge workflow passed English LTR, Dari RTL and Pashto RTL registration, edit, profile and lifecycle transitions; empty search, translated duplicate warning, registry-only redaction, cross-clinic and missing-grant denial, and a 390 px Pashto profile. Fixture integrity was OK with zero FK violations; all 16 events and 44 detail signatures verified.                                                                                                                                                      | Supplemental browser loading/paging/validation evidence in progress. |

**Modified files for this continuation:** `app/Services/Patients/PatientService.php`, `app/Http/Controllers/Clinic/PatientController.php`, `app/Http/Requests/Patients/PatientWriteRequest.php`, `routes/patients.php`, `resources/js/components/app-sidebar.tsx`, `resources/js/pages/clinic/patients/{branches,editor,index,show}.tsx`, `resources/js/pages/clinic/patients/patient-fields.ts`, `lang/{fa-AF,ps-AF}.json`, `tests/Feature/PatientServiceTest.php`, and `tests/frontend/patients.test.tsx`. Existing permission definitions and exception wiring were inspected and reused.

- **Supplemental browser checkpoint passed.** A second 390 px Edge run exercised the loading indicator during a delayed request, active-status filtering, ascending patient-number sorting, page 2 of 21 results, and a server-side birth-date precision error in the editor. No workspace database was used.
- **Completion.** The Table 49 micro-checklist has 18 of 22 applicable items verified (81.8%). Verified items are 01-04, 06-11, 13-18, 20 and 22. Item 05 has SQLite integrity and migration evidence; PostgreSQL remains open. Item 12 has SQLite search evidence; PostgreSQL normalized trigram search and plans remain open. Item 23 has SQLite browser evidence; PostgreSQL acceptance tests remain open. Item 24 is open for final owner acceptance. Item 19 (delete/restore) and item 21 (exports) are excluded by the retained scope. The separate detailed tracker still records eight of 46 checkpoints explicitly owner-accepted (17.4%); this is an approval count, distinct from the verification count.
- **Mandatory gate.** Obtain approval for the exact PostgreSQL trigram design, an isolated PostgreSQL database, and the migration-chain compatibility plan. The earlier permission-catalog migration rejects PostgreSQL at `database/migrations/2026_12_02_071335_protect_permission_catalog_integrity.php:157`, so later patient migrations cannot validate a full PostgreSQL chain on their own. No SQLite result is recorded as PostgreSQL parity. Request final Table 49 acceptance only after PostgreSQL migration, allocator concurrency, signed audit rollback, normalized name search and indexes pass.
- Both patient migrations remain pending on the persistent database. No schema changes, persistent deployment, commit, permission grants or Table 50 work occurred.

- **Final SQLite regression rerun.** Also added the patient registry landing path to the localized 403 handler in `bootstrap/app.php`. The final patient/Genders test run passed 26 tests and 694 assertions (exit 0), including an unassigned clinic account receiving the Pashto RTL denial page. This supersedes the 682-assertion run above. A read-only check of the persistent SQLite file found neither patient table.

## Table 49 - SQLite-only final acceptance report (7 December 2026)

**Owner scope decision.** SQLite is the acceptance database for Table 49. PostgreSQL provisioning, migration compatibility, allocator concurrency/parity runs on PostgreSQL, normalized PostgreSQL search plans, and the pg_trgm extension and indexes are **NOT APPLICABLE - APPROVED**. This supersedes the earlier PostgreSQL gate for Table 49. No migrations or application code were changed in this acceptance pass.

| Previously open item  | SQLite acceptance evidence                                                                                                                                                                                                                                                                                                                                                                                                                         | Status         |
| --------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------- |
| 05 Database integrity | Fresh index metadata and query plans verified the clinic/registration-branch index and the clinic-unique patient-number lookup. Also verified status, locale, creator and updater indexes, SQLite integrity OK and zero FK violations. Reused the restrictive FK, composite branch ownership, immutable identity, lifecycle, retention and sequence regression evidence.                                                                           | Verified       |
| 12 Search             | Fresh HTTP test verifies composed/decomposed Unicode, case folding, whitespace normalization and literal percent, underscore and escape-character matching. Existing tests verify name search only for authorized readers, clinic/branch scoping, sort/filter/page stability and patient-number lookup. Substring name matching evaluates normalized values within the authorized branch; its name expression is not indexed.                      | Verified       |
| 23 Acceptance tests   | Reused passing authenticated English LTR, Dari RTL and Pashto RTL browser workflows and the 390 px validation/loading/paging verification. Existing scenarios cover registration, profile, edit, lifecycle, advisory-only duplicates, scoped denial and redaction. The browser fixture verified 16 audit events, 44 signed details and no FK violations; service tests verify audit failure rolls back both the patient row and number allocation. | Verified       |
| 24 Close              | All applicable technical requirements have evidence. This report is submitted to the owner for final SQLite acceptance.                                                                                                                                                                                                                                                                                                                            | Awaiting owner |

**New verification:** Two focused tests passed with 69 assertions and exit code 0 on verified in-memory SQLite. Only `tests/Feature/PatientSchemaTest.php` and `tests/Feature/PatientServiceTest.php` were extended for the remaining evidence. The existing 26 Laravel tests / 694 assertions, 8 React tests, TypeScript and production build results, and authenticated browser results were reused. No repeated whole-suite runs were needed because application code did not change.

**Progress:** 21/22 applicable micro-checkpoints verified (95.5%). All 21 technical checkpoints have evidence. Checkpoint 24 is the one remaining acceptance action. Checkpoint 19 (delete/restore) and checkpoint 21 (exports) remain outside the approved scope. PostgreSQL-specific subchecks were removed from items 05, 12 and 23 without dropping those SQLite checks from the denominator. This readiness calculation does not mark any new owner acceptance.

**Stop point:** Await written final SQLite acceptance for Table 49. The 18-column schema, clinic-scoped immutable patient numbering, retained records and status transitions are preserved. No persistent migration, data write, commit, push or Table 50 work occurred.

### Table 49 - Final owner acceptance (7 December 2026)

**Status: COMPLETE — OWNER ACCEPTED.** The owner explicitly accepted the Table 49 Patients implementation on disposable SQLite based on the verification evidence in the preceding report. Checkpoint 24 (Close) is accepted.

| Measure                                      | Result                    |
| -------------------------------------------- | ------------------------- |
| Verified and accepted applicable checkpoints | 22/22                     |
| Remaining applicable checkpoints             | 0                         |
| Completion                                   | 100%                      |
| Acceptance database                          | Disposable SQLite         |
| PostgreSQL and pg_trgm                       | NOT APPLICABLE — APPROVED |

Acceptance covers the approved schema and constraints, registration and the retained lifecycle, listing and search controls, clinic and branch isolation, advisory duplicate detection, sensitive-field protection, signed audit events, transactional rollback, and English, Dari and Pashto browser verification in LTR and RTL. The existing verification evidence was accepted without rerunning tests.

This sign-off closes Table 49 development. Persistent migration and deployment require separate explicit approval. The approved schema, patient records and security controls were unchanged in this documentation update. Table 50 remains unopened pending explicit instruction.

## Table 050 - patient_branch_access - Step 01 inspection (7 December 2026)

**Status:** Step 01 verified, Step 02 awaiting written owner approval. No Table 050 implementation was found in the current source or SQLite schema. The reported partial implementation consists of reusable branch authorization, the accepted Table 49 workflow, and the shared signed-audit infrastructure. Legacy code provides a reference implementation. All proposals below are pending. Database acceptance for this table is disposable SQLite only.

### Existing implementation

| Component                    | Existing implementation                                                                                                                                                                                                                        | Evidence                                                                                                                                                            | Status  |
| ---------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------- |
| Migration and live table     | No Table 050 migration or table. No Table 050 ledger entry found through source/schema search.                                                                                                                                                 | `database/migrations/`; read-only `database/database.sqlite`; fresh in-memory ordinary migration replay                                                             | MISSING |
| Model, factory, seeder       | No grant model, relationships, grant factory or seed. Patients fixtures create patient records under Table 49.                                                                                                                                 | `app/Models/Patient.php`, `database/factories/PatientFactory.php`, `database/seeders/SyntheticPatientSeeder.php`                                                    | MISSING |
| Validation                   | No grant/revoke/restore request. Patient demographics validation is separate.                                                                                                                                                                  | `app/Http/Requests/Patients/`                                                                                                                                       | MISSING |
| Services and query           | Membership service evaluates effective branch privileges. The patient service and controller restrict access to the registration branch. No patient-grant evaluator, grant mutation service, expiry processor or grant list query.             | `app/Services/Access/BranchMembershipAccess.php:24,53`, `app/Services/Patients/PatientService.php:138-152`, `app/Http/Controllers/Clinic/PatientController.php:196` | PARTIAL |
| Policy and permissions       | Authentication, route tenant/branch match, account eligibility and operation-specific branch grants exist for Table 49. No Table 050 permissions or policy. No independent patient-specific grant or clinician credential rule in these paths. | `app/Http/Middleware/EnsureBranchPermission.php:22`, `routes/patients.php:12-31`, `app/Models/Permission.php:175`, `config/permissions.php`                         | PARTIAL |
| Audit and transactions       | Shared signed event/detail recording and verification, and Table 49 transaction tests. No grant action audit or atomic grant/audit workflow.                                                                                                   | `app/Services/Audit/AuditTrail.php:14,59,72,91`, `tests/Feature/PatientServiceTest.php:43,120`                                                                      | PARTIAL |
| Controllers and routes       | Existing registry/profile/write routes are Table 49. No Table 050 endpoints.                                                                                                                                                                   | `routes/patients.php`, `app/Http/Controllers/Clinic/PatientController.php`                                                                                          | MISSING |
| React, sidebar, translations | No Table 050 management UI, sidebar entry, or dedicated English/Dari/Pashto strings. The existing Patients sidebar and pages are Table 49.                                                                                                     | `resources/js/pages/clinic/patients/`, `resources/js/components/app-sidebar.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`                                              | MISSING |
| Tests                        | No current Table 050 tests. Three targeted Table 49 dependency tests passed on in-memory SQLite, 90 assertions, exit 0.                                                                                                                        | `tests/Feature/PatientSchemaTest.php:100`, `tests/Feature/PatientServiceTest.php:85,210`                                                                            | PARTIAL |

### Legacy inspection and schema comparison

Legacy source and local SQLite files were available. The substantive legacy table is defined in `D:/dental/dentalMIS/database/migrations/2026_10_14_050740_create_v4_patient_branch_access_table.php:14`. The similar `2026_10_14_051013_create_v4_patient_branch_access_table.php:14` creates a separate placeholder named `v4_patient_branch_access` with only ID and timestamps. The substantive table and placeholder are both present in legacy `database/p03_dev.sqlite`; neither is present in legacy `database/database.sqlite`. Inspection used schema metadata and aggregate FK results only. No legacy patient records were exported or reviewed.

| Column        | Proposed definition            | Actual definition                                                                     | Difference                                                          | Required action                                                 |
| ------------- | ------------------------------ | ------------------------------------------------------------------------------------- | ------------------------------------------------------------------- | --------------------------------------------------------------- |
| id            | BIGINT identity, required, PK  | Current absent; legacy ID, SQLite INTEGER PK AUTOINCREMENT                            | Equivalent SQLite representation                                    | Approve INTEGER PK AUTOINCREMENT                                |
| clinic_id     | BIGINT, required               | Current absent; legacy unsigned bigint, SQLite INTEGER NOT NULL                       | Legacy tenant component has no direct clinic FK                     | Approve INTEGER and direct restrictive clinic FK                |
| patient_id    | BIGINT, required               | Current absent; legacy unsigned bigint, SQLite INTEGER NOT NULL                       | Requires composite patient tenant parent key missing in current app | Approve INTEGER and prerequisite unique pair                    |
| branch_id     | BIGINT, required               | Current absent; legacy unsigned bigint, SQLite INTEGER NOT NULL                       | Existing current branch parent key is usable                        | Approve composite restrictive FK                                |
| grant_basis   | VARCHAR(40), required          | Current absent; legacy VARCHAR(24) migration / SQLite VARCHAR NOT NULL                | Wider and values need explicit SQLite checks                        | Approve controlled codes and length check                       |
| purpose       | VARCHAR(40), required          | Current absent; legacy VARCHAR(80) migration / SQLite VARCHAR NOT NULL                | Narrower and legacy HTTP accepts input as a string                  | Approve purpose allowlist and basis/purpose combinations        |
| grant_status  | VARCHAR(40), required          | Current absent; legacy `status` VARCHAR(12) migration / SQLite VARCHAR NOT NULL       | Rename and wider; legacy uses Active/Revoked                        | Approve explicit lowercase states and transition guard          |
| granted_by    | BIGINT, required               | Current absent; legacy `granted_by_user_id` unsigned bigint / SQLite INTEGER NOT NULL | Rename; legacy composite user FK cannot be copied                   | Approve restrictive users.id FK and service actor check         |
| granted_at    | TIMESTAMPTZ, required          | Current absent; legacy timestampTz / SQLite DATETIME NOT NULL                         | SQLite has no timezone-enforcing type                               | Approve canonical UTC TEXT and validity check                   |
| expires_at    | TIMESTAMPTZ, nullable          | Current absent; legacy timestampTz / SQLite DATETIME NULL                             | SQLite UTC encoding and exclusive boundary need approval            | Approve canonical UTC TEXT or NULL and expiry conditions        |
| revoked_by    | BIGINT, nullable               | Current absent; legacy `revoked_by_user_id` unsigned bigint / SQLite INTEGER NULL     | Rename; legacy composite user FK cannot be copied                   | Approve restrictive nullable users.id FK and server actor check |
| revoked_at    | TIMESTAMPTZ, nullable          | Current absent; legacy timestampTz / SQLite DATETIME NULL                             | SQLite UTC encoding and consistency need approval                   | Approve canonical UTC TEXT or NULL and paired revocation fields |
| Legacy extras | Outside the 12-column proposal | Legacy nullable `created_at`, `updated_at` timestampTz / SQLite DATETIME              | Two additional legacy fields                                        | Omit unless separately approved                                 |

Legacy indexes observed in `p03_dev.sqlite`: unique `pba_patient_branch_unique(clinic_id, patient_id, branch_id)` and `pba_tenant_id_unique(clinic_id, id)`; non-unique `pba_branch_status_idx(clinic_id, branch_id, status, expires_at)` and `pba_patient_status_idx(clinic_id, patient_id, status)`. All four legacy foreign keys are composite on the clinic and patient, branch, granting user, or revoking user, with delete RESTRICT and SQLite's default update action. The targeted SQLite FK check returned zero violations. The legacy migration declares additional status, basis, date and revocation CHECK rules only on its non-SQLite branch. The legacy SQLite table has no equivalent CHECKs or triggers in the inspected DDL.

Legacy operations and limitations:

- `D:/dental/dentalMIS/routes/web.php:139-158` exposes grant POST and revoke DELETE, both gated by `patients.update`. The DELETE endpoint changes status rather than deleting the row. `app/Http/Requests/Patients/StorePatientAccessRequest.php:14` checks target-branch permission and prohibits client-supplied tenant and actor fields. Its optional string rules allow broader values than the documented domain.
- `app/Services/Authorization/PatientBranchAccessService.php:16-112` checks active clinic actor, patient tenant, active destination and effective destination membership before insert. It defaults to Registration/registration/Active. The unique key forbids a second row even after expiry or revocation. Its catch maps every database query error to a duplicate-like denial. At lines 117-178, revocation checks patient and branch tenant plus general update permission, but does not recheck effective target membership and can overwrite prior revocation metadata; the internal attribute spread can override fields. No Table 050 signed event or transaction is visible in these manual mutation methods.
- `app/Services/Authorization/PatientBranchGrantChecker.php:51-97` filters by same tenant/patient/branch, recognized basis, nonblank purpose, active status, nonfuture start, null revocation metadata and expiry strictly greater than now. `PatientAccessPolicy.php:28-87` also checks branch role permission. The legacy registration workflow writes a Registration grant in its patient registration transaction and records the patient-created audit (`app/Services/Patients/PatientRegistrationService.php:228-250`); this is not proof of signed manual grant/revoke auditing.
- Legacy React grant controls appear in `D:/dental/dentalMIS/resources/js/pages/patients/index.tsx:1030`; legacy English messages are in `lang/en/patients.php:46-90`. Test source exists for schema and grants (`tests/Feature/V4PatientBranchAccessTest.php`), grant eligibility (`V4PatientBranchGrantCheckerTest.php`), and authorization (`V4PatientAccessAuthorizationTest.php`). Those suites were inspected, not run or credited to current Table 050. No legacy restore or regrant workflow was found.

### Dependency inspection

| Dependency                                    | Status                                                                   | Evidence                                                                                                                                                                                                                                                    | Blocker                                                                                                                                                                                                                                                                                       |
| --------------------------------------------- | ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| clinics                                       | SQLite accepted, deployed                                                | Current workspace and replay have `clinics.id` primary key. Accepted prerequisite recorded under Table 49 and the Clinics review.                                                                                                                           | None for the direct clinic FK.                                                                                                                                                                                                                                                                |
| clinic_branches                               | SQLite accepted, deployed                                                | Table 29 owner acceptance above. Workspace and replay have `clinic_branches_tenant_unique(clinic_id,id)`; source `database/migrations/2026_11_28_090000_create_clinic_branches_table.php:94`.                                                               | None for the composite branch FK.                                                                                                                                                                                                                                                             |
| patients                                      | 22/22 owner accepted on disposable SQLite; persistent deployment pending | Table 49 acceptance above. Workspace has neither Patients nor its sequence or ledger entries. Fresh replay shows PK `id` and sole unique index `(clinic_id,patient_no)`; migration `database/migrations/2026_12_06_010000_create_patients_table.php:54-73`. | Missing exact unique `patients(clinic_id,id)`. SQLite requires that key for the proposed composite FK. Separately approve a forward-only unique index, with no extra patient columns or edits to Table 49 in this inspection. Deployment needs separate approval and parent migrations first. |
| users                                         | SQLite accepted, deployed                                                | `users.id` PK exists in workspace and replay; no `users.clinic_id` in workspace schema. Current clinic relationships are resolved through account scope and membership.                                                                                     | Proposed actor FKs can each use `users(id)`; composite legacy user FKs are incompatible. Tenant and authority checks for actors must be transactional service rules.                                                                                                                          |
| Clinic settings and authorization integration | Existing constraints; policy decision required                           | `database/migrations/2026_11_29_020000_create_clinic_settings_table.php:24-25` fixes cross-branch access false and require-grant true. `app/Http/Requests/UpdateClinicSettingsRequest.php:20-21` rejects both inputs.                                       | A grant record alone cannot activate cross-branch clinical access. Any integration or settings change needs separate explicit approval.                                                                                                                                                       |

**Patient access route inventory.** `routes/patients.php:12-31` gates registry and profile reads by effective membership and patient-view permission. Registry name search and sensitive profile fields use sensitive-view permission. Editing requires update plus sensitive-view. The read/profile/editor queries at `PatientController.php:61,108,125,196` select by clinic and registration branch. `PatientService.php:35,55,96,122,138-152` allocates/registers in the requested branch, scopes duplicate detection, and rechecks membership and permissions for update and named lifecycle changes. These paths never consult a patient-specific grant, including for the registration branch. That is the accepted Table 49 boundary, not evidence of unprivileged or cross-tenant access. A stricter rule making a patient-specific grant mandatory for every patient action would require approved integration for registration, list, profile, edit, update, lifecycle and duplicate detection, including explicit handling of existing home-branch patients. Do not turn on cross-branch access or backfill grants from inspection.

**Verification performed.** Current and legacy schema reads were read-only. An ordinary migration replay in a verified `:memory:` SQLite connection, with foreign keys enabled, produced SQLite integrity `ok` and zero foreign-key violations. It confirmed the missing parent key and absent Table 050. Three selected current Laravel tests covering the parent FKs, mutation denial and registry-only redaction passed, 90 assertions, exit 0. No Table 050 runtime or browser test exists. No PostgreSQL access or persistent migration occurred.

### Proposed schema and policy for written approval

| Decision                                | Recommendation                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| S01 Schema and keys                     | Approve the 12 columns above and the listed SQLite representations. Add direct restrictive clinic FK, composite restrictive patient and branch FKs, and restrictive actor FKs to `users(id)`, all on update/delete. Add `UNIQUE(clinic_id,id)` on grants, `(clinic_id,branch_id,grant_status,expires_at)` and `(clinic_id,patient_id,grant_status)` lookup indexes. Separately approve the forward-only patient parent unique index and the deployment order.                                                                                                                                                                                                                      |
| S02 Basis and purpose                   | Basis codes `registration`, `verified_visit`, `referral`, `manual_approval`. Purpose codes `registration`, `care`, `follow_up`, `referral`. Enforce pairs: registration → registration; verified_visit → care or follow_up; referral → referral; manual_approval → care or follow_up. Never accept free-text clinical notes as the purpose. Registration basis reserved for a separately approved registration integration; deny any unsupported evidence workflow.                                                                                                                                                                                                                |
| S03 States and clocks                   | Initial `active`, terminal `revoked` and `expired`. Only active → revoked or active → expired. Use fixed-width, server-generated UTC `YYYY-MM-DD HH:MM:SS` TEXT for all instants; normalize offset-bearing input, reject naive/invalid values, compare in UTC. Effective iff active, granted_at ≤ now, revocation pair null, and expiry absent or now < expiry. Require non-registration grants to have a future expiry no later than 30 days from grant; permit null only for approved registration grants. The 30-day maximum is a proposal. Read-time expiry denies immediately even before status reconciliation.                                                              |
| S04 Concurrency and history             | Store each grant as its own retained row. Use a partial unique index on `(clinic_id,patient_id,branch_id)` where grant_status = active. In the same write transaction, reconcile elapsed active rows to expired, then insert a new row only on explicit authorized request. Reject conflicting active grants deterministically. Retain revoked/expired history and verify races on disposable SQLite.                                                                                                                                                                                                                                                                              |
| S05 Authority, isolation and activation | Default deny. Use dedicated branch-role permissions to view grant metadata, grant and revoke. Require active authorized clinic actor, matching patient/branch tenant and valid destination. Require grant authority in the operating and destination branches; allow an authorized home/operating-branch revoker to revoke even if the target branch is closed. No platform-owner bypass. A grant supplies patient-specific scope only. Clinical read, sensitive read and mutation still require their own privileges. Retain Table 49's current home-branch behavior and the locked cross-branch setting until the owner separately approves the access contract and integration. |
| S06 Mutability and removal              | Immutable: ID, tenant, patient, branch, basis, purpose, granting actor, grant time and expiry. Revocation writes status plus actor/time once, using trusted server values and revoked_at ≥ granted_at. Active and expired rows have null revocation fields. No physical deletion or alteration of terminal history. Authorized logical removal means revocation; any restoration of access requires fresh authorization and a new grant row. Never restore or auto-regrant on status, membership or branch changes.                                                                                                                                                                |
| S07 Audit and transactional consistency | Sign grant, revoke, and recorded expiry reconciliation in the same SQLite transaction as the change. Use grant/tenant/branch and authorized actor IDs, allowlisted basis/purpose/status and timestamps only; no patient names, numbers, birth dates, notes or health data. Fail closed if signing fails. Any denied-event policy, separate access-event storage or sensitive read logging needs explicit approval. No implementation of the next table is included.                                                                                                                                                                                                                |
| S08 List and reports                    | Default to paginated branch-scoped grant history. Filter by permitted patient or branch ID, basis, purpose and effective status. Sort by granted_at, expires_at, revoked_at, effective status or id with an ID tie-breaker. No demographic search or bulk export. Recommend no PDF/Excel for the initial scope; mark them N/A only after owner approval.                                                                                                                                                                                                                                                                                                                           |

### Remaining issues and tasks

| Task ID | Checkpoint            | Issue                                                                                          | Required action                                                                                                                                                                    | Priority |
| ------- | --------------------- | ---------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------- |
| 050-A   | 02, 03, 05            | Missing composite patient parent key; actors cannot use legacy tenant FK                       | Approve S01 and a separate additive parent-key plan; verify composite FKs and guards on disposable SQLite                                                                          | Blocker  |
| 050-B   | 02, 08, 19            | Grant semantics and clinical rollout are unresolved; clinic setting blocks cross-branch access | Approve S02-S06 and define whether/when any grant is required in home branch; preserve present settings and Table 49 until separately approved                                     | Blocker  |
| 050-C   | 04, 06, 07, 09, 17-19 | No current grant model, validated actions, lifecycle or audit integration                      | Build scoped service, immutable history, clock checks, signed transactional actions and synthetic fixtures only after approval                                                     | High     |
| 050-D   | 10-16, 20             | No endpoint, list or UI                                                                        | Build approved protected routes, paginated grant views and EN/Dari/Pashto interface; verify RTL/LTR and denied states                                                              | High     |
| 050-E   | 21                    | Reporting scope unresolved                                                                     | Decide S08; no reports approved here                                                                                                                                               | Medium   |
| 050-F   | 22-24                 | No Table 050 acceptance evidence                                                               | Verify no bypass, concurrency, expiry boundaries, immediate revoke, fresh reauthorization, signed rollback and browser workflows on disposable SQLite; submit for final acceptance | High     |

### Checkpoint assessment

| Checkpoint          | Status            | Evidence or gate                                                                                                    |
| ------------------- | ----------------- | ------------------------------------------------------------------------------------------------------------------- |
| 01 Inspect          | VERIFIED          | Current and legacy source/schema checked; dependency tests and SQLite replay recorded above.                        |
| 02 Approve schema   | AWAITING APPROVAL | Written S01-S08 and rollout/parent-key decisions required.                                                          |
| 03 Migration        | BLOCKED           | Approval and exact patient parent key missing.                                                                      |
| 04 Model            | MISSING           | No current grant model, relationships, factory or seeder.                                                           |
| 05 DB integrity     | BLOCKED           | Only parent and legacy integrity evidence. Table 050 constraints and concurrent uniqueness unverified.              |
| 06 Validation       | MISSING           | No current grant, revoke or reauthorization validation.                                                             |
| 07 Service          | MISSING           | No current grant or expiry/revocation service.                                                                      |
| 08 Authorization    | PARTIAL           | Effective membership and Table 49 privileges exist; Table 050 grant evaluation and management authority are absent. |
| 09 Audit            | PARTIAL           | Shared signer tested for Table 49; Table 050 events and rollback absent.                                            |
| 10 HTTP             | MISSING           | No current Table 050 controller or protected routes.                                                                |
| 11 Listing          | MISSING           | No grant history list or projection.                                                                                |
| 12 Search           | MISSING           | No grant queries; S08 pending.                                                                                      |
| 13 Sorting          | MISSING           | No allowlisted grant sorting.                                                                                       |
| 14 Filtering        | MISSING           | No grant or effective-status filters.                                                                               |
| 15 Pagination       | MISSING           | No grant pagination.                                                                                                |
| 16 React UI         | MISSING           | No grant screen or sidebar entry.                                                                                   |
| 17 Create           | MISSING           | No current grant creation or registration grant.                                                                    |
| 18 Update           | MISSING           | No named grant status transition; generic field editing proposed out of scope.                                      |
| 19 Delete / restore | AWAITING APPROVAL | S06 proposes logical revocation and fresh authorization for any future grant.                                       |
| 20 Localization     | MISSING           | Dedicated English/Dari/Pashto UI absent.                                                                            |
| 21 Exports          | AWAITING APPROVAL | Recommend excluding exports; owner decision required.                                                               |
| 22 Automated tests  | MISSING           | Only dependency and legacy test evidence.                                                                           |
| 23 Acceptance tests | BLOCKED           | Needs approved implementation and a disposable SQLite workflow.                                                     |
| 24 Close            | BLOCKED           | Final implementation, evidence and owner acceptance pending.                                                        |

**Stop point:** Step 01 only. No code, migration, permission definition, persistent record or Table 49 behavior changed. No commit or push. Table 51 remains untouched. Await written approval before Step 02.

### Table 050 - Step 02 schema and foreign-key approval package (7 December 2026)

**Status: AWAITING WRITTEN OWNER APPROVAL.** This package carries forward Step 01 decisions S01-S08 for approval. It does not approve the schema, the additive parent index, deployment or patient access changes. Acceptance target is disposable SQLite.

#### Complete 12-column contract

| Column       | Logical type    | SQLite representation             | Nullable | Proposed constraint                                                                                                   |
| ------------ | --------------- | --------------------------------- | -------- | --------------------------------------------------------------------------------------------------------------------- |
| id           | BIGINT identity | INTEGER PRIMARY KEY AUTOINCREMENT | No       | Generated, immutable.                                                                                                 |
| clinic_id    | BIGINT          | INTEGER                           | No       | Restrictive FK to clinics.id; immutable.                                                                              |
| patient_id   | BIGINT          | INTEGER                           | No       | Composite FK (clinic_id, patient_id) to patients(clinic_id, id); immutable.                                           |
| branch_id    | BIGINT          | INTEGER                           | No       | Composite FK (clinic_id, branch_id) to clinic_branches(clinic_id, id); immutable.                                     |
| grant_basis  | VARCHAR(40)     | VARCHAR(40) with CHECK            | No       | Explicit code and valid basis/purpose pair; immutable.                                                                |
| purpose      | VARCHAR(40)     | VARCHAR(40) with CHECK            | No       | Explicit code only, no free text; immutable.                                                                          |
| grant_status | VARCHAR(40)     | VARCHAR(40) with CHECK            | No       | Explicit active, revoked or expired. Database and service enforce allowed transitions.                                |
| granted_by   | BIGINT          | INTEGER                           | No       | Restrictive FK to users.id; authenticated actor, immutable.                                                           |
| granted_at   | UTC timestamp   | TEXT                              | No       | Server-stamped canonical UTC; immutable.                                                                              |
| expires_at   | UTC timestamp   | TEXT                              | Yes      | Only registration may omit it; otherwise strictly later than granted_at. Non-registration maximum 30 days; immutable. |
| revoked_by   | BIGINT          | INTEGER                           | Yes      | Restrictive FK to users.id; authenticated actor; set only on revocation.                                              |
| revoked_at   | UTC timestamp   | TEXT                              | Yes      | Server-stamped on revocation; at or after granted_at; paired with revoked_by.                                         |

No created_at, updated_at, deleted_at or additional fields. All five foreign keys use **ON UPDATE RESTRICT ON DELETE RESTRICT**. Actor FKs enforce account existence; the service enforces current scope, branch membership and authority. SQLite checks must enforce permitted code values, valid UTC timestamp shape and date ordering explicitly; VARCHAR length and a timestamp declaration alone do not enforce those rules. Persist fixed-width `YYYY-MM-DD HH:MM:SS` UTC TEXT at second precision. Normalize offset-bearing input before persistence, reject naive or invalid input, and compare valid canonical instants with the same UTC clock and precision.

#### Written decisions

| Decision ID | Requirement                       | Proposed rule                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     | Impact                                                                                                                                                                                                                                                   | Approval required                                                                                                                               |
| ----------- | --------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| S01         | Schema, FKs and lookup indexes    | Approve the exact 12-column contract and restrictive FKs above. Add UNIQUE (clinic_id, id) on grants and non-unique indexes (clinic_id, branch_id, grant_status, expires_at) and (clinic_id, patient_id, grant_status). Use S04 for active-grant uniqueness.                                                                                                                                                                                                                                                                                                                      | Same-clinic patient/branch references enforced by SQLite. User references remain intact for history. Lookup paths stay clinic scoped.                                                                                                                    | Yes, schema and key contract.                                                                                                                   |
| S01-P       | Additive patient parent key       | After separate approval, create one forward migration for a unique index named patients_clinic_id_id_unique on patients(clinic_id, id), before the grant table migration. Preserve the patient ID PK, clinic/patient-number uniqueness, all 18 columns, existing records and migration history.                                                                                                                                                                                                                                                                                   | Satisfies the exact composite parent key missing under the approved Table 49 schema. An existing global patient ID PK already guarantees pair uniqueness. The index adds no fields and changes no Table 49 authorization.                                | **Separate written approval** for the parent-index migration and execution. Persistent deployment also requires separate approval.              |
| S02         | Grant basis and purpose           | Basis: registration, verified_visit, referral, manual_approval. Purpose: registration, care, follow_up, referral. Allowed pairs: registration → registration; verified_visit → care or follow_up; referral → referral; manual_approval → care or follow_up. Unsupported basis/evidence workflows deny. Registration basis reserved for a separately approved registration integration.                                                                                                                                                                                            | Fixed code domains and no clinical notes in purpose. A registration code does not authorize a Table 49 hook.                                                                                                                                             | Yes, codes, pairs and qualifying evidence.                                                                                                      |
| S03         | Status, expiry and time           | Insert active. Only active → revoked and active → expired. Both terminal states are retained. Effective only when active, granted_at ≤ now, both revocation fields are null, and expiry is null or now < expires_at. Non-registration requires a future expiry within 30 days of grant; registration may omit expiry. Status reconciliation to expired is allowed only once the expiry boundary has passed.                                                                                                                                                                       | Access ceases at the expiry instant even if the stored status has not been reconciled.                                                                                                                                                                   | Yes, UTC convention, status transitions and 30-day maximum.                                                                                     |
| S04         | Duplicate/concurrent grants       | Partial unique index on (clinic_id, patient_id, branch_id) WHERE grant_status = 'active'. In one SQLite write transaction, recheck authority, reconcile any elapsed active row to expired and insert only after an explicit authorized grant request. Rely on the database unique guard for concurrent requests and return a deterministic duplicate denial.                                                                                                                                                                                                                      | At most one stored active row per tuple; terminal history retained and no automatic regrant.                                                                                                                                                             | Yes, index and transaction contract.                                                                                                            |
| S05         | Granting and revoking authority   | Separate branch-role privileges for metadata viewing, issuance and revocation. Active authenticated clinic actor, valid same-clinic parents and effective membership. Granting requires authority in both the operating and destination branches and an eligible destination. An authorized patient home/operating-branch revoker can revoke even when the target branch is closed. No platform-owner bypass.                                                                                                                                                                     | Patient access cannot be delegated through an ordinary patient-write privilege alone. Closed destinations cannot prevent revocation by an otherwise authorized actor.                                                                                    | Yes, privilege boundaries and revoker rule. Permission definitions remain unchanged now.                                                        |
| S05-I       | Patient access integration        | Keep the current registration-branch behavior. It checks branch membership and the existing per-operation patient privileges and scopes by clinic and registration branch. A future cross-branch read or write must require an active authenticated clinic user, a matching clinic and branch, effective membership, the operation-specific clinical privilege (and sensitive-view privilege where applicable), an effective Table 050 grant for the exact patient/branch, and an explicitly enabled clinic setting. Evaluate at access time and recheck before protected writes. | Cross-branch access stays disabled under the current clinic settings. A grant narrows patient scope and does not confer clinical or sensitive-data permission. Requiring an explicit home-branch grant would also change the approved Table 49 contract. | **Separate written approval** for any Table 49 registration/read/write integration, settings change, backfill or home-branch grant requirement. |
| S06         | Immutable identity and revocation | All original fields except status and the revocation pair are immutable after insert, including expires_at. Active/expired rows have both revocation fields NULL. Revoked rows require both fields, with revoked_at ≥ granted_at. Write revocation status, time and actor once in the same transaction. Server assigns actor and time. Prohibit physical deletion and updates to terminal rows. Logical removal is revocation. Restoration of access needs a fresh authorized grant row; no reverse transition or automatic regrant.                                              | Immediate grant-based denial after committed revocation. Prior actor, clock and history stay intact.                                                                                                                                                     | Yes, retention and lifecycle.                                                                                                                   |
| S07         | Signed audit evidence             | Sign each grant and revocation and each recorded expiry reconciliation in the same SQLite transaction as the change. Use grant/clinic/branch and authorized actor IDs, allowlisted basis/purpose/status and timestamps. Exclude names, patient numbers, birth dates, clinical notes and other sensitive values. Roll back the change if required signing fails.                                                                                                                                                                                                                   | Atomic evidence supports history without copying clinical data into audit logs.                                                                                                                                                                          | Yes, successful-event audit contract. Denial-event, access-event and read-audit changes are separate.                                           |
| S08         | Registry search and reports       | Branch-scoped paginated metadata. Filter by permitted patient/branch IDs, basis, purpose or effective status. Sort by granted_at, expires_at, revoked_at, effective status or id; use id as a stable tie-breaker. No demographic search or bulk exports. Recommend no PDF/Excel in this scope.                                                                                                                                                                                                                                                                                    | Limits disclosure and keeps history queries predictable.                                                                                                                                                                                                 | Yes, list contract and export exclusion.                                                                                                        |

**FK compatibility evidence.** The Step 01 replay already showed patients.id is the PK, patients(clinic_id,patient_no) is unique, and clinic_branches(clinic_id,id) already has its exact unique index. A fresh, purpose-built in-memory SQLite FK fixture with foreign_keys enabled reproduced the composite patient FK mismatch before the hypothetical index, then accepted valid references after adding it **only in the synthetic fixture**. The five referenced key relationships refused both UPDATE and DELETE (10 negative cases). Four wrong-tenant patient/branch and unknown-actor inserts were rejected, and NULL revoked_by was accepted. Integrity check returned ok and the FK check returned zero violations. This tested FK semantics, not an application migration, lifecycle service or deployment.

**Implementation order after written approval:** confirm the exact schema and policy; obtain separate authorization for the forward-only patient index; then prepare the approved migrations in parent-before-child order. Verify the full chain and lifecycle constraints on disposable SQLite. Persistent deployment requires a separate approval; no pending patient migration or parent index was executed against the workspace database.

**Stop point:** Step 02 approval package ready. Checkpoint 02 remains **AWAITING APPROVAL** and Step 03 remains **BLOCKED**. Only this tracker changed. No migration file, Table 49 code, permissions, real records, access behavior or Table 51 work changed.

### Table 050 - Step 02 owner approval and Step 03 migration verification (7 December 2026)

**Step 02: OWNER APPROVED.** The owner approved the 12-column schema, five foreign keys, allowed codes, lifecycle, concurrency, authority and signed audit contract, and separately approved the additive patient parent key for disposable SQLite verification. Persistent deployment, changes to the Table 49 access contract and activation of cross-branch access remain separately gated. No report implementation was approved here.

**Step 03: VERIFIED on disposable SQLite.** Created, in order:

1. `database/migrations/2026_12_08_010000_add_patient_clinic_identity_index.php`. Creates unique `patients_clinic_id_id_unique(clinic_id, id)`; rollback refuses while the grant table references it.
2. `database/migrations/2026_12_08_020000_create_patient_branch_access_table.php`. Creates the exact approved table; rollback refuses while grant history exists.

| SQLite columns                               | Type                                              | Nullability                     |
| -------------------------------------------- | ------------------------------------------------- | ------------------------------- |
| id                                           | INTEGER PRIMARY KEY AUTOINCREMENT                 | Required, generated             |
| clinic_id, patient_id, branch_id, granted_by | INTEGER                                           | Required                        |
| grant_basis, purpose, grant_status           | VARCHAR(40), constrained to approved code domains | Required                        |
| granted_at                                   | TEXT, canonical UTC YYYY-MM-DD HH:MM:SS           | Required                        |
| expires_at, revoked_at                       | TEXT, canonical UTC YYYY-MM-DD HH:MM:SS           | Optional under lifecycle checks |
| revoked_by                                   | INTEGER                                           | Optional under lifecycle checks |

- **Foreign keys:** clinic_id → clinics.id, (clinic_id, patient_id) → patients(clinic_id, id), (clinic_id, branch_id) → clinic_branches(clinic_id, id), and granted_by and revoked_by → users.id. All five are RESTRICT on update and delete.
- **Indexes:** the unique grant identity (clinic_id, id), partial unique active grant key (clinic_id, patient_id, branch_id), branch/status/expiry lookup (clinic_id, branch_id, grant_status, expires_at) and patient/status lookup (clinic_id, patient_id, grant_status). No added columns.
- **Lifecycle and history:** CHECKs enforce all approved basis/purpose combinations, allowed states, canonical timestamps, expiry ordering and the 30-day non-registration maximum, and consistent revocation metadata. INSERT guards enforce active creation, future expiry on new non-registration grants and duplicate/replacement denial. UPDATE guards enforce immutable grant data, active → revoked or active → expired, and reconciliation only once expiry is reached. Terminal history cannot be updated or deleted. A separate active grant row can be inserted when the earlier row is terminal. The database guards do not authorize the actor or issue clinical access.
- **Focused regression:** 5 tests, 139 assertions, exit 0 in `tests/Feature/PatientBranchAccessSchemaTest.php`. Covered column types/nullability/keys, indexes, all basis/purpose combinations, cross-clinic patient/branch references, RESTRICT, expiry and revocation, regrant storage, direct and replacement deletion attempts, populated rollback refusal, and contention between two connections on a disposable SQLite file. The second writer was locked before commit, then the duplicate was refused on retry.
- **Related regression:** 28 tests, 781 assertions, exit 0 across Table 050 schema and existing patient schema, service, validation and numbering/concurrency tests. The first combined run exposed that the existing `tests/Feature/PatientSchemaTest.php` rollback fixture replayed the patient parent without its now-required dependent schema. Updated that test only to remove and restore the child and key in dependency order. No existing migration or Table 49 runtime code changed.
- **Migration runner verification:** ordinary migrate, roll back only the two new migrations, then migrate again all passed in memory. Rollback removed the grant table before the parent index; replay reversed that order. Patients had 18 columns before and after, the grant table had exactly 12, `PRAGMA integrity_check` returned `ok` and `PRAGMA foreign_key_check` returned no rows. A read-only workspace check found neither the new grant table nor the parent index/ledger entries.

**Stop point:** Wait for approval before Step 04, Eloquent Model. Access evaluation, application authorization, signed audit writes and transactional expiry/regrant orchestration remain later checkpoints. No model, service, permissions, UI, access rollout, persistent migration or Table 51 work was performed.

### Table 050 - Step 03 accepted and Step 04 model verification (7 December 2026)

**Step 03: OWNER ACCEPTED** on the previously reported disposable SQLite evidence. **Step 04: VERIFIED** on disposable SQLite and submitted for owner review. Step 05 has not started.

| Area          | Implementation and verification                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| ------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Model         | `app/Models/PatientBranchAccess.php` follows the existing Patient, Clinic, ClinicBranch and User conventions. It maps the 12 approved columns on `patient_branch_access`, uses incrementing integer `id`, and disables standard timestamps. No created_at, updated_at, deleted_at or soft-delete behavior was added.                                                                                                                                                                                                                         |
| Relationships | `clinic()`, `patient()`, `branch()`, `grantedBy()` and nullable `revokedBy()` are BelongsTo relationships. `app/Models/Relations/BelongsToClinicRecord.php` checks the clinic alongside the patient or branch ID for lazy queries, exact eager matches and existence queries, and refuses cross-clinic model association. Tests exercised a forged cross-clinic instance mixed with valid grants from two clinics. This is relationship scoping; effective membership, clinical permissions and grant evaluation remain separate later work. |
| Casts         | All six ID fields cast to integers. Granted, expiry and revocation times use immutable datetime casts, serialize to canonical UTC storage and preserve NULL for nullable fields. An offset-bearing input was verified to normalize to UTC. No prior grant enums existed; approved code strings are unchanged and enforced by the existing migration.                                                                                                                                                                                         |
| Protection    | All attributes are guarded against mass assignment. Explicit ORM guards reject changes to persisted identity and issuance fields and refuse physical deletion. SQLite continues to enforce lifecycle and revoke-field consistency, including when writes bypass model events. No restore, auto-regrant, authority or audit behavior was added.                                                                                                                                                                                               |
| Factory       | `database/factories/PatientBranchAccessFactory.php` requires caller-supplied patient, branch and actor fixture context, verifies both parents belong to the same clinic and that the actor is an active clinic user, and defaults to a valid active manual_approval/care grant with a one-day UTC expiry. The guard permits only uncached testing on in-memory SQLite with foreign keys enabled. No seeder or persistent grants were created.                                                                                                |
| Tests         | Added `tests/Feature/PatientBranchAccessModelTest.php`. Ran it with `tests/Feature/PatientBranchAccessSchemaTest.php`: 9 passed, 223 assertions, exit 0 on disposable SQLite. Coverage includes exact columns/configuration, casts, all five relationships, nullable revocation fields, mass assignment, tenant-safe loading, history guards and compatibility with the migration constraints.                                                                                                                                               |

**Stop point:** Wait for owner approval before Step 05, Database Integrity. No existing model, migration, permission, patient workflow or persistent database was changed. No service, Form Request, React UI or Table 51 work was started.

### Table 050 - Step 04 accepted and Step 05 database integrity (8 December 2026)

**Step 04: OWNER ACCEPTED** on the reported model and factory evidence. **Step 05: VERIFIED** on disposable SQLite. No schema defects were found in the approved database constraints. Step 06 is awaiting approval.

| Test                                               | Expected result                                                                                                                                      | Actual result                                                                                                                                                                              | Evidence                                                                                    | Status |
| -------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------- | ------ |
| Schema, identity, field lengths and lookup indexes | Exactly 12 columns; generated integer PK; required/nullable layout and VARCHAR(40) code declarations; approved indexes and unique patient parent key | Column and index metadata matched; approved code domains permit only shorter controlled values; 41-character code attempts rejected                                                        | Schema test, PRAGMA table_info and index_list                                               | PASS   |
| Five foreign keys and parent retention             | RESTRICT update/delete for all; reject invalid clinic, patient, branch, grantor and revoker                                                          | Metadata and parent mutation checks passed; unknown parents rejected                                                                                                                       | Schema and unknown-parent tests, PRAGMA foreign_key_list                                    | PASS   |
| Composite tenant ownership                         | Reject cross-clinic patient and branch references                                                                                                    | Both insert attempts rejected                                                                                                                                                              | Cross-clinic parent test                                                                    | PASS   |
| Valid grant and required fields                    | Valid approved rows accepted; omitted required values rejected                                                                                       | Approved basis/purpose pair matrix accepted all six valid pairs and rejected the rest; missing-field checks refused invalid inserts                                                        | Code pair and missing-field tests                                                           | PASS   |
| Invalid basis, purpose and status                  | Reject unapproved, oversized or incompatible values and terminal starting states                                                                     | Rejected                                                                                                                                                                                   | Domain and lifecycle tests                                                                  | PASS   |
| UTC and expiry                                     | Validate canonical times; registration may omit expiry; non-registration requires future expiry with a 30-day maximum                                | Invalid datetime/calendar encodings and expiry rejected; null registration expiry and exact 30-day boundary accepted; 30 days plus one second rejected; premature expiry transition denied | Lifecycle and boundary tests                                                                | PASS   |
| Revocation consistency and attribution             | Require a valid revoker/time pair; reject pre-grant or malformed times; retain historical values                                                     | Inconsistent pairs and invalid actor/timestamps denied; equality with granted_at accepted; prior revoker cannot be changed                                                                 | Lifecycle, revocation boundary and FK tests                                                 | PASS   |
| Duplicate active grant and concurrent writers      | At most one active grant per clinic/patient/branch                                                                                                   | Second SQLite connection blocked during the write and refused duplicate on retry after commit; exactly one row                                                                             | Two connections to a fresh temporary SQLite file                                            | PASS   |
| Immutable fields and lifecycle                     | Deny mutation of immutable issuance values; allow only active to revoked/expired                                                                     | Direct updates to every immutable field denied; valid transitions accepted and invalid ones refused                                                                                        | Lifecycle and immutable-field tests                                                         | PASS   |
| Historical retention and new grants                | Deny physical DELETE, destructive INSERT OR REPLACE and terminal-to-active restoration; permit a separate valid new row                              | Denied destructive attempts and restoration; old rows retained and new grant has a new ID                                                                                                  | Lifecycle tests                                                                             | PASS   |
| Failed transaction and migration rollback          | Roll back preceding changes when a subsequent grant fails; migrate and roll back in dependency order; refuse populated rollback                      | Original row and count restored after second write failed; empty child-first rollback and replay passed; populated rollback refused                                                        | Fresh post-transaction reread plus rollback tests; Step 03 migration-runner evidence reused | PASS   |
| SQLite connection and final integrity              | FK enforcement 1, integrity ok, zero FK errors                                                                                                       | All expected results                                                                                                                                                                       | PRAGMA foreign_keys, integrity_check and foreign_key_check                                  | PASS   |

**Executed:** `tests/Feature/PatientBranchAccessSchemaTest.php` on a guarded in-memory test database, with its concurrent writer test using a disposable temporary SQLite file. Final result **7 passed, 0 failed, 190 assertions, exit 0**. Reused the five existing schema/concurrency methods, the Step 03 ordinary migration-runner evidence and the accepted Step 04 evidence without rerunning model tests. Extended the existing schema test with two focused methods for missing fields, nonexistent parents, exact time boundaries, immutable updates and transaction rollback. The first run reported one fixture assertion failure because the same query builder was reused after an update; a fresh read verified the restored row. The final run had no failures.

**Files modified:** `tests/Feature/PatientBranchAccessSchemaTest.php` and this tracker. No application code, migration, permission definition, persistent data or patient access behavior changed. This step verifies database enforcement of structure and history. Fresh actor authorization for regranting, immediate denial through effective-access checks, and signed application rollback belong to the later service and authorization checkpoints. **Stop before Step 06 - Validation, pending owner approval.** Table 51 remains untouched.

### Table 050 - Step 05 accepted and Step 06 Form Request validation (8 December 2026)

**Step 05: OWNER ACCEPTED** on the reported disposable SQLite database-integrity evidence. **Step 06: VERIFIED** on disposable SQLite and submitted for owner review.

| Validation area                          | Implementation and evidence                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| ---------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Create a grant                           | `app/Http/Requests/Patients/StorePatientBranchAccessRequest.php` only accepts patient_id, branch_id, grant_basis, purpose and expires_at. Patient and destination branch must exist in the trusted bound clinic. Missing and cross-clinic identifiers receive the same field errors without returning parent records. Approved basis/purpose pairs and the 40-character limits are enforced.                                                                                                                                                                          |
| Update                                   | `app/Http/Requests/Patients/UpdatePatientBranchAccessRequest.php` rejects generic amendments, including an empty submission. The approved contract has no editable grant attributes. Use the named revoke action and a fresh authorized grant where applicable.                                                                                                                                                                                                                                                                                                       |
| Revoke                                   | `app/Http/Requests/Patients/RevokePatientBranchAccessRequest.php` resolves the route grant ID within the trusted clinic and accepts only an active row. Missing and foreign grants receive the same response. Actor, timestamp and the transition are server-managed by the future service. Grant lifecycle is not modified by request validation.                                                                                                                                                                                                                    |
| Trusted context and protected attributes | `app/Http/Requests/Patients/PatientBranchAccessRequest.php` requires an active clinic account with effective membership in the bound operating branch of the bound clinic. It rejects all unexpected input, including attempts to supply immutable ID/clinic or server-managed grant/revocation state, actors and timestamps. This is a context precondition, not the later operation-specific grant authorization. Test route placeholders are clinic, branch (operating branch) and grant (numeric ID; looked up within scope).                                     |
| Time and duplicates                      | Offset-bearing ISO timestamps at second precision are checked and normalized to UTC SQL text. Naive, invalid, past and out-of-period values are refused. Registration may omit expiry under the data contract; that validation does not authorize registration-basis issuance or an integration with Table 49. New non-registration expiry must be future and at most 30 days. A still-active, unelapsed duplicate receives a controlled error. Elapsed rows do not block validation; later service reconciliation and the database uniqueness guard remain required. |
| Localization                             | New validation keys and labels in `lang/fa-AF.json` and `lang/ps-AF.json`; English source keys and existing Laravel validation dictionaries reused. Feature tests verified actual English, Dari and Pashto response messages.                                                                                                                                                                                                                                                                                                                                         |

**Verification:** Added `tests/Feature/PatientBranchAccessValidationTest.php` with isolated test-only endpoints. Ran it and the existing `tests/Feature/PatientRequestValidationTest.php`: **12 passed, 390 assertions, 0 failures, exit 0**, against guarded in-memory SQLite. Coverage includes missing/invalid/wrong-clinic IDs, protected/unknown inputs, malformed times, exact 30-day boundary, immutable and terminal requests, advisory duplicates, missing/foreign grant response parity, elapsed history, and empty side effects from request processing. No application routes were registered.

**Stop point:** Step 07 (Service Layer) is awaiting owner approval. Operation-specific authorization, atomic expiry/regrant, signed audit writes, immediate effective revocation and duplicate-race handling are later checkpoints. No existing schema, migrations, permissions, persistent data, patient access behavior or Table 51 work was changed.

### Table 050 - Step 06 accepted and Step 07 transactional service verification (8 December 2026)

**Step 06: OWNER ACCEPTED** on the reported disposable SQLite validation evidence. **Step 07: VERIFIED** for transactional service behavior with test-only authorization. Production view, issue and revoke authority is **BLOCKED pending Step 08**. No Table 49 clinical access enforcement was wired.

| Operation                        | Implementation and evidence                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| -------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Grant and explicit regrant       | `PatientBranchAccessService::grant()` reloads the authenticated active clinic account, resolves the operating and destination branches within the supplied clinic, checks effective memberships and requires the grant Gate. It validates allowed codes and canonical UTC expiry, rejects client-supplied protected inputs, and stamps the authenticated actor, active state and UTC granted_at. Registration-basis issuance remains reserved for separately approved Table 49 integration. An explicit regrant calls the same path and requires fresh authorization; no existing row is reactivated. |
| Expiry and active evaluation     | An elapsed stored-active row is reconciled to expired only within a newly authorized issuance transaction, releasing the partial unique key. The old row remains, and the expiry and replacement issuance are signed together. `hasActiveGrant()` is a database predicate for exact clinic/patient/branch, active state, inclusive start, exclusive expiry and null revocation metadata. It supplies no clinical access permission.                                                                                                                                                                   |
| Scoped retrieval and revocation  | `retrieve()` requires an effective operating-branch membership and the view Gate, and returns metadata only for that clinic/branch. `revoke()` resolves a grant in the clinic and delegates revocation authority for the operating branch and target grant to the revoke Gate. A closed destination does not itself suppress a permitted revocation. Only active records can be revoked. The service sets its authenticated actor and UTC timestamp once, preserving the original grantor and issuance fields. `update()` always rejects generic edits.                                               |
| Atomicity, concurrency and audit | Issuance, expiry reconciliation and revocation use SQLite transactions with retries. The database unique guard remains authoritative; duplicate races and exhausted SQLite contention have controlled error responses. The existing AuditTrail signs both events and allowlisted details in the same transaction. Only grant, clinic, branch and actor identifiers, codes and timestamps are auditable here. No patient names, numbers, dates of birth or clinical data are included.                                                                                                                 |
| Default deny boundary            | The service references named Gates but does not define them. It verifies that each Gate is registered, so operations stay inaccessible in the application. Tests register actor-specific Gates only inside disposable fixtures. Step 08 must supply operation-specific policy; later access integration must require clinical privileges and applicable clinic settings as well as a valid grant.                                                                                                                                                                                                     |

**Files:** Added `app/Services/PatientBranchAccessService.php`, `tests/Feature/PatientBranchAccessServiceTest.php` and `tests/Feature/PatientBranchAccessServiceConcurrencyTest.php`. Shared the unchanged approved basis/purpose mapping between `app/Models/PatientBranchAccess.php` and `app/Http/Requests/Patients/StorePatientBranchAccessRequest.php`. Added a retry message in `lang/fa-AF.json` and `lang/ps-AF.json`.

**Verification:** Final isolated SQLite run passed **47 tests / 1,283 assertions, no failures, exit 0**, covering new service and two-worker tests, migration/integrity, model, validation, and relevant Table 49 schema/service/validation/numbering regressions. The two-worker service test passed independently with **1 test / 14 assertions**: the transactions overlapped, one grant and one valid signed event committed, and the other call was refused. The first combined run exposed a namespace-escaping error in the test worker before it could exercise the service; fixed the harness and reran the regression set. Verified controlled foreign tenant/branch and forged payload denial, distinct granting and revoking actors, retained history, start/expiry boundaries, signed details, and rollback after missing signing keys on grant and revoke. An injected SQLite insert failure after expiry reconciliation restored the old row and removed its pending audit event and details.

**Stop point:** Await approval before Step 08 - Authorization. Production operation permissions, actual clinical access integration, immediate denial on protected patient endpoints and HTTP/UI work remain open. No migrations, permission definitions, persistent records or existing patient access behavior changed. No routes were added. Table 51 remains untouched.

### Table 050 — Written approval and delivery evidence (12 December 2026)

**Owner decision.** The attached _Table 050: Final Approval and Implementation_ brief accepts checkpoint 07 and reaffirms the 12-column SQLite contract. It authorizes additive indexes for both actor foreign keys, scoped grant issuance and audited revocation, and in-memory SQLite fixtures. A regrant requires fresh authorization and a new row. The narrowly scoped home-branch revocation exception permits acting on a known grant ID even without destination-branch membership. It grants no destination read, clinical, or administrative rights.

**Implementation.** The additive `2026_12_08_030000_index_patient_branch_access_actors.php` migration indexes `granted_by` and `revoked_by` independently. The original migration, the 12 columns and their nullability, UTC storage, parent tenant keys, grant uniqueness, and retained history stay as recorded above. The management controller and routes in `routes/patients.php` provide GET and POST at `/clinics/{clinic}/branches/{branch}/patients/{patient}/branch-access` and PATCH at the same path with `/{grant}`. The patient profile links to the Inertia screen for authorized home-branch operators. The screen supports grant-ID search, status filtering, issuance-date sorting, pagination, accessible revocation confirmation, fresh regrant, and history with issuance and revocation metadata. The access policy and service enforce patient, clinic, branch, membership and Gate scope before mutations. Validation masks unavailable destination records. The seed class `SyntheticPatientBranchAccessSeeder` checks the environment, connection, and foreign-key enforcement before any write.

**Patient access boundary.** The shared patient query in `PatientBranchAccessPolicy::clinicalPatients()` preserves the original home-branch row scope. Its conditional cross-branch read and demographic-update path adds an active patient and clinic, eligible destination branch, an enabled clinic setting, and the exact effective grant to existing RBAC. Service-side demographic updates apply the row constraint inside the write transaction. Table 049 registration and lifecycle transitions retain the accepted home-branch workflow. The revocation route stays patient- and tenant-bound, and regrant inserts a separate row. Signed audit entries and grant mutations use the same transaction.

**Activation blocker.** `database/migrations/2026_11_29_020000_create_clinic_settings_table.php:24` hard-codes `CHECK (cross_branch_patient_access_enabled = FALSE)`. `app/Http/Requests/UpdateClinicSettingsRequest.php:20` also rejects writing that flag. The first HTTP fixture run failed in `SyntheticPatientBranchAccessSeeder` with SQLite error 19, `CHECK constraint failed: cross_branch_patient_access_enabled = FALSE`. The fixture was changed to honor the installed schema. The current HTTP suite verifies that a valid grant still fails closed under the disabled setting. Positive cross-branch clinical access and immediate denial after revocation on a previously reachable cross-branch patient endpoint remain unverified. The smallest next change is a separately approved additive migration and a controlled activation workflow for opted-in clinics, followed by enabled-clinic HTTP acceptance. Clinic settings and their application validation remain intact.

**Changed files.** Backend changes cover `PatientBranchAccessController`, `PatientController`, the grant store and revoke requests, the grant model and policy, `PatientBranchAccessService`, `PatientService`, and `routes/patients.php`. Frontend changes cover `clinic/patients/branch-access.tsx`, `clinic/patients/show.tsx`, and `lang/{fa-AF,ps-AF}.json`. Verification changes cover the additive migration, synthetic seeder, grant HTTP, authorization and schema tests, and the grant React test with its test-only DOM dependency.

**Evidence and tracker.** Checkpoints 02–07 have recorded written owner approval or acceptance. Verification evidence is recorded for 20 of 24 checkpoints (01–07, 09–20, and 22). Recent verification covers the current SQLite roles and authorization refusals, signed audit and rollback, HTTP workflow, queried history controls, English LTR and Dari/Pashto RTL rendering, creation, revocation, and fresh regrant. Checkpoint 08 remains partial due to the activation constraint. Checkpoint 21 is proposed N/A because the approved scope contains no export audience or format. Checkpoint 23 remains partial and 24 remains open pending activation evidence and owner acceptance. No persistent migration, seed, or permission assignment ran. Table 051 remains untouched.

| Command                                                                                                                                                 | Result                                                                                                                                                                                                          |
| ------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `php vendor/bin/phpunit --do-not-cache-result` with explicit `tests/Feature/Patient*.php`, `BranchTest.php`, and `ClinicAccessAcceptanceTest.php` paths | 84 passed, 1,842 assertions, exit 0. Explicit selection avoids unrelated discovery warnings in `UserListingTest`.                                                                                               |
| `vp test run tests/frontend/patient-branch-access.test.tsx tests/frontend/patients.test.tsx`                                                            | 9 passed, exit 0, including simulated revocation confirmation and cancellation and fresh-grant submission.                                                                                                      |
| `npm run build`                                                                                                                                         | Exit 0. Vite reported an optional font fallback dependency warning.                                                                                                                                             |
| `npm run types:check` and targeted `vp lint`                                                                                                            | Exit 0 for TypeScript and the changed React screen, profile, and grant test.                                                                                                                                    |
| Targeted `php vendor/bin/phpstan analyse --no-progress --memory-limit=512M`                                                                             | Exit 0 for the Table 050 controller, mutation requests, policy, model, service, actor-index migration, and fixture seeder.                                                                                      |
| Same PHPStan command for `PatientController.php` and `PatientService.php`                                                                               | Exit 1 with 20 findings in existing Table 049 code, including Eloquent property inference, connection interface methods, and missing array value types. The patient and branch runtime regression suite passed. |
| `npm run check`                                                                                                                                         | Exit 1 for formatting in 55 files, including the shared tracker. The Table 050 React, locale, and test files are outside the reported formatting failures.                                                      |

### Table 050 — Cross-branch activation and SQLite acceptance (12 December 2026)

The owner’s _Table 050 Final Blocker Resolution and Acceptance_ brief approves the additive clinic setting migration and updates through the existing platform clinic-settings policy. This supersedes the activation blocker above. The existing View and Manage Clinic Settings permissions, authentication, selected clinic route binding, and closed-clinic rejection govern the settings screen and update route. Platform-authorized management applies to the selected clinic. Clinic-scoped users and view-only operators cannot modify it. Requests cannot substitute a different clinic ID or disable the grant requirement.

The additive `2026_12_08_040000_allow_clinic_cross_branch_patient_access.php` migration changes only the allowed values of `clinic_settings.cross_branch_patient_access_enabled` to Boolean false or true. The SQLite rebuild copies rows using the existing column definitions, preserves indexes, triggers, and the identity sequence, and keeps foreign keys enabled. Rollback restores the original CHECK and refuses to proceed while any clinic has enabled the setting. The earlier migrations and the Table 050 12-column schema and actor indexes remain intact.

The authorized settings form confirms both directions, provides localized explanatory text and error feedback, and returns the existing success toast. Each actual setting change records a signed event and signed before/after values in the same transaction. An injected audit-detail failure reverses both the settings write and the audit event. The other clinic’s setting stays false in the isolation test.

In the disposable enabled-clinic HTTP acceptance test, an authorized member with an exact effective grant opened the patient profile and editor and updated demographics. Disabling the clinic setting denied the next request while preserving home access and grant history. Re-enabling allowed the still-valid grant. The same authenticated clinical session then lost profile, editor, and update access immediately after audited revocation and regained eligibility only after an explicit new grant. The suite also checks expiry, future start, destination, patient, clinic, membership, actor and branch state, and missing permissions. Home-branch registration and lifecycle rules retain the accepted Table 049 boundaries.

Changed files for this phase include the clinic settings migration, request, model, service and React screen, the Dari and Pashto dictionaries, and the Table 049 patient controller, model and service for scoped type corrections. Test changes cover clinic settings access, migration round trips, the clinical HTTP lifecycle, and the settings React workflow.

| Verification                                                                                                                                     | Result                                                                                                                                                                                                   |
| ------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `php vendor/bin/phpunit --do-not-cache-result` with explicit patient, clinic settings/access, branch, role and audit test paths                  | 135 passed, 2,736 assertions. SQLite schema replay and rollback tests retain data, triggers, indexes, foreign keys and the identity sequence, reject invalid Boolean values, and refuse unsafe rollback. |
| `vp test run tests/frontend/clinic-cross-branch-setting.test.tsx tests/frontend/patient-branch-access.test.tsx tests/frontend/patients.test.tsx` | 14 passed. Includes confirmation and cancellation in both setting directions, permission-based control visibility, locale directions, and grant/regrant and revocation interactions.                     |
| Native Chrome in a private window against a separate loopback SQLite fixture                                                                     | Confirmed enable and disable prompts and save feedback in English. Visually verified English LTR and Dari/Pashto RTL settings layouts. Clinical workflow acceptance used the Laravel HTTP suite.         |
| `npm run types:check`, scoped `vp lint`, and `npm run build`                                                                                     | Passed. The repository uses Oxlint for the frontend lint check. Build emitted the optional font-fallback notice.                                                                                         |
| Targeted Laravel Pint and level-7 PHPStan for Table 049, Table 050, and the setting changes                                                      | Passed with zero PHPStan errors. The earlier 20 patient controller/service findings were resolved with precise model and array types and explicit SQLite connection narrowing.                           |
| Final focused rerun after the settings service type correction                                                                                   | 11 passed, 252 assertions across clinic settings, SQLite rollback, and the clinical HTTP lifecycle.                                                                                                      |
| `npm run check`                                                                                                                                  | The same 55 repository-wide formatting findings remain, including the shared historical tracker and unrelated modules. The changed React files passed scoped formatting and lint.                        |

**Checkpoint totals.** 22 of 24 checkpoints verified (91.7%). Checkpoint 21 is N/A because exports are outside the approved scope. This leaves 22 of 23 applicable checkpoints verified (95.7%). Checkpoints 08 and 23 now have enabled-clinic SQLite evidence. Checkpoint 24 remains open for owner acceptance of the completed evidence. PostgreSQL execution was outside this SQLite acceptance run. All writes were to disposable databases. Table 051 remains untouched.

### Table 050 — Final owner acceptance and closure (12 December 2026)

The owner’s written _Table 050 Final Owner Acceptance and Closure_ approves checkpoint 24 and closes `patient_branch_access` within the approved SQLite scope. The owner accepted the schema, tenant and branch authorization, signed transactional audit, grant/revocation/regrant lifecycle, clinic settings, localized React workflows, and Table 049 home-branch compatibility documented above. The existing test and browser evidence is accepted as recorded. The 135-test regression and 11-test focused rerun remain separate results.

**Final checkpoint totals.** Checkpoint 24 is **owner accepted**. All **23 of 23 applicable checkpoints (100%)** are complete, or **23 of 24 total (95.8%)**, with **zero applicable checkpoints pending**. Checkpoint 21 (exports) is N/A in the approved scope. Native PostgreSQL verification is deferred and unverified. Production deployment is deferred.

**Separate technical debt.** The owner accepts the documented pre-existing 55 formatting findings from `npm run check` for Table 050 closure. These findings remain for a separate repository-wide quality-maintenance task. Scoped checks and build evidence above retain their recorded results.

**Complete changed-file inventory across the Table 050 implementation and closure**

| Area                          | Files                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| ----------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Database                      | `database/migrations/2026_12_08_010000_add_patient_clinic_identity_index.php`, `database/migrations/2026_12_08_020000_create_patient_branch_access_table.php`, `database/migrations/2026_12_08_030000_index_patient_branch_access_actors.php`, `database/migrations/2026_12_08_040000_allow_clinic_cross_branch_patient_access.php`, `database/factories/PatientBranchAccessFactory.php`, `database/seeders/SyntheticPatientBranchAccessSeeder.php` |
| Authorization and application | `app/Models/{PatientBranchAccess,Patient,ClinicSetting,Permission}.php`, `app/Policies/PatientBranchAccessPolicy.php`, `app/Providers/AppServiceProvider.php`, `config/permissions.php`, `app/Services/PatientBranchAccessService.php`, `app/Services/Patients/PatientService.php`, `app/Services/Clinics/ClinicSettingsService.php`                                                                                                                |
| HTTP and validation           | `app/Http/Controllers/Clinic/{PatientController,PatientBranchAccessController}.php`, `app/Http/Requests/Patients/{PatientBranchAccessRequest,StorePatientBranchAccessRequest,UpdatePatientBranchAccessRequest,RevokePatientBranchAccessRequest}.php`, `app/Http/Requests/UpdateClinicSettingsRequest.php`, `routes/patients.php`                                                                                                                    |
| Frontend and localization     | `resources/js/pages/clinic/patients/{branch-access,show}.tsx`, `resources/js/pages/platform/tenants/clinic-settings/show.tsx`, `lang/{fa-AF,ps-AF}.json`                                                                                                                                                                                                                                                                                            |
| Verification                  | `tests/Feature/PatientBranchAccess{Authorization,Http,Model,Permission,Schema,ServiceConcurrency,Service,Validation}Test.php`, `tests/Feature/{ClinicCrossBranchSetting,ClinicSettings,ClinicSettingsAccess,PatientSchema}Test.php`, `tests/frontend/{clinic-cross-branch-setting,patient-branch-access}.test.tsx`, `package.json`, `package-lock.json`                                                                                             |
| Tracker                       | `docs/reviews/Dental-MIS-v5.1-CRUD-inspection.md`                                                                                                                                                                                                                                                                                                                                                                                                   |

Closure changed the tracker only. No runtime verification was repeated and no application, permissions, or persistent data changed during closure.

## Table 051 — patient_access_events: Section 02 approval and Section 03 migration (12 December 2026)

### Section 01 — owner-reviewed inspection

The owner states that the Section 01 inspection was delivered and reviewed. Its findings are not recorded elsewhere in this tracker.

### Section 02 — written architecture approval

The owner's _Table 051 Section 02 Written Owner Approval_ (12 December 2026) approves:

- **Schema:** nine required columns `id, clinic_id, branch_id, patient_id, user_id, action, result, purpose, occurred_at`; no timestamps, soft delete, signature, request identity or metadata columns.
- **Keys and retention:** clinic and user foreign keys and composite tenant keys to `clinic_branches` and `patients`, all restrictive; history survives inactive parents. The user key alone is not authorization.
- **Indexes:** `(clinic_id, patient_id, occurred_at)`, `(clinic_id, branch_id, occurred_at)`, `(clinic_id, user_id, occurred_at)`; no uniqueness.
- **Lifecycle:** append-only; no update, delete, soft delete, restore, replace or modifying upsert. Database triggers do not protect against someone who can drop schema objects or edit the database file.
- **Rollback:** allowed only for an empty table.
- **Vocabulary:** `patient_viewed`/`patient_record_view`, `patient_editor_opened`/`patient_record_edit`, `patient_demographics_updated`/`patient_demographics_update`; results `allowed`, `denied`; all server-controlled.
- **Scope:** profile access, editor access, demographic update. Denials are recorded only with safely established references, otherwise the existing security audit applies. No list-browsing events.
- **Retry:** one event per decision per request; no deduplication by values; no idempotency column.
- **Signed audit:** one linked signed record per event, same transaction, no new signing system.
- **Failure:** fail closed for authorized reads and writes; a denial stays a denial if recording fails.
- **Privacy:** identifiers, codes and UTC times only.
- **Authorization:** Tables 049 and 050 rules unchanged; no new roles or permissions; only an internal service writes events.
- **Checkpoints:** 01-10, 17-19 and 22-24 applicable; 20 conditional; 11-16 and 21 N/A.

### Section 03 — migration and integrity (SQLite)

**What existed already.** The migration `database/migrations/2026_12_08_050000_create_patient_access_events_table.php` and `tests/Feature/PatientAccessEventSchemaTest.php` were present, untracked, when this work started. They were reviewed and kept, not rebuilt.

**Already applied to the development database.** The table, its three indexes and three triggers exist there (migration batch 70), identical to the file, with 0 rows. This execution did not apply it and did not edit it. The brief did not include approval for a persistent migration, so the owner should confirm this deployment.

**Schema:** `id INTEGER PRIMARY KEY AUTOINCREMENT` (positive), four `INTEGER` references, `action`, `result`, `purpose` `VARCHAR(40)`, `occurred_at TEXT` as UTC `YYYY-MM-DD HH:MM:SS`; all `NOT NULL`. Length is bounded by the closed vocabularies, because SQLite does not enforce `VARCHAR` length.

**Foreign keys (ON UPDATE/DELETE RESTRICT):** `clinic_id → clinics(id)`; `user_id → users(id)`; `(clinic_id, branch_id) → clinic_branches(clinic_id, id)`; `(clinic_id, patient_id) → patients(clinic_id, id)`.

**Indexes:** the three approved timeline indexes, confirmed used by the query planner.

**Append-only:** `BEFORE UPDATE` and `BEFORE DELETE` triggers abort; a `BEFORE INSERT` trigger aborts when the id already exists, so `REPLACE`, `INSERT OR REPLACE` (by `id` or `rowid`) and upsert fail with `recursive_triggers` both off and on.

**Rollback:** `down()` refuses with "Cannot drop patient access events containing evidentiary records." and keeps rows, indexes and triggers; empty rollback and reapply succeed; parent schemas are unchanged.

**SQLite only:** the migration refuses other drivers and disabled foreign keys, as Table 050 does. It will stop a PostgreSQL migrate run until a native version is approved.

**Changed in this execution:** the test file only (removed a debugging `dump`; a `'now'` timestamp is refused by SQLite with `HY000`, not `23000`, and is now asserted as such; added `UPDATE OR REPLACE`), and this tracker.

**Dependencies:** clinics, clinic_branches (Table 29), users, patients (Table 49 closed) and Table 050 (closed) have recorded owner acceptance. Parent keys: `clinic_branches(clinic_id, id)` and `patients(clinic_id, id)`.

**Test evidence** (in-memory SQLite, `DB_DATABASE=:memory:`):

| Run                                                                                              | Result                                              |
| ------------------------------------------------------------------------------------------------ | --------------------------------------------------- |
| `vendor/bin/phpunit` Table 051 schema and integrity                                              | 6 tests, 244 assertions, passed                     |
| Table 050 (`PatientBranchAccess*`, `ClinicCrossBranchSetting`)                                   | 38 tests, 937 assertions, passed                    |
| Table 049 (patient numbering, validation, schema, service)                                       | 24 tests, 668 assertions, passed                    |
| Parents (clinic, branch, clinic settings, user guard and listing)                                | 51 tests, 857 assertions, passed                    |
| Protected records (audit, master-data audit, subscription events, permission guard, soft delete) | 26 tests, 280 assertions, passed                    |
| Full suite                                                                                       | 1012 tests, 15,405 assertions, **2 errors** (below) |
| Pint and PHPStan level 7 on the migration and test                                               | passed                                              |

**Full-suite errors, outside Table 051:** `UserScopeAuthorizationTest::test_every_ability_is_refused_even_when_listed_everywhere` (two data sets) calls every ability without arguments; `PatientBranchAccessPolicy::viewAny()` requires the operating branch and throws `ArgumentCountError` instead of refusing. No access is granted. This belongs to closed Table 050 code and was not changed.

### Official table plan

The plan card lists "Index: clinic_id, branch_id, patient_id, user_id". Every access must be clinic-scoped, and the three approved indexes cover clinic, patient, branch and actor lookups under a clinic. The only reference without a leading index is `user_id → users(id)`, which matters only when a user row is deleted or its id changed; both are blocked. No index was added. The card also asks for model, factory and seed data (Section 04 onward).

### Checkpoints

| Checkpoint              | Status                                                                |
| ----------------------- | --------------------------------------------------------------------- |
| 01 Inspect              | Verified (owner-reviewed)                                             |
| 02 Approve schema       | Verified (written approval)                                           |
| 03 Migration            | Verified on SQLite                                                    |
| 05 DB integrity         | Verified on SQLite for the database layer                             |
| 04, 06-10, 17-20, 22-24 | Not started (the schema tests are partial evidence for 18, 19 and 22) |
| 11-16, 21               | N/A                                                                   |

**Outstanding:** confirm the development deployment; owner review of Section 03; model, validation, service, authorization, signed audit and HTTP integration; PostgreSQL.

### Table 050 follow-up — grant abilities refuse without context (12 December 2026)

Owner reply: **"Fix them"**. `PatientBranchAccessPolicy` `viewAny`, `create` and `revoke` now return false when called without the branch or records they act on, instead of throwing `ArgumentCountError`. Decisions for calls with a branch are unchanged; no permission changed. Full suite: 1012 tests, 15,409 assertions, all passed (this clears the 2 errors recorded above). Pint and PHPStan pass on the policy. No commit.

### Table 051 — Section 04: model and factory (12 December 2026)

Owner reply: **"Start Section 04"** (also taken as acceptance to proceed past Section 03). Added `PatientAccessEvent` model (no mass assignment, UTC immutable time, enum casts, clinic-scoped branch and patient relations, updates and deletes refused), enums `PatientAccessAction` (with its one purpose), `PatientAccessPurpose`, `PatientAccessResult`, `PatientAccessEventFactory` (in-memory SQLite only) and `tests/Feature/PatientAccessEventModelTest.php`. No seeder: a seeded event could never be removed; the plan card's seed data needs an explicit owner request. No service, route, permission, screen or migration changed; the development journal stays empty.

**Run:** model and schema tests 10 tests passed (model 4 tests, 70 assertions); full suite 1016 tests passed; Pint and PHPStan pass on the new files.

**Checkpoints:** 04 Model verified on SQLite, pending owner acceptance. Next: validation, internal recording service, authorization, signed audit, HTTP integration.

### Table 051 — Section 05: validation, recording service and signed audit link (12 December 2026)

Owner reply: **"Start Section 05"**.

**Added:** `app/Services/Patients/PatientAccessJournal.php` and `tests/Feature/PatientAccessJournalTest.php`. No route, controller, permission, screen or migration changed. Nothing calls the service yet.

- **Input:** clinic, branch and patient IDs, and typed action and result. The actor is the signed-in account; purpose and UTC time are set by the server. There is no HTTP input, so no form request.
- **References:** clinic account with a membership (any status) in the clinic; branch and patient in that clinic. An `allowed` event also needs a membership in effect for the branch. A denial whose references cannot be established stores nothing (existing security audit applies).
- **Signed audit:** pulled forward from the later audit step, because Section 02 forbids committing an event without its signed record. One `patient_access_event.recorded` entry in `audit_logs`, linked by event ID, with signed identifier, code and time changes, in the same transaction. No new signing system or column.
- **Retry:** one event per decision per request; a rolled-back event is written again; no deduplication across requests.
- **Failure:** an unrecorded `allowed` decision throws; an unrecorded denial returns null and logs clinic ID, action and exception class only.

**Run:** service tests 8 tests, 494 assertions; full suite 1024 tests, 15,973 assertions, all passed; Pint and PHPStan pass on both files.

**Checkpoints:** 06 Validation and 07 Service verified on SQLite, pending owner acceptance. 09 Audit has partial evidence until the patient endpoints use the service.

**Still open:** permission and patient-level authorization (08); calling the service from profile view, editor and demographic update, with denials recorded outside any transaction that rolls back (10, 18); localized failure message (20); PostgreSQL.

### Table 051 — Section 06: authorization and patient endpoint integration (12 December 2026)

Owner reply: **"Start Section 06"**.

- **Profile view and editor:** `PatientController` records `allowed` after the existing permission and row-scope checks and before returning patient data.
- **Demographic update:** change, event and signed record share one transaction; a successful no-op update is also recorded.
- **Refusals:** `RecordRefusedPatientAccess` (web group, outside route checks and transactions) records `denied` for 403, 404 and the closed-record refusal on these three routes, without changing the response. The journal drops anything it cannot tie to the signed-in user's clinic. Field validation errors are not recorded.
- **Failure:** an allowed access that cannot be recorded discloses and changes nothing; view and editor return to the registry, update returns to the editor, with a translated message (Dari and Pashto wording needs native review).
- **Not journalled:** registry, branch list, registration, status changes, grant management.
- **Authorization:** existing permissions, branch membership and grant row scope unchanged; no new role, permission or journal route.

**Run:** HTTP tests 6 tests, 106 assertions; full suite 1030 tests, 16,079 assertions, all passed; Pint and PHPStan pass on the middleware, controller and new test. `bootstrap/app.php` (two lines added) keeps its earlier Pint findings and a reference to a missing `BlockCountryMutationsAndExports` class, both present before this work.

**Not verified:** no browser run of the failure message. PostgreSQL not implemented.

**Checkpoints:** 08 Authorization, 09 Audit, 10 HTTP, 17 Create, 18 Update, 19 Delete/restore (refusal), 20 Localization and 22 Automated tests verified on SQLite, pending owner acceptance. Remaining: 23 Acceptance tests and 24 Close.

### Table 051 — Checkpoint 23: acceptance testing (12 December 2026)

Owner reply: **"Run acceptance"**. A second copy of the app served a new, disposable SQLite database with synthetic clinics and accounts, driven in a browser. The development database was not written (same patient, event, audit and user counts before and after).

| Scenario                                                                                          | Result                                                               |
| ------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| Profile, editor, update, no-op update by permitted staff                                          | One `allowed` event per request                                      |
| Registry browsing                                                                                 | No event                                                             |
| Branch with no grant (404); closed record editor (403); viewer without sensitive permission (403) | One `denied` event each, response unchanged                          |
| Another clinic's user; foreign patient through own branch                                         | 403 / 404, nothing stored                                            |
| Membership revoked while signed in                                                                | Next request refused (403) and recorded as `denied`                  |
| Recording forced to fail on view, editor and update                                               | No data disclosed, nothing changed, message shown (English and Dari) |
| Stored events                                                                                     | 16 of 16 have a verifying signed record with matching values         |
| `UPDATE`, `DELETE`, `REPLACE`, `INSERT OR REPLACE`, populated rollback                            | Refused, rows unchanged                                              |
| Journal routes                                                                                    | None                                                                 |
| Server log                                                                                        | Only the five forced failures, without patient data                  |

**Correction to Section 06:** a failed update returns to the editor with the typed text only if recording works again by then. While it keeps failing, reopening the editor is also refused and the user lands on the registry with the message; the change is not saved and must be typed again.

**Not covered in the browser:** Pashto display, cross-branch grant allow/revoke (automated tests cover it), concurrent writes. PostgreSQL not implemented.

**Checkpoint 23:** verified on SQLite, pending owner acceptance. Remaining: 24 Close.

### Table 051 — Final owner acceptance and closure (12 December 2026)

Owner reply: **"Accept and close"**.

**Status: COMPLETE — OWNER ACCEPTED (SQLite).** 17 of 17 applicable checkpoints (01-10, 17-20, 22-24); 11-16 and 21 N/A (no screen, listing, search, sorting, filtering, pagination or export for the journal). Checkpoint 24 (Close) accepted.

**Final evidence:** full suite 1030 tests, 16,079 assertions, passed; browser acceptance as recorded under checkpoint 23.

**Open beyond this closure:** PostgreSQL migration and verification; no seed data (events could never be removed); Pashto and Dari wording of the failure message needs native review; no explicit owner confirmation is recorded for the earlier application of the Table 051 migration to the development database; nothing committed.

Table 052 `patient_communication_methods` has not been started.

### Table 052 `patient_communication_methods` — Step 3: schema, model and factory (12 December 2026)

Owner approval of Step 2 ("Approve as recommended"): [patients-052-step2-approval-2026-12-12.md](patients-052-step2-approval-2026-12-12.md).

**Added (new files only):** migration `2026_12_12_000000_create_patient_communication_methods_table.php` (SQLite only), `PatientCommunicationType` enum, `PatientCommunicationMethod` model (values hidden, no mass assignment, soft delete), `PatientCommunicationMethodFactory`, `PatientCommunicationMethodSchemaTest`. No existing file other than this report changed.

**Database guards:** restrictive composite tenant key to `patients(clinic_id, id)`; type and length CHECKs; one live value and one live primary per patient and type; owner columns immutable; deceased and merged patients read-only; hard delete and replacement refused; populated rollback refused.

**Verification (in-memory SQLite):** new schema test 7 tests / 85 assertions; with PatientSchema, PatientBranchAccessSchema, PatientAccessEventSchema and PatientService: 33 tests / 899 assertions, all passed. Pint passed; PHPStan passed on the model, enum and factory. Full suite not run.

**Checkpoints:** 03 Migration, 04 Model and 05 DB integrity verified on SQLite, pending owner acceptance. Seed data: factory only, no seeder. Migration NOT applied to the development database. PostgreSQL not implemented.

**Remaining:** validation, service and normalisation, authorization, signed audit, HTTP, listing/search/pagination, React screen, localization, acceptance testing, close.

### Table 052 — Steps 06-09: validation, service, authorization and signed audit (12 December 2026)

Owner reply: **"Accept and continue"** (accepts checkpoints 03, 04 and 05 and starts the service).

**Added (new files only):** `PatientCommunicationValue` (normalisation; Eastern Arabic digits stored as ASCII), `PatientCommunicationMethodRequest`, `PatientCommunicationMethodService` (create, update, remove, restore, visible), `PatientCommunicationMethodServiceTest`; model property annotations. No existing file other than this report changed; no new permission.

**Rules:** viewing needs `clinic.patients.view` and `clinic.patients.view_sensitive`; changes also need `clinic.patients.update`, in a branch that can clinically reach the patient. Deceased and merged patients are read-only. Choosing a new primary demotes the old one. Removal clears primary, so a restore cannot displace the current one. A changed value clears `verified_at`. Audit actions `patient_communication_method.created/updated/removed/restored` record patient id, type, operating branch and changed field names, never values.

**Verification (in-memory SQLite):** full suite 1054 tests, 16,561 assertions, passed; the two Table 052 files re-run after formatting. Pint and PHPStan passed on the new files.

**Checkpoints:** 06 Validation, 07 Service, 08 Authorization and 09 Audit verified on SQLite at service level, pending owner acceptance. Remaining: 10 HTTP, 11-15 listing/search/sorting/filtering/pagination, 16-19 React screen and actions, 20 Localization (the new messages have no Dari or Pashto yet), 22-24. Migration still NOT applied to the development database.

### Table 052 — Steps 10-20: HTTP, listing and React screen (12 December 2026)

Owner reply: **"Accept, build screen"** (accepts checkpoints 06-09).

**Added:** `PatientCommunicationMethodController`, `PatientCommunicationMethodList`, four routes under `patients/{patient}/contact-methods`, `resources/js/components/patients/contact-methods.tsx`, `PatientCommunicationMethodHttpTest`, `patient-contact-methods.test.tsx`. **Changed:** `routes/patients.php`, `PatientController` (profile page passes the list to sensitive-data readers), `patients/show.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`.

**Behaviour:** panel on the patient profile; add, edit, remove, restore; search on the normalised value; filter by type and removed; sort by type or date added; 10 per page. Each change commits together with its access journal event (`patient_demographics_updated`) and signed audit record. No exports.

**Verification:** full backend suite 1059 tests, 16,755 assertions, passed (in-memory SQLite). TypeScript, Pint, PHPStan and production build passed. Frontend suite 204 of 207 passed; the 3 failures are in `clinic-settings.test.tsx`, whose page has an uncommitted change not made in this work. Browser, disposable SQLite with synthetic data: add, duplicate refusal (Eastern vs ASCII digits), remove, show removed, restore in English; panel rendering RTL in Dari and Pashto, Pashto at 375 px without horizontal overflow; no console errors. Edit, pagination and access-denied screens were not exercised in the browser (covered by automated tests). The browser run found the filter controls staying checked after a redirect; fixed, rebuilt and type-checked, not re-checked in the browser.

**Notes:** search terms travel in the address (`contact_q`), as the registry's name search does. New Dari and Pashto wording needs native review. Migration still NOT applied to the development database, so the profile page of the development instance will fail for sensitive-data readers until it is migrated.

**Checkpoints:** 10-18, 20 and 22 verified on SQLite, pending owner acceptance; 19 verified (soft delete and restore); 21 not applicable (no export). Remaining: 23 Acceptance tests, 24 Close.

### Table 052 — migration applied to the development database (12 December 2026)

Owner reply: **"Back up and migrate"**. Backup `database/database.sqlite.before-052-20261212-101211` (SQLite backup API, integrity ok, 95 tables, row counts matching) was taken first. Only `2026_12_12_000000_create_patient_communication_methods_table` was pending and was applied by path. No seeder ran. PostgreSQL not touched. This supersedes the earlier "NOT applied" notes for Table 052.
