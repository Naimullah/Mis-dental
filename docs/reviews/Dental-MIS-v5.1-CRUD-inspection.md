# Dental MIS v5.1 — CRUD and development inspection

## Table 01 — locales (3 December 2026)

Inspection only. This entry distinguishes current evidence from the historical P01 review. No application file, migration, or persistent record changed.

### A. Schema

| Field | Migration intent | Applied SQLite |
|---|---|---|
| code | VARCHAR(20), required, primary key | VARCHAR, NOT NULL, PK |
| english_name | VARCHAR(100), required | VARCHAR, NOT NULL |
| text_direction | VARCHAR(3), required; application LTR/RTL | VARCHAR, NOT NULL |
| is_active | BOOLEAN, required, default true | TINYINT(1), NOT NULL, default 1 |
| native_name | VARCHAR(120), optional | Nullable VARCHAR |
| default_calendar_code | VARCHAR(32) on PostgreSQL, optional | Nullable VARCHAR |
| default_numbering_system_code | VARCHAR(32) on PostgreSQL, optional | Nullable VARCHAR |

- Migration ledger: create table batch 3, v5.1 extension batch 4, presentation-width migration batch 5. Width migration deliberately does not rebuild SQLite. The extension's review authorization is not final schema acceptance.
- Primary key supplies the only unique index. No outgoing FK, secondary index, table CHECK or table-owned trigger was observed. SQLite declarations do not enforce length, allowed direction, boolean domain or presentation-code membership. Eloquent protects code changes; incoming FKs restrict referenced identities, but unreferenced direct SQL writes are not equivalently protected.
- Read-only workspace SQLite: five rows, all active; integrity check OK, FK check empty. Found 24 incoming FKs to locales.code, all restrictive on update and delete. Examples: users, clinics and branches, country locales, translations and tutorials.
- LocaleSeeder exists and is covered by tests. No dedicated locale factory was found. Creation of a language row does not itself supply interface translations.

### B. CRUD

| Operation | Backend | Frontend | Authorization | Audit | Testing | Overall status |
|---|---|---|---|---|---|---|
| Create | Validated supported codes, duplicate protection, transactional persistence | Form exists; interactive submission not reverified | Shared authenticated master-data gate; no locale-specific write gate | Signed creation event | Schema, service, HTTP and audit suite | PARTIALLY IMPLEMENTED |
| Read | Paginated list and internal single-record retrieval; no public show route | List rendered historically | Shared gate; language switch is separate | No read-event requirement evidenced | HTTP list, search and query tests | VERIFIED for existing list/retrieval contract |
| Update | Validated immutable code, activation/deactivation and fallback/default protections | Edit/status controls exist; browser paths unverified | Shared gate; service does not independently authorize an actor | Signed successful writes; no locale field diffs passed by the service | Service, HTTP and presentation tests | PARTIALLY IMPLEMENTED |
| Delete | No delete route or service operation. Dependent rows restrict deletes; no blanket database delete guard | No delete action | HTTP delete denied under tested routes | No deletion event expected from current routes | HTTP absence and dependent integrity evidence | AWAITING APPROVAL of no-delete contract |

### C. Development checkpoints

