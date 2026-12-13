# Table 11 — countries (3 December 2026)

Inspection only, first table in the requested countries-to-tax-code-translations list. Progress for intervening tables in the comprehensive inspection is unchanged.

## A. Schema

| Field        | Intended definition                          | Applied SQLite                     |
| ------------ | -------------------------------------------- | ---------------------------------- |
| iso2         | CHAR(2), required, primary key               | VARCHAR NOT NULL, primary key      |
| iso3         | CHAR(3), optional, unique in existing design | Nullable VARCHAR with unique index |
| english_name | VARCHAR(120), required                       | VARCHAR NOT NULL                   |
| is_active    | BOOLEAN, required                            | TINYINT(1) NOT NULL                |

Read-only inspection found one row, 14 incoming FK declarations, no outgoing FK, and no violations in the scoped table check. The only indexes are the PK and ISO3 unique index. No table CHECK or table-owned trigger was observed. SQLite declarations do not enforce code width/format, boolean domain, or name length. The create migration is applied in batch 2. Legacy started with iso2, english_name and is_active, then added nullable unique iso3 and database validation. Existing key type should be retained. No dedicated factory or seeder was found. Owner schema acceptance remains open.

## B. CRUD

| Operation | Backend                                                         | Frontend                                                | Authorization                                             | Audit                                                   | Testing                                               | Overall status                          |
| --------- | --------------------------------------------------------------- | ------------------------------------------------------- | --------------------------------------------------------- | ------------------------------------------------------- | ----------------------------------------------------- | --------------------------------------- |
| Create    | Validated insert, nullable unique ISO3, duplicate handling      | Create form; historical browser smoke                   | Owner or manage-countries grant; open access alone denied | Signed country.created                                  | Prior service, schema, HTTP and audit suite           | VERIFIED for current contract           |
| Read      | Paginated catalog, filter/sort/search; no dedicated show route  | List and language dialog                                | Shared master-data gate; default denial tested            | No read audit requirement found                         | HTTP, query and historical list browser checks        | VERIFIED for current contract           |
| Update    | ISO2 immutable in app; update ISO3/name and change active state | Edit/status forms exist; interactive paths not verified | Dedicated write gate                                      | Signed update/status events; no field diffs established | Prior service and HTTP audit tests                    | PARTIALLY IMPLEMENTED                   |
| Delete    | No delete route; use inactive state                             | No Delete action                                        | HTTP delete denied                                        | No delete operation                                     | CountryHttpTest verifies denial and data preservation | AWAITING APPROVAL of no-delete contract |

## C. Checkpoints