| Step | Checkpoint | Status | Evidence | Remaining issue | Required action |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Current migration, ledger, model, route, controller, service and page reconciled | None | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Review-authorized extension; read-only FK inventory | No final schema decision found | L01 |
| 03 | Migration | VERIFIED | Ledger batches 3–5; fresh disposable SQLite suite passed | PostgreSQL behavior not tested here | L07 if required |
| 04 | Model | VERIFIED | LocaleSchemaTest exercises identity, mapping and casts | None for current model | — |
| 05 | Database tests | PARTIALLY IMPLEMENTED | PK, constraints exercised by LocaleSchemaTest; workspace FK check empty | Database lacks app-equivalent domain/identity checks | L01 |
| 06 | Validation | VERIFIED | LocaleSchemaTest, LocaleFieldsTest and LocaleHttpTest cover supported codes, duplicate/immutable code, text and optional values | Browser error copy not checked | L04 |
| 07 | Service | VERIFIED | LocaleServiceTest and LocaleFieldsTest exercise transaction-backed maintenance and fallback | No generic delete operation | L01 |
| 08 | Authorization | PARTIALLY IMPLEMENTED | LocaleHttpTest verifies guest/default denial and production switch behavior | Shared gate; no independent service authorization | L02 |
| 09 | Audit | PARTIALLY IMPLEMENTED | MasterDataAuditTest covers locale creation events; service invokes audit within its write transaction | Locale-specific diff/refusal policy and rollback proof not established | L03 |
| 10 | Controller/routes | VERIFIED | LocaleHttpTest exercises list, store, update, status and missing delete | None for current routes | — |
| 11 | Listing | VERIFIED | HTTP list projects seven fields and options | None | — |
| 12 | Search | VERIFIED | LocaleHttpTest exercises search and filters | None for current contract | — |
| 13 | Sorting | VERIFIED | LocaleQueryTest covers allowlist, fallback and tie-breaking | None | — |
| 14 | Filtering | VERIFIED | LocaleHttpTest covers direction/status filtering | None for current contract | — |
| 15 | Pagination | VERIFIED | LocaleQuery server paginator and tested HTTP pagination metadata | Interactive navigation not rechecked | L04 |
| 16 | React interface | PARTIALLY IMPLEMENTED | Historical list rendering and browser observation; forms present | Create/edit/status, empty/error states not walked end to end | L04 |
| 17 | Sidebar | VERIFIED | Historical app-sidebar test covers link visibility with and without access | Not rerun | — |
| 18 | Multilingual | PARTIALLY IMPLEMENTED | LocaleFieldsTest covers locale availability/fallback; historical Dari/Pashto RTL list checks | Full English/Dari/Pashto form and RTL interaction evidence missing | L04 |
| 19 | Reports | AWAITING APPROVAL | Existing PDF/XLSX endpoints covered by LocaleHttpTest | No recorded approval for report audience; endpoints use shared gate | L05 |
| 20 | Backend testing | VERIFIED | 64 tests, 1,128 assertions passed across LocaleSchema, LocaleService, LocaleHttp, LocaleQuery, LocaleFields and MasterDataAudit tests | Additional policy-specific regressions after decisions | L01–L03 |
| 21 | Frontend testing | PARTIALLY IMPLEMENTED | Historical list/static rendering and sidebar tests in P01 review | Form submissions, failures and status changes unverified in browser | L04 |
| 22 | Database acceptance | VERIFIED | Disposable SQLite only: testing environment, no config cache, PDO SQLite and main database file empty before refresh, as asserted in LocaleSchemaTest | PostgreSQL is not covered by this result | L07 if required |
| 23 | Final approval | AWAITING APPROVAL | No final acceptance record found | Owner sign-off outstanding | L06 |

### D. Remaining work

| ID | Remaining issue | Required task | Priority | Dependency | Approval required |
|---|---|---|---|---|---|
| L01 | Final schema, direct-write invariants and deletion policy unresolved | Confirm seven columns, code FK target, no-delete/deactivation policy, and whether DB checks are required; preflight existing records before any change | High | Referencing tables | Yes |
| L02 | Shared access gate and service trust boundary | Confirm intended reader/writer roles and whether to split gates or require actor authorization in the service | High | P03 | Yes |
| L03 | Incomplete locale-specific audit evidence | Decide diff and refused-event policy; verify create/edit/status attribution and locale rollback using disposable SQLite | Medium | Audit policy and audit detail storage | Yes for policy changes |
| L04 | Incomplete interactive evidence | Verify create/edit/status, duplicate/validation/access errors, and English LTR/Dari and Pashto RTL on isolated data | Medium | Disposable test app | No policy change |
| L05 | Existing exports have no documented sign-off | Confirm permitted audience and formats; do not broaden access | High | L02 | Yes |
| L06 | Final acceptance absent | Review the evidence and remaining limits and obtain written acceptance | High | Approved scope verified | Yes |
| L07 | Prior P01 review noted PostgreSQL gap | If retained as a release requirement, use approved disposable PostgreSQL; do not treat SQLite as parity | Medium | Owner-provided target | Yes |