| Step | Checkpoint             | Status                | Evidence                                                                                     | Remaining issue                                                       | Required action |
| ---- | ---------------------- | --------------------- | -------------------------------------------------------------------------------------------- | --------------------------------------------------------------------- | --------------- |
| 01   | Project inspection     | VERIFIED              | Current migration, model, route, service, UI and legacy definitions reconciled               | None                                                                  | —               |
| 02   | Schema and FK approval | AWAITING APPROVAL     | Four columns match migration intent; current ledger and ISO2 references observed             | Final contract and guard decision missing                             | C01             |
| 03   | Migration              | VERIFIED              | Batch 2 applied; prior fresh SQLite replay passed                                            | PostgreSQL pending                                                    | C06             |
| 04   | Model                  | VERIFIED              | CountrySchemaTest covers mapping, fillable fields and casts                                  | None for current model                                                | —               |
| 05   | Database tests         | PARTIALLY IMPLEMENTED | Unique/nullable ISO3 tested; scoped FK check clean                                           | DB does not enforce app-equivalent code/name domains                  | C01             |
| 06   | Validation             | VERIFIED              | Store/update Form Requests, service rules, ISO3 omit/clear and duplicate cases               | None for current application rules                                    | —               |
| 07   | Service                | VERIFIED              | CountryServiceTest covers transactions, immutable ISO2, status, and duplicate rollback       | No unrestricted delete                                                | C01             |
| 08   | Authorization          | PARTIALLY IMPLEMENTED | HTTP and audit tests prove default denial and dedicated write protection                     | Read gate still uses shared master-data open access                   | C02             |
| 09   | Audit                  | PARTIALLY IMPLEMENTED | MasterDataAuditTest verifies created/updated/deactivated events and signed actor attribution | Before/after and refused-event policy open                            | C03             |
| 10   | Controller/routes      | VERIFIED              | Protected GET/POST/PUT/PATCH behavior and DELETE absence tested                              | Export routes intentionally blocked                                   | C05             |
| 11   | Listing                | VERIFIED              | CountryQueryService and HTTP list tests                                                      | None                                                                  | —               |
| 12   | Search                 | VERIFIED              | Escaped server search and client query tests                                                 | None                                                                  | —               |
| 13   | Sorting                | VERIFIED              | Prior allowlist, stable ties and client sort tests                                           | None                                                                  | —               |
| 14   | Filtering              | VERIFIED              | Status filters and rejected invalid query options tested                                     | None                                                                  | —               |
| 15   | Pagination             | VERIFIED              | Server pagination, bounded sizes and retained filters covered                                | Interactive paging not freshly checked                                | C04             |
| 16   | React interface        | PARTIALLY IMPLEMENTED | Historical list/create browser and component evidence                                        | Edit/status and failure journeys unverified                           | C04             |
| 17   | Sidebar                | VERIFIED              | Historical app-sidebar access regression covers countries                                    | Not rerun                                                             | —               |
| 18   | Multilingual           | PARTIALLY IMPLEMENTED | Historical Dari/Pashto RTL lists and HTTP locale evidence                                    | Full English/Dari/Pashto dialogs and locale extension acceptance open | C04             |
| 19   | Reports                | AWAITING APPROVAL     | PDF/XLSX implementations exist; current routes return 403                                    | Audience and enablement not approved                                  | C05             |
| 20   | Backend testing        | VERIFIED              | Prior disposable run: 66 passed, 759 assertions                                              | Not repeated                                                          | —               |
| 21   | Frontend testing       | PARTIALLY IMPLEMENTED | Prior four query tests and page component evidence                                           | Form lifecycle and denied/error states not walked                     | C04             |
| 22   | Database acceptance    | VERIFIED              | Prior verified disposable in-memory SQLite suite; read-only workspace reconfirmation         | PostgreSQL is a separate closure requirement                          | C06             |
| 23   | Final approval         | AWAITING APPROVAL     | No final written acceptance found                                                            | PostgreSQL and owner decisions remain open                            | C06, C07        |

## D. Remaining work

| ID  | Issue                        | Required task                                                                                                                                             | Priority | Dependency                   | Approval required               |
| --- | ---------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- | -------- | ---------------------------- | ------------------------------- |
| C01 | Schema and direct-write gaps | Confirm ISO2/ISO3 contract and no-delete policy; decide whether to add forward-only format, domain and identity checks                                    | High     | Referencing tables           | Yes                             |
| C02 | Shared read policy           | Confirm intended reader audience and any dedicated country read ability                                                                                   | High     | P03 access policy            | Yes                             |
| C03 | Audit scope                  | Decide whether to require country field diffs and refusal events; verify approved behavior                                                                | Medium   | Audit storage and policy     | Yes                             |
| C04 | Interactive and locale gaps  | Exercise permitted edit/status, validation/denied/empty states, and English LTR/Dari and Pashto RTL; confirm country-language extension scope             | Medium   | Isolated browser environment | Approval for scope changes only |
| C05 | Blocked exports              | Confirm whether exports stay blocked or approve formats and a restricted audience                                                                         | High     | C02                          | Yes                             |
| C06 | PostgreSQL closure gate      | Obtain approved disposable PostgreSQL and verify country schema, ISO3, and dependencies; wider migration-chain compatibility may need separate resolution | High     | Approved target              | Yes                             |
| C07 | Final acceptance             | Review verified scope and obtain written sign-off                                                                                                         | High     | Approved follow-up and C06   | Yes                             |

## E. Completion

### SQLite verification after owner scope approval

- Owner approved the four existing columns, immutable ISO2, nullable unique ISO3, deactivation, and deferral of additional database guards. Existing read/write authorization and signed mutation auditing remain the approved contract. PDF and Excel remain disabled. PostgreSQL is deferred and remains mandatory for final acceptance.
- Ran the compiled application in headless Microsoft Edge against a new file-backed SQLite fixture with foreign keys enabled, testing mode, and ordinary migrations excluding both Patients migrations. English LTR, Dari RTL and Pashto RTL each passed creation, edit, deactivation, refresh, reactivation, and duplicate rejection with a visible field error. Browser checks also passed pagination, search with no results, denial for a user without access, and HTTP 403 for both export routes.
- Fixture verification found exactly three countries, 12 signed mutation events and 12 valid signatures. SQLite integrity was OK with zero foreign-key violations. The server was stopped and the disposable file and temporary harness were removed.
- All four existing frontend query tests passed. The earlier disposable backend run of 66 tests and 759 assertions was reused. No application code, applied migrations or persistent records changed.
- **SQLite verification complete for the approved contract.** 22 of 23 checkpoints have approval or verification evidence for SQLite (95.7%); SQLite owner acceptance is pending. PostgreSQL verification and final acceptance remain open. Stop before Clinic Legal Entities until explicit SQLite acceptance.

**14 of 23 verified (60.9%)**, 6 partially implemented, 3 awaiting approval; 0 implemented–unverified, failed, missing, blocked or approved non-applicable. CRUD is partial overall; final acceptance is pending. No new tests or migrations ran in this pass; prior SQLite verification was reused. No application or persistent records changed. Stop before currencies.

## P01.01 separate SQLite acceptance checkpoint (6 December 2026)

- **Scope approved.** Retain the four columns, application-level immutable ISO2, nullable unique ISO3, deactivation, existing authorization and signed mutation audit. The previously approved deferral of added database guards and disabled PDF/Excel remain in force. The user authorized recording separate SQLite acceptance after the required checks pass. PostgreSQL remains mandatory for final acceptance.
- **Frontend query checkpoint.** Fresh run of `node --test tests/frontend/countries-query.test.mjs` passed all four tests.
- **Laravel regression checkpoint in progress.** PHP 8.4.28 with PDO SQLite was found in a previous disposable tool directory. Two runs against explicit in-memory SQLite reported 66 passing tests and 759 assertions, but exited with code 1. The aggregate output gives no reason for the nonzero exit. A diagnostic rerun will inspect runner warnings before the checkpoint is closed.
- **Progress.** 22/23 (95.7%) based on existing SQLite evidence. Fresh regression exit, production build and authenticated browser recheck remain required before recording acceptance. No persistent writes or source changes. Clinic Legal Entities remains gated.

- **Laravel checkpoint passed.** The discovery warnings came from an unrelated `UserListingTest` data provider with excess arguments. A disposable PHPUnit configuration that listed only the six target test classes passed 66 tests and 759 assertions, with zero errors, failures or skips and exit code 0. No test assertions were suppressed and no test source changed.
- **Production build checkpoint passed.** `npm.cmd run build` exited 0 with fresh Wayfinder generation in the disposable copy. The workspace assets were left untouched. The dashboard remains at 22/23 (95.7%) while the authenticated browser check is in progress.

- **Authenticated browser checkpoint passed.** The freshly compiled application ran in headless Edge against a new file-backed SQLite database made with ordinary migrations. English LTR, Dari RTL and Pashto RTL passed create, immutable ISO2 in edit, edit, deactivate, refresh, reactivate and duplicate field error. Pagination, empty search, authenticated denial and both disabled exports passed. There were no uncaught page errors.
- **Fixture integrity checkpoint passed.** Three disposable country rows remained active after the tests, and all 12 mutation signatures verified. SQLite integrity was OK with zero foreign-key violations. The disposable server stopped after the run.
- **Separate SQLite acceptance recorded.** 23/23 (100%) for the approved SQLite track, under the owner's conditional authorization. PostgreSQL is still mandatory for final acceptance. Clinic Legal Entities can now proceed through its separate checkpoints.