### E. Completion

**14 of 23 verified (60.9%)**; 6 partially implemented; 3 awaiting approval; 0 implemented–unverified, failed, missing, blocked or approved non-applicable. CRUD is partial overall; final acceptance is pending. Recommended order after approval: confirm schema/access/export contracts, close audit evidence, verify interactive flows, and request final acceptance. The 25-table completion percentage is not yet calculable. Table 02 has not been inspected in this pass.

## Table 02 — permissions (3 December 2026)

Inspection only. The existing final owner acceptance in the P03.01 review is limited to SQLite. The earlier review counted a separate CRUD checkpoint; this report assesses CRUD separately and uses exactly 23 checkpoints.

### A. Schema

| Field | Accepted contract | Read-only workspace SQLite |
|---|---|---|
| id | Required generated integer identity, primary key | INTEGER PRIMARY KEY AUTOINCREMENT, NOT NULL |
| code | Required unique VARCHAR(120), immutable | VARCHAR(120) NOT NULL; unique index and validation/identity triggers |
| description | Required nonblank VARCHAR(255) | VARCHAR(255) NOT NULL; nonblank CHECK and width/NUL guards |
| sensitivity | Required VARCHAR(16), low/medium/high/critical | VARCHAR(16) NOT NULL with enum CHECK |

- Observed 90 permissions and zero FK violations. No outgoing FK or additional index beyond the unique code index. Four restrictive incoming delete FKs: permission_translations, role_permissions, role_permission_change_requests and role_permission_change_audits. On update, translations use RESTRICT; the other three use NO ACTION.
- Observed five table triggers: insert/update validation, immutable identity, replacement prevention and restricted deletion. The separate protected_permission_codes registry has a code PK and three guards denying insert/update/delete. SQLite widths rely on validation and triggers rather than type affinity.
- Ledger verified: base migration batch 11; catalog guards batch 58; audit detail table batch 57 and its replacement guard batch 59. Factory exists; trusted catalog synchronization is a separate operator path that previews by default. It was not invoked here.
- Legacy migration `2026_10_06_100719_create_permissions_table.php`: id, code (150, unique), module (indexed), action, nullable description, created_at and updated_at. The accepted current contract instead uses sensitivity, a shorter code and required description. Legacy source only; no legacy DB queried.

### B. CRUD

| Operation | Backend | Frontend | Authorization | Audit | Testing | Overall status |
|---|---|---|---|---|---|---|
| Create | Validated custom namespace, duplicate prevention, transactional persistence | Add form and duplicate refusal | Definition gate and service recheck | Signed success/refusal | Previously passed CustomPermissionTest and isolated browser | VERIFIED |
| Read | Paginated catalog; no standalone public show route | List and row controls | Separate catalog view gate | No read-event requirement in accepted scope | Catalog, query and view-only browser evidence | VERIFIED |
| Update | Description/sensitivity only; immutable ID/code and protected definitions | Edit allowed rows only | Definition gate and locked actor recheck | Signed change details and refusal evidence | Prior service, direct DB and browser evidence | VERIFIED |
| Delete | Eligible unreferenced custom definitions only; restrict referenced or protected records | Delete confirmation; blocked actions hidden | Definition gate plus service/DB guards | Signed deletion evidence and refusals | Prior dependency, concurrency-error handling and browser evidence | VERIFIED |

### C. Development checkpoints

| Step | Checkpoint | Status | Evidence | Remaining issue | Required action |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Current migration, ledger, model, route, service and page reconciled with P03.01 | None | — |
| 02 | Schema and FK approval | VERIFIED | P03.01 records written SQLite approval; live four fields and dependency guards match | SQLite only | P01 if scope expands |
| 03 | Migration | VERIFIED | Live ledger; prior PermissionCatalogGuardMigrationTest rollback/reapply | PostgreSQL guard unsupported | P01 if scope expands |
| 04 | Model | VERIFIED | Prior catalog/factory tests exercise sensitivity cast and relations | None | — |
| 05 | Database tests | VERIFIED | Prior integrity tests cover immutable keys, replacement and all four reference refusals; current FK check empty | None in SQLite scope | — |
| 06 | Validation | VERIFIED | CustomPermissionTest covers immutable identifiers, custom namespace and invalid definitions | None | — |
| 07 | Service | VERIFIED | Prior custom CRUD and catalog preview/preservation tests | Operator sync remains trusted | — |
| 08 | Authorization | VERIFIED | Distinct view/definition gates, direct-service actor recheck and prior denial tests; no implied role grants | None in accepted scope | — |
| 09 | Audit | VERIFIED | Prior signed success/refusal, field differences, tamper detection and no-detail-storage tests | Signatures do not prove completeness | — |
| 10 | Controller/routes | VERIFIED | Current protected routes match prior tested GET/POST/PUT/DELETE paths | None | — |
| 11 | Listing | VERIFIED | Prior HTTP/browser catalog listing with per-row capabilities | No standalone show required | — |
| 12 | Search | VERIFIED | Prior escaped code, description and enabled-language name query coverage; browser search | None | — |
| 13 | Sorting | VERIFIED | Prior allowlisted code/sensitivity and stable ties; browser sensitivity sort | Reverse sort not walked in browser | P02 if requested |
| 14 | Filtering | VERIFIED | Prior sensitivity and language filter tests/browser evidence | Language filter was exercised through URL | P02 if requested |
| 15 | Pagination | VERIFIED | Prior bounded sizes/filter retention and browser page 2 | Page-size change not walked in browser | P02 if requested |
| 16 | React interface | VERIFIED | Historical isolated browser create/edit/delete, protected and referenced rows, view-only restrictions | Limited mobile coverage | P02 if requested |
| 17 | Sidebar | VERIFIED | Historical scoped Permissions navigation regression | None | — |
| 18 | Multilingual | VERIFIED | Historical English LTR, Dari/Pashto RTL and localized duplicate error; validation localization suite | Translation editing and translated descriptions outside this table's accepted scope | Table 03 separately |
| 19 | Reports | NOT APPLICABLE — APPROVED | Owner explicitly excluded standalone PDF and Excel | None | — |
| 20 | Backend testing | VERIFIED | Historical full run 817 passed, 11,691 assertions; focused run 98 passed, 1,861 assertions | Not rerun in this pass | — |
| 21 | Frontend testing | VERIFIED | Historical 161 component and four query tests, type check/build, and isolated browser acceptance | Accepted browser limits noted above | P02 if requested |
| 22 | Database acceptance | VERIFIED | Historical disposable SQLite suite and separate isolated browser database; current workspace read-only inspection | No PostgreSQL acceptance | P01 if scope expands |
| 23 | Final approval | VERIFIED | Prior written owner acceptance on 3 December 2026 for SQLite, including approved reporting exclusion | No acceptance for other drivers | P01 if scope expands |

### D. Remaining work

| ID | Remaining issue | Required task | Priority | Dependency | Approval required |
|---|---|---|---|---|---|
| P01 | Outside accepted scope: catalog guard migration stops on PostgreSQL | Before any PostgreSQL rollout, approve a compatibility design that preserves evidence and migration history, then verify on approved disposable PostgreSQL | High if rollout planned | PostgreSQL deployment decision | Yes |
| P02 | Outside accepted scope: browser coverage limits | If requested, cover reverse sorting, page-size change and English/Pashto mobile layout | Low | Isolated browser environment | No policy change |

No remaining work blocks the existing SQLite acceptance. Table 03 content and acceptance explicitly do not block permissions.

### E. Completion

**22 of 23 verified (95.7% of all checkpoints; 100% of applicable checkpoints)**; 1 approved non-applicable; 0 partial, implemented–unverified, failed, missing, blocked or awaiting approval. Controlled CRUD is verified and already accepted for SQLite. No fresh tests or migrations ran in this pass; prior verified work was not repeated. Table 03 has not started.

## Table 03 — permission_translations (3 December 2026)

### A. Schema

| Field | Intended contract to confirm | Applied SQLite |
|---|---|---|
| permission_id | Required integer FK to permissions.id, part of PK | INTEGER NOT NULL; restrictive FK |
| locale_code | Required VARCHAR(20), part of PK; proposed retention of locales.code target | VARCHAR NOT NULL; restrictive FK to locales.code, not locales.id |
| display_name | Required; current service accepts up to 120 characters | VARCHAR NOT NULL; migration declares 160, SQLite does not enforce width |
| description | Optional TEXT; service accepts up to 4,000 characters | Nullable TEXT |

- Observed composite PK (permission_id, locale_code), locale_code index, no other unique index, no table CHECK or table-owned trigger. Both parents restrict update and delete. Migration applied in batch 11; workspace has zero rows and no scoped FK violations. Factory exists; no approved production translation content was found.
- Legacy migration defines the same four base fields, with database text checks; a later legacy migration adds lifecycle fields including is_active and revision. No legacy database was queried. Current behavior is upsert and audited removal, not legacy lifecycle adoption.
- The prior P03.02 matrix predates current audit changes. The service now identifies the permission/language pair in the audit event and records signed field diffs where detail storage exists. Final schema and locale dependency sign-offs remain open.

### B. CRUD

| Operation | Backend | Frontend | Authorization | Audit | Testing | Overall status |
|---|---|---|---|---|---|---|
| Create | Validated upsert of missing pair; DB prohibits duplicate rows | Embedded editor; browser save unverified | Dedicated gate and service recheck | Signed save and refusal | Focused HTTP/service/DB passed | PARTIALLY IMPLEMENTED |
| Read | Parent list projects translations and resolved label; no standalone show route | Viewer editor rendering verified historically | Catalog view gate; no write controls for viewer | No required read event evidenced | Search/filter/fallback and viewer-render evidence | VERIFIED for inherited read |
| Update | Mutable display name/description only; active locale required | Embedded editor; interactive edit unverified | Same write gate and actor recheck | Signed field differences | Focused identity/change test passed | PARTIALLY IMPLEMENTED |
| Delete | Explicit translation removal only; inactive-locale cleanup supported | Removal control; interactive flow unverified | Same write gate and actor recheck | Signed removal event on actual delete | Focused removal test passed | PARTIALLY IMPLEMENTED |

### C. Development checkpoints

| Step | Checkpoint | Status | Evidence | Remaining issue | Required action |
|---|---|---|---|---|---|
| 01 | Project inspection | VERIFIED | Current migration, model, protected routes, service and parent editor reconciled | None | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Live composite key, restrictive FKs, and prior factory decision | Final code-key and 160-DDL/120-service contract not accepted | PT01 |
| 03 | Migration | VERIFIED | Batch 11 ledger and disposable migration replay | None for SQLite scope | — |
| 04 | Model | VERIFIED | PermissionTranslation and factory/access suite | None in current relation-based workflow | — |
| 05 | Database tests | VERIFIED | Composite uniqueness and restrictive FK tests passed | No DB text validation beyond nullability; policy open | PT01 |
| 06 | Validation | PARTIALLY IMPLEMENTED | Service validates SafeText, active locale, limits and forbidden identity fields | Service rules, not a dedicated Form Request; DB/app limits differ | PT01 |
| 07 | Service | VERIFIED | Tested transactional upsert, inactive-locale cleanup, and enabled-language fallback | Confirm lifecycle contract at sign-off | PT01 |
| 08 | Authorization | VERIFIED | Dedicated gate, locked account recheck and unauthorized/deactivated denial tests | None in current behavior | — |
| 09 | Audit | VERIFIED | Focused tests confirm locale-inclusive identity and signed change evidence; refusal paths exist | No new audit requirement approved | — |
| 10 | Controller/routes | VERIFIED | Protected parent PUT/DELETE paths exercised by HTTP tests | None | — |
| 11 | Listing | VERIFIED | Parent list includes enabled translations and canonical fallback | Standalone list not part of current design | — |
| 12 | Search | VERIFIED | Focused test searches translated name through parent catalog | None in inherited contract | — |
| 13 | Sorting | PARTIALLY IMPLEMENTED | Inherits code/sensitivity ordering from tested permission page | No localized-name sort; need owner decision on scope | PT02 |
| 14 | Filtering | VERIFIED | Focused HTTP test exercises locale-existence filter | None in inherited contract | — |
| 15 | Pagination | VERIFIED | PermissionPageTest exercises inherited server paginator | No standalone translation pagination | — |
| 16 | React interface | PARTIALLY IMPLEMENTED | Dedicated editor in parent page; historical viewer rendering | Interactive save/remove and failure states unverified | PT03 |
| 17 | Sidebar | PARTIALLY IMPLEMENTED | Parent Permissions navigation verified in Table 02 historical tests | Confirm inherited placement; no dedicated entry | PT02 |
| 18 | Multilingual | PARTIALLY IMPLEMENTED | Fallback and extra locales tested; historic parent RTL/LTR | No stored content or interactive translation-editor RTL verification | PT03 |
| 19 | Reports | AWAITING APPROVAL | No dedicated reports found | Parent table exclusion does not establish a separate ruling | PT04 |
| 20 | Backend testing | VERIFIED | 12 tests, 302 assertions across PermissionTranslation, PermissionFactoryAndAccess and PermissionPage | No full rerun needed | — |
| 21 | Frontend testing | PARTIALLY IMPLEMENTED | Historical translation editor viewer test and parent component results | Missing interactive editor evidence | PT03 |
| 22 | Database acceptance | VERIFIED | Focused suite ran on disposable in-memory SQLite; isolation asserted before refresh | PostgreSQL was not run | — |
| 23 | Final approval | AWAITING APPROVAL | P03 explicitly records this table as not accepted | Locales dependency and owner acceptance open | PT05 |

### D. Remaining work

| ID | Remaining issue | Required task | Priority | Dependency | Approval required |
|---|---|---|---|---|---|
| PT01 | Schema/FK and text contract | Confirm locales.code, app name limit versus declaration, whether DB checks/Form Requests are required, and upsert/removal policy | High | Locales; accepted permissions | Yes |
| PT02 | Inherited navigation and sorting | Confirm parent-only placement and code/sensitivity sort or specify localized ordering | Medium | Permissions page | Yes |
| PT03 | Editor and content gaps | Exercise create/edit/remove, refusal and RTL/LTR in English/Dari/Pashto; obtain approved content before any seed | Medium | Disposable browser app and content owner | Yes for content writes |
| PT04 | Report decision absent | Confirm no dedicated export or specify approved formats and audience | Low | Owner | Yes |
| PT05 | Acceptance absent | Resolve required decisions and locale sign-off, then request acceptance | High | Locales and approved verified scope | Yes |

### E. Completion

**14 of 23 verified (60.9%)**; 6 partially implemented; 3 awaiting approval; 0 implemented–unverified, failed, missing, blocked or approved non-applicable. CRUD is partial overall; final acceptance is pending. No application file, migration or persistent record changed. Table 04 has not started.
