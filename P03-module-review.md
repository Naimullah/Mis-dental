# P03 module review

**Platform / System Admin · 1 December 2026**

Re-verified at `bb9a66b` (branch `feat/master-data-access-and-audit`). An earlier draft was written at `ae050fa`; section E records what changed. P01, P02 and tenant tables appear only where they affect P03. The report uses the supplied baseline field lists and the P03 section of the local [v5.1 sequenced roadmap](<D:/dental/photo/docs/flow docs of development/DentalMIS_v5_1_207_Tables_Sequenced_Development_Implementation_Roadmap.docx>). The roadmap identifies proposed extensions and conflicting references. Detailed approved DDL and owner acceptance were unavailable for this checkout.

## A. Module status summary

| Table | Verified steps | Remaining steps | Progress | Status |
| --- | ---: | ---: | ---: | --- |
| P03.01 `permissions` | 23 | 0 | 100% (23 applicable) | Accepted by owner 3 December 2026, SQLite scope |
| P03.02 `permission_translations` | 10 | 13 | 43.5% | Implemented in part; acceptance pending |
| P03.03 `users` | 23 checkpoints | 0 | 100% (accepted scope) | Accepted by owner 5 December 2026, SQLite scope ([completion pass, 5 December 2026](#p0303-users-completion-pass-5-december-2026)) |
| P03.04 `roles` | R1.1 checklist | 0 | Approved R1.1 scope | Signed off by owner 5 December 2026, SQLite scope |
| P03.05 `role_permissions` | 6 | 18 | 25.0% | Scoped grant and revoke exist; acceptance pending |
| P03.06 `user_roles` | 9 | 14 | 39.1% | Implemented in part; acceptance pending |
| P03.07 `role_translations` | 9 | 14 | 39.1% | Implemented in part; acceptance pending |
| P03.08 `audit_logs` | 10 | 13 | 43.5% | Implemented in part; acceptance pending |

## B. Individual table assessment

### Schema and applied SQLite evidence

Read-only inspection of `database/database.sqlite` used SQLite schema definitions, indexes, triggers, migration ledger and scoped `PRAGMA foreign_key_check`. All eight tables exist and all eight scoped FK checks returned zero rows. The migration batches and row counts below refer to that file. SQLite storage affinity does not enforce declared VARCHAR widths. Lengths refer to migration declarations and service validation where identified. PostgreSQL-specific clauses were inspected in source and PostgreSQL execution remains pending.

| Table | Baseline comparison and implemented types, nulls and keys |
| --- | --- |
| permissions | Four fields match. Auto-increment integer PK in SQLite, code VARCHAR(120) unique, description VARCHAR(255), sensitivity VARCHAR(16), all required. Checks enforce nonblank description and low/medium/high/critical sensitivity. No scope column or FK. Scope comes from permission code conventions and consuming guards. |
| permission_translations | Four fields match. Required parent integer/bigint, locale VARCHAR(20), display name VARCHAR(160), optional TEXT description. Composite PK parent/locale and locale index. Both FKs restrict update and delete. The roadmap cites locales.id while the migration uses locales.code. Description is capped at 4,000 in the service. |
| users | 16 actual / 13 baseline. Integer PK; globally unique required username VARCHAR(64) and email VARCHAR(255). Required name/password VARCHAR(255), required scope enum platform/clinic default platform, active boolean default true. Nullable locale VARCHAR(20) references locales.code with restrictive update/delete. Last login and timestamps are nullable. Nullable email_verified_at and remember_token support Laravel. Nullable Fortify secret/recovery TEXT and confirmation timestamp implement optional MFA. The baseline full_name, password_hash, user_scope and preferred_locale_code map to name, password, scope and locale_code. Clinic association comes from branch memberships, not users.clinic_id. Fortify confirmation state replaces the baseline mfa_enabled flag. |
| roles | Six fields match. Integer PK, nullable bigint-compatible clinic_id, required code VARCHAR(100), name VARCHAR(150), scope VARCHAR(16) and boolean is_system default false. Checks cover code format, name, scope and the permitted platform/clinic/template shapes. Unique global code when clinic_id is null and unique (clinic_id, code); unique (id, clinic_id) supports dependent ownership. PostgreSQL migration adds a restrictive clinic FK. SQLite uses paired role-side and clinic-side triggers, which are outside PRAGMA foreign_key_check. |
| role_permissions | Two required integer/bigint-compatible FKs, composite PK and permission index. Deletes restrict both roles and permissions. Scope and protected-role checks are in the approval workflow and effective access resolvers, outside the pair FK definitions. |
| user_roles | Four fields match. Required integer/bigint-compatible user_id and role_id, optional assigned_by, required assigned_at timestamp. Composite PK (user_id, role_id). User delete cascades, role delete restricts and actor delete nulls the assignment attribution. Role and actor indexes exist. Applied scope triggers require platform account and unowned platform role and protect changes to assigned scope. |
| role_translations | Four fields match. Required role integer/bigint, locale VARCHAR(20), display name VARCHAR(160), optional TEXT description. Composite role/locale PK, locale index, restrictive FK update/delete. Roadmap cites locales.id while applied schema uses locales.code. Service caps description at 4,000. |
| audit_logs | Count matches at 11, with different semantics. ULID PK, required occurred_at datetime, action VARCHAR(80), entity_type VARCHAR(40), result/source/scope VARCHAR(10), integrity_hash CHAR(64); nullable entity_id VARCHAR(80), actor_id and clinic_id bigint-compatible. actor_id and result correspond to user_id and event_result. source, scope and integrity_hash are added. Baseline branch_id, reason and metadata_json are absent. Actor and clinic have no FKs. SQLite insert replacement, update and delete guards exist; PostgreSQL source also guards TRUNCATE. |

The users baseline and applied locale relation both use `locales.code`. Both translation roadmap entries refer to `locales.id` despite naming the column `locale_code`. The current relation target is `locales.code`, the catalog key. Owner confirmation is needed before resolving the conflict. Nothing in the checkout implements user-level `preferred_calendar_code`, `preferred_numbering_system_code` or `preferred_time_zone`. Locale-level capabilities do not constitute user preferences. The report treats the existing Laravel fields, clinic membership design, approval tables and audit schema as implemented extensions. Their approval needs current evidence.

Supporting tables include `role_permission_change_requests`, `role_permission_change_audits`, `user_role_events`, `user_branch_memberships` and `user_branch_roles`. The first two and both branch tables contained zero rows at inspection. Approval records are separately protected by `database/migrations/2026_11_28_060000_protect_role_permission_change_audits.php`; role ownership and platform-only assignments are extended by `2026_11_28_070100_link_roles_to_clinics.php` and `2026_11_30_210000_guard_platform_user_role_scopes.php` in the same directory.

### Registered route groups

Routes were observed from `php artisan route:list --json` and checked against the route files. Paths below are relative to the application root. GET also registers HEAD.

| Area | Methods and endpoints | Controls |
| --- | --- | --- |
| Permissions | GET/POST /platform/security/permissions; PUT/DELETE /platform/security/permissions/{permission} | web/auth and distinct view or definition-management abilities |
| Permission translations | PUT/DELETE /platform/security/permissions/{permission}/translations/{locale} | web/auth and permission translation-management ability |
| Platform users | GET/POST /platform/security/users; PUT /platform/security/users/{account}; PATCH /platform/security/users/{account}/status | web/auth and platform.users.manage |
| Clinic users | GET/POST /platform/tenants/clinic-users; PUT /platform/tenants/clinic-users/{account}; PATCH /platform/tenants/clinic-users/{account}/status | Separate clinic-user view/manage abilities and scoped service |
| Roles and role translations | GET/POST /platform/security/roles; PUT /platform/security/roles/{role}; PUT/DELETE /platform/security/roles/{role}/translations/{locale} | web/auth and platform.roles.manage |
| Role permissions | GET/POST /platform/security/role-permissions; POST /platform/security/role-permissions/{change}/approve and /execute | web/auth, verified email and owner-only ability; no-store on listing |
| User roles | GET/POST/DELETE /platform/security/user-roles | web/auth and owner-only user-role management |
| Audit | GET /platform/security/audit-logs | web/auth, audit-view ability and no-store |
| Authentication | GET/POST /login, POST /logout, GET/POST /two-factor-challenge; Fortify enable/confirm/disable and recovery routes | Guest login and challenge throttles; authenticated logout and MFA management |
| Branch dependency | GET/POST under /platform/tenants/clinics/{clinic}/branches/{branch}/memberships; scoped membership update/status and membership role GET/POST/DELETE | Independent membership/role abilities, route ownership and service checks |

### P03.01 permissions

**3 December 2026 · 23 verified, 0 remaining, 1 approved non-applicable out of 24. Completion is 100% of 23 applicable checkpoints, within the SQLite scope. The owner gave final acceptance on 3 December 2026.** Other table assessments and the historical module rollup remain as recorded.

The applied SQLite schema retains the four baseline columns. It uses an integer primary key, required unique code VARCHAR(120), required description VARCHAR(255) and required sensitivity VARCHAR(16). Checks enforce nonblank descriptions and the low, medium, high and critical sensitivity enum. The original table migration is recorded in batch 11 and the catalog guard migration in batch 58. The applied triggers enforce code format and width, description width, immutable identifiers, replacement protection and restricted removal. The table has no outgoing FKs. A read-only check found zero FK violations in the table and its four dependent tables. All four use `ON DELETE RESTRICT`. Permission translations use `ON UPDATE RESTRICT`, and role assignments, change requests and change audits use `ON UPDATE NO ACTION`.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Current migration, model, protected routes, definition service, catalog sync, audit and tenant dependencies inspected. | — | — |
| 02 | Schema and FK approval | VERIFIED | On 3 December 2026 the owner approved the implemented protection design for SQLite and accepted Task 01. The four original permission columns, protected registry, eight guards and four incoming FKs were verified. | SQLite only. See limitations below. | — |
| 03 | Migration | VERIFIED | The workspace ledger records the original permissions migration in batch 11 and the catalog guard migration in batch 58. PermissionCatalogGuardMigrationTest verifies rollback and reapply of the guard migration on in-memory SQLite. | — | — |
| 04 | Model | VERIFIED | app/Models/Permission.php casts sensitivity and defines translations and role relationships. | — | — |
| 05 | Database tests | VERIFIED | SQLite regressions verify identifier immutability, validation, replacement rejection, registry protection and independent removal refusal for each of the four reference tables. | — | — |
| 06 | Validation | VERIFIED | Current tests exercise code and ID immutability, required fields, sensitivity and scoped custom creation. Service rules protect both HTTP and direct callers. | — | — |
| 07 | Service | VERIFIED | Trusted catalog sync previews by default, keeps IDs and retains unlisted definitions. Existing custom maintenance is gated and blocks deletion when referenced. | — | — |
| 08 | Authorization | VERIFIED | Protected routes use distinct view and definition abilities. Direct service calls recheck the definition ability and refresh the actor in the transaction. Existing owner-only assignment, namespace checks and tenant separation passed dependent tests. | — | — |
| 09 | Audit | VERIFIED | The workspace ledger records the audit detail migration in batch 57 and the detail table exists. Disposable tests verify signed success/refusal events, deletion evidence, field differences, refusal reasons and signed base events without detail storage. | — | — |
| 10 | Controller/routes | VERIFIED | routes/permissions.php registers GET catalog and guarded POST/PUT/DELETE for custom definitions. P03.02 routes and assignment routes remain separate. | — | — |
| 11 | Listing | VERIFIED | PermissionController paginates sensitivity, canonical and localized labels, and computes action capabilities. | — | — |
| 12 | Search | VERIFIED | Escaped server-side code, description and enabled-language display-name search. | — | — |
| 13 | Sorting | VERIFIED | Code or sensitivity with a stable code tie-breaker. | — | — |
| 14 | Filtering | VERIFIED | Sensitivity and active translation language. | — | — |
| 15 | Pagination | VERIFIED | Stable server pagination retains approved filters and validates page size. | — | — |
| 16 | React interface | VERIFIED | The final browser pass covered create, edit, delete, delete confirmation, duplicate-code refusal, protected and referenced restrictions and a view-only account. | — | — |
| 17 | Sidebar | VERIFIED | Scoped Platform Admin Permissions navigation passed its dedicated sidebar suite. | — | — |
| 18 | Multilingual | VERIFIED | Labels and fallback as before; the permission form's validation and error messages are now translated into Dari and Pashto (PermissionMessageLocalizationTest). A duplicate-code message was checked on screen in Dari. | Other screens still show Laravel validation messages in English. | — |
| 19 | Reports | NOT APPLICABLE — APPROVED | Owner excluded standalone PDF and Excel. Authorized on-screen access is retained. | — | — |
| 20 | Backend testing | VERIFIED | The final full Laravel run passed 817 tests with 11,691 assertions. | — | — |
| 21 | Frontend testing | VERIFIED | 161 component tests and 4 query tests, type check and production build passed. See the final browser pass below. | — | — |
| 22 | Database acceptance | VERIFIED | Fresh disposable SQLite databases for the Laravel run and, separately, the browser pass. | — | — |
| 24 | CRUD | VERIFIED | Owner accepted controlled create, read, metadata update and removal of eligible unreferenced custom definitions. SQLite reverified all four plus unauthorized, protected and referenced refusals. Earlier Edge verification covered permitted create/edit paths and absence of Delete for referenced definitions. | — | — |
| 23 | Final approval | VERIFIED | On 3 December 2026 the owner gave final acceptance of P03.01, limited to SQLite and with the browser coverage gaps and limitations listed below. | — | — |

#### Fixed behavior

- The definition service returns a controlled validation error for references from translations, assignments, approval requests or audit history. FK errors that race the check also produce a controlled response. The catalog exposes Delete only for editable unreferenced definitions. Editing description and sensitivity remains available for editable records.
- Refusals are audited at the route gate and after service validation/authorization failures. Signed events carry actor where available, permission ID, outcome and timestamp. Optional existing audit details carry fixed refusal categories and approved definition before/after fields. Rejected submitted text and credentials are excluded. Audit sync continues using explicit operator apply. The inspection did not run sync apply on real data.
- Definition maintenance grants no roles or branch memberships. Creating a custom code cannot create a platform-prefixed permission, and the platform resolver only consumes platform-prefixed grants. Branch access still requires an eligible membership and role assignment. The owner-only assignment workflow and protected system definitions remain intact. Direct privileged database writes and operator access to catalog sync remain operational trust boundaries.

#### Database guards and audit storage

The permissions triggers are `permissions_validate_insert`, `permissions_validate_update`, `permissions_immutable_identity`, `permissions_prevent_replacement` and `permissions_protect_deletion`. The registry triggers are `protected_permission_codes_no_insert`, `protected_permission_codes_no_update` and `protected_permission_codes_no_delete`. The catalog guard migration (batch 58), the audit detail table (batch 57) and the audit detail replacement guard `2026_12_03_000000` (batch 59) are applied to the workspace database. The replacement guard was applied with owner approval after the backup `database/database.sqlite.before-audit-guard-20261203-105500`. No P03.01 deployment decision is open for this workspace. Deployment to any other persistent database needs separate approval.

`AuditTrail::verifyChange()` verifies each stored detail row with the existing HMAC-SHA256 signer. Tests detect changes to the parent event ID, field name, before or after value and signature. Signed base events retain actor, identity when available, outcome and timestamp when detail storage is unavailable.

#### Final verification (Task 06, 3 December 2026)

| Command | Result |
| --- | --- |
| `php artisan test` (testing, in-memory SQLite) | 817 passed, 11,691 assertions, 0 failed |
| `php artisan test --filter='Permission\|AuditLog\|PlatformRoleAccess\|RolePermission'` | 98 passed, 1,861 assertions |
| `npm test` | 161 component tests and 4 query tests passed, 0 failed |
| `npm run types:check` | No errors |
| `npm run build` | Succeeded; optional `fontaine` package warning |

An earlier full run had one failure in ToothNumberingManagementTest (missing font file in `public/build`, which was rewritten during that run; a concurrent build is the inferred cause). The class passed on rerun and the final full run passed.

**Browser pass** (production build, `127.0.0.1`, new disposable SQLite file, two test accounts): create, edit and delete; duplicate-code message in English, Dari and Pashto; no Edit or Delete on a protected permission; no Delete on a referenced custom permission; view-only account had no Add button and a direct create returned 403; search, sensitivity sort, sensitivity and language filters and page 2; English LTR, Dari RTL and Pashto RTL; Dari at 375px with the table scrolling inside its container. Permission events in the disposable database passed signature verification. No server errors were seen in the log; the console error captured was the expected 403.

**Not covered in the browser:** translation add or edit, reverse sort, page-size change, mobile in English or Pashto. The language filter was checked through the URL. Translated descriptions were not displayed because the test translations had names only; permission descriptions appeared in English.

#### Owner rulings (3 December 2026)

- **P03.02:** missing translation content and pending P03.02 acceptance do not block P03.01. P03.02 remains unaccepted.
- **Database scope:** P03.01 is assessed for SQLite only.
- **Step 19:** standalone PDF and Excel reporting is not required. NOT APPLICABLE — APPROVED.

| Blocker | Status |
| --- | --- |
| B01 Additive migrations | Closed: both P03.01 guard migrations and the detail table are applied to the workspace database |
| B02 Direct database mutation | Closed for SQLite: guards installed and tested |
| B03 Audit detail table | Closed: table and guards present, signatures tested |
| B04 P03.02 translation dependencies | Closed for P03.01 by owner ruling |
| B05 Final owner acceptance | Closed: accepted 3 December 2026 |

#### Limitations and PostgreSQL compatibility

- SQLite does not enforce declared VARCHAR widths; code and description limits rely on the guards and service validation.
- Control of the database file and schema, and operator access to catalog sync, remain trust boundaries.
- Row signatures do not prove that the audit log is complete.
- The workspace database had no signed detail rows and no permission translation rows when inspected.
- **PostgreSQL is not supported by the catalog guard migration.** `2026_12_02_071335_protect_permission_catalog_integrity` throws on any non-SQLite driver, so `php artisan migrate` would stop there. This must be fixed, with owner approval, before any PostgreSQL deployment. The audit replacement guard is a no-op on PostgreSQL. PostgreSQL was not run.

#### Modified files

Identified by name from the uncommitted working tree, which also holds other modules' changes. Several files are shared with P03.02, P03.05 or shared infrastructure.

- Application: `app/Http/Controllers/Platform/PermissionController.php`, `app/Models/Permission.php`, `app/Services/Permissions/CustomPermissions.php`, `app/Services/Permissions/PermissionCatalog.php`, `app/Services/Audit/AuditTrail.php`, `app/Http/Middleware/AuditRefusedPermissionWrites.php`
- Configuration, routes and interface: `app/Providers/AppServiceProvider.php`, `bootstrap/app.php`, `config/permissions.php`, `routes/permissions.php`, `resources/js/pages/platform/security/permissions/index.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`
- Migrations: `2026_12_02_010000_create_audit_log_changes_table`, `2026_12_02_071335_protect_permission_catalog_integrity`, `2026_12_03_000000_protect_audit_log_changes_from_replacement`
- Tests: `CustomPermissionTest`, `PermissionCatalogTest`, `PermissionCatalogGuardMigrationTest`, `PermissionDatabaseIntegrityTest`, `PermissionMessageLocalizationTest`, `tests/frontend/permissions.test.tsx`

#### Remaining tasks

None within the accepted scope. PostgreSQL support and the browser coverage gaps above are outside this acceptance.


### P03.02 permission_translations

Applied SQLite rows **0**. Scoped FK check returned zero violations.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located the table, `app/Models/PermissionTranslation.php`, routes/permissions.php, query, React entry and focused tests. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Baseline and live schema comparison above. | Resolve locales.id versus locales.code and approve inherited listing, translation coverage and locale-specific event evidence. | T09 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000017_create_permission_translations_table.php` applied in SQLite batch 11. Disposable Laravel migrations and focused suite completed. | — | — |
| 04 | Model | VERIFIED | `app/Models/PermissionTranslation.php`. Focused service and HTTP tests exercise the mapping. | — | — |
| 05 | Database tests | VERIFIED | Scoped SQLite FK check returned zero rows. Focused schema or integrity assertions passed in PermissionTranslationTest. | — | — |
| 06 | Validation | PARTIAL | PermissionTranslations validates SafeText, active locale on save, display name 160 and optional description 4,000. | Confirm request-boundary and service validation coverage against the approved contract. | T11 |
| 07 | Service | PARTIAL | Parent/locale upsert, inactive-locale removal and enabled exact/base/configured fallback are exercised. | Resolve locales.id versus locales.code and approve inherited listing, translation coverage and locale-specific event evidence. | T06 |
| 08 | Authorization | VERIFIED | Separate translation-maintainer gate and service recheck. The focused tests exercised this existing scope. | — | — |
| 09 | Audit | PARTIAL | Save/remove events identify permission ID but omit locale and change details. | Confirm required event set and test rejection and attribution. | T07 |
| 10 | Controller/routes | VERIFIED | Registered routes and focused HTTP tests confirm protected entry points. See routes/permissions.php and the route matrix. | — | — |
| 11 | Listing | VERIFIED | Permission catalog supplies translation data and editor. Evidence in app/Http/Controllers/Platform/PermissionController.php and the focused suites. | — | — |
| 12 | Search | VERIFIED | Inherited catalog search includes matching translated names. | — | — |
| 13 | Sorting | PARTIAL | Inherited code/sensitivity order; localized display-name sort absent. | Confirm required sorting behavior and direct coverage. | T13 |
| 14 | Filtering | VERIFIED | Parent page supports locale existence filtering. | — | — |
| 15 | Pagination | VERIFIED | Parent catalog paginates permission rows. | — | — |
| 16 | React interface | PARTIAL | Translation editor on permissions page. See `resources/js/pages/platform/security/permissions/index.tsx`. | Interactive browser acceptance and any outstanding approved controls remain. | T13 |
| 17 | Sidebar | PARTIAL | `resources/js/components/app-sidebar.tsx` contains the parent navigation and permission checks. | Confirm role-specific navigation and approved inherited placement. | T13 |
| 18 | Multilingual | PARTIAL | Every t() key on the page has Dari and Pashto text (checked 1 Dec); no stored translation rows | RTL/LTR not checked in a browser | T12 |
| 19 | Reports | AWAITING APPROVAL | No dedicated P03 PDF/XLSX route found. | Owner reporting decision outstanding. | T15 |
| 20 | Backend testing | PARTIAL | Passed focused run includes `tests/Feature/PermissionTranslationTest.php`, `tests/Feature/PermissionPageTest.php`. | Extend security and lifecycle acceptance in the outstanding areas above. | T14 |
| 21 | Frontend testing | MISSING | No component test imports the permissions page | Catalog, definition and translation UI untested | T13 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite checked; PostgreSQL source reviewed. | No approved disposable PostgreSQL target for this checkout. | T16 |
| 23 | Final approval | AWAITING APPROVAL | Inspection and task list ready for owner review. | Owner decisions, remaining delivery and explicit acceptance pending. | T17 |

#### Tables 2 and 3 follow-up (3 December 2026)

- **Owner decisions:** keep the existing permission column definitions (no migration); implement factories and page states.
- **Implemented:** `PermissionFactory` and `PermissionTranslationFactory`; a loading indicator on the permissions page; a translated access-denied page for the permissions screen only, still returning 403; four Dari and Pashto labels.
- **Verification:** full backend suite 836 passed (11,809 assertions); component tests 162 passed; type check passed. Lint was not run; browser, RTL layout and native-speaker translation review were not done.
- **P03.02 audit rows 07 and 09 above are out of date:** current code records the locale in the event identity and the name and description changes.
- **Not accepted:** P03.02 still needs `locales` sign-off and owner acceptance. P03.01 acceptance is unchanged.

### P03.03 users

Applied SQLite rows **2**. Scoped FK check returned zero violations.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located the table, `app/Models/User.php`, routes/platform-users.php; routes/clinics.php, query, React entry and focused tests. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved the 16-column schema, mappings, clinic ownership model and additive SQLite guard, and accepted T01 on 3 December 2026 (SQLite scope). | — | — |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_000019_align_users_for_platform_accounts.php` applied in SQLite batch 12. Disposable Laravel migrations and focused suite completed. | — | — |
| 04 | Model | VERIFIED | `app/Models/User.php`. Focused service and HTTP tests exercise the mapping. | — | — |
| 05 | Database tests | VERIFIED | Locale FK actions, uniqueness, scope CHECK and the scope guard verified on SQLite; guard applied to the workspace database. | PostgreSQL not run. | — |
| 06 | Validation | PARTIAL | PlatformAccounts validates normalized identifiers, active locale, password policy and fixed scope. Profile/settings use separate requests. | Confirm request-boundary and service validation coverage against the approved contract. | T11 |
| 07 | Service | PARTIAL | T02 self-service closure now deactivates the authenticated account in a transaction and preserves tutorial progress, assignments and historical references. Focused regressions passed. | Verify the broader administrator-managed removal lifecycle. | T02 |
| 08 | Authorization | PARTIAL | PlatformAccounts reauthorizes the maintainer and restricts privileged email changes to the platform owner or account holder. PrivilegedAccountEmailTest passed for role holders, configured access lists and branch-role accounts. | Verify concurrent role/email updates and session revocation across supported drivers. Account maintenance grants no branch membership. | T01, T08 |
| 09 | Audit | PARTIAL | Existing account and login events remain. Task 01 adds a signed `user.account_closed` event and verifies historical signatures, actor and entity IDs, result, timestamp and rollback when audit recording fails. | Complete broader account audit verification. | T07 |
| 10 | Controller/routes | VERIFIED | Registered routes and focused HTTP tests confirm protected entry points. See routes/platform-users.php; routes/clinics.php and the route matrix. | — | — |
| 11 | Listing | PARTIAL | Separate platform and clinic account lists. Clinic list derives the clinic name from memberships. Evidence in app/Http/Controllers/Platform/UserController.php; app/Http/Controllers/Platform/ClinicUserController.php. | Complete acceptance for listing behavior and associated controls. | T13 |
| 12 | Search | PARTIAL | Account search includes username, name and email. | Approve field scope and extend search tests. | T13 |
| 13 | Sorting | PARTIAL | Allowlisted columns and stable ID tie-breaker; platform also offers last login. | Confirm required sorting behavior and direct coverage. | T13 |
| 14 | Filtering | PARTIAL | Active/inactive status in separate platform/clinic lists. | Verify complete supported filter and scope behavior. | T13 |
| 15 | Pagination | PARTIAL | Platform 25 and clinic 20 per page with query retention. | Verify paging through concurrent changes and any supporting lists. | T13 |
| 16 | React interface | PARTIAL | Separate account forms, status and locale controls; no user calendar, numbering or time-zone controls. See `resources/js/pages/platform/security/users/index.tsx` and the tenant clinic-users page. | Interactive browser acceptance and any outstanding approved controls remain. | T13 |
| 17 | Sidebar | PARTIAL | `resources/js/components/app-sidebar.tsx` contains the relevant navigation and permission checks. | Confirm role-specific navigation and approved inherited placement. | T13 |
| 18 | Multilingual | PARTIAL | Every t() key on the page has Dari and Pashto text (checked 1 Dec) | RTL/LTR not checked in a browser | T12 |
| 19 | Reports | AWAITING APPROVAL | No dedicated P03 PDF/XLSX route found. | Owner reporting decision outstanding. | T15 |
| 20 | Backend testing | PARTIAL | Focused disposable SQLite rerun passed 41 tests with 670 assertions, including PrivilegedAccountEmailTest and clinic account and membership acceptance. | Add deletion lifecycle, reset-link regression and cross-driver session tests. | T01, T02, T08, T14 |
| 21 | Frontend testing | PARTIAL | clinic-users.test.tsx only | Platform users page has no component test; no browser run | T13 |
| 22 | Database acceptance | VERIFIED | Current focused suites ran fresh migrations on disposable in-memory SQLite and passed. | — | — |
| 23 | Final approval | AWAITING APPROVAL | Inspection and task list ready for owner review. | Owner decisions, remaining delivery and explicit acceptance pending. | T17 |
| 24 | CRUD | PARTIAL | Existing platform and clinic maintenance remains. T02 verifies password-confirmed self-service closure by deactivation, protection of the platform owner and retention of linked records. | Complete acceptance of the administrator-managed account lifecycle and the remaining Users CRUD workflow. | T02 |

#### Status after the nine accepted tasks (3 December 2026)

T01-T08 and T10 are accepted within the SQLite scope; each has its own record below. This supersedes the checkpoint table above wherever that table still points to those tasks. P03.03 as a whole is **not** signed off: listing, search, sorting, filtering, pagination and sidebar acceptance, browser and RTL checks, native-speaker review, Users page component tests, last-administrator protection, refused-operation auditing, reporting (Step 19), PostgreSQL and final approval (Step 23) remain open. Latest full backend run: 871 passed, 12,070 assertions. Nothing is committed.

#### Original 19-task roadmap tracker

| ID | Status | Evidence or next gate |
| --- | --- | --- |
| T01 | ACCEPTED | Accepted by the owner on 3 December 2026, SQLite scope. Scope guard applied to the workspace database (batch 60). |
| T02 | ACCEPTED | Accepted by the owner on 3 December 2026, SQLite scope. Deletion guard applied to the workspace database (batch 61). |
| T03 | ACCEPTED | Accepted by the owner on 3 December 2026, SQLite scope. |
| T04 | ACCEPTED | Accepted by the owner on 3 December 2026, SQLite scope. |
| T05 | ACCEPTED | Platform and clinic authentication. Accepted by the owner on 3 December 2026, SQLite scope. |
| T06 | ACCEPTED | User scope validation. Accepted by the owner on 3 December 2026, SQLite scope. |
| T07 | ACCEPTED | Username and email validation. Accepted by the owner on 3 December 2026, SQLite scope. |
| T08 | ACCEPTED | Password security. Accepted by the owner on 3 December 2026, SQLite scope. |
| T10 | ACCEPTED | Preferred locale validation. Accepted by the owner on 3 December 2026, SQLite scope. |
| T09 | EXCLUDED | Optional MFA not implemented, by owner instruction. |
| T13 | PENDING | Broader account lifecycle authorization. |
| T16 | PENDING | Last-eligible-administrator and lockout prevention. |

#### Users follow-up tracker (5 December 2026)

| Item | Status | Evidence or next gate |
| --- | --- | --- |
| Step 6 audit boolean serialization defect | RESOLVED AND ACCEPTED | Written owner acceptance on 5 December 2026; focused 2 tests/38 assertions and full Step 6 48 tests/1,024 assertions on disposable SQLite. This is not T19 acceptance. |
| T11 — User preferences | IMPLEMENTED; VERIFICATION FOLLOW-UP OPEN | Next task: verify the existing self-service Profile preference controls interactively in English LTR, Dari RTL and Pashto RTL on disposable data, then request explicit T11 acceptance. Reuse existing backend and component evidence. |
| T12 — Last-login tracking | PENDING TASK-SPECIFIC VERIFICATION | Tracking exists; defer until T11 acceptance. |
| T19 — Users audit logging | NOT ACCEPTED | Defect-specific acceptance does not close broader audit requirements or the Users module. |

#### T02 - Self-service account closure (3 December 2026)

- **Implemented and verified.** The owner approved deactivation for self-service closure. The existing profile endpoint requires authentication, verified email where applicable and the current password. It rechecks the password against the locked user record, rejects closure for the configured platform owner and limits the operation to the authenticated account.
- The transaction sets `is_active = false`, clears the remember token, writes a signed `user.account_closed` event, revokes password reset tokens and stored passkeys, and removes every session for the user on the configured database session driver. It signs out the current browser and clears its Inertia history after commit. The account and its tutorial, role, branch, employee, cross-border approval and announcement relationships are retained.
- The configured development session driver is `database`. The active-user provider continues to block closed accounts on protected routes. Physical purge for other session drivers and their behavior after a possible administrative reactivation are pending broader session-lifecycle verification. The T02 self-service regression verified rollback when the mandatory signed audit insert failed in the supported single-database configuration.
- **Actual verification:** preflight confirmed `testing`, SQLite `:memory:`, no backing file, foreign keys enabled and configuration cache off. The session and password-reset repositories resolved to that same connection. The Laravel regression run passed **68 tests with 1,366 assertions**. Three React component tests passed for English, Dari and Pashto. Backend tests also verified the localized incorrect-password response. TypeScript passed. Browser verification and a production build were outside this Task 01 run.
- **Files:** `ProfileController.php`, `ProfileDeleteRequest.php`, the profile page and `close-account.tsx` (replacing `delete-user.tsx`), `password-input.tsx`, the Dari and Pashto dictionaries and the focused regressions. Adjusted affected branch membership, employee, announcement and cross-border approval tests to verify retained history under closure.
- The previous HTTP 500 and physical-deletion expectations are historical. Task 02 and Step 23 remain pending. No persistent database write, foreign-key change or migration change was made.

#### T04 - Session revocation: inspection (3 December 2026)

- **Existing:** administrative deactivation and self-closure rotate or clear the remember token and delete the account's rows from the configured `database` session table. `EnsureActiveAccount` and the active-user provider refuse inactive accounts on every driver. The configured and example driver is `database`.
- **Gap 1 (from code, not reproduced):** a password change in settings revokes no other session and does not rotate the remember token. No `AuthenticateSession` middleware is registered.
- **Gap 2 (from code, not reproduced):** a password reset rotates the remember token (Fortify) but leaves existing sessions signed in.
- **Gap 3:** on non-database drivers sessions are not purged, so an unused session could resume after reactivation.
- **Missing tests:** several simultaneous sessions, password change, password reset, and a stale session after reactivation.
- **Proposed, awaiting owner approval:** one shared revocation step used by deactivation, closure, password change (keeping the current session) and password reset (all sessions), rotating the remember token; declare the `database` session driver required and refuse other drivers outside testing. No schema change. Supporting other drivers instead would need a per-user session version column.
- **Approved and implemented (3 December 2026):** one `SessionRevocation` step serves deactivation, self-closure, password change (keeps the current session) and password reset (ends all). Password change and reset rotate the remember token. Outside `testing`, application boot refuses a session driver other than `database`. This supersedes "awaiting owner approval" above. No migration.
- **Files:** `app/Services/Users/SessionRevocation.php`, `app/Services/Users/PlatformAccounts.php`, `ProfileController.php`, `SecurityController.php`, `ResetUserPassword.php`, `AppServiceProvider.php`, `tests/Feature/SessionRevocationTest.php`.
- **Verification:** `SessionRevocationTest` passed 5 tests with 23 assertions. The first full-suite run had 1 failure (`BranchWorkingHoursTest`, "Not a valid Inertia response"); that class then passed three times alone and the full suite passed 833 tests with 11,795 assertions. `public/build` was modified around the first run, a likely but unconfirmed cause.
- **Limits:** no browser or multi-device check. A deployment configured with another session driver will now fail to start. No interface or translation change.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope, with the browser and multi-device limits above.

#### T03 - Account activation and deactivation: inspection (3 December 2026)

- **Existing:** `PlatformAccounts::setActive` (clinic accounts inherit it) authorizes and reauthorizes under lock, restricts scope, protects the platform owner, refuses self-deactivation, rotates the remember token, removes database-driver sessions and writes signed `user.activated` / `user.deactivated` events. Inactive accounts are refused at login and on resumed sessions.
- **Gap 1 (from code):** administrative deactivation keeps password reset tokens, so an unexpired token is usable again after reactivation. Self-closure deletes them; `setActive` does not.
- **Gap 2 (policy):** a self-closed account and an administrator-deactivated one are indistinguishable, so any account maintainer can reactivate a closed account.
- **Gap 3 (policy):** privileged accounts (role holders, listed maintainers) may be deactivated or reactivated by any account maintainer; only their email change is restricted.
- **Missing tests:** reactivation followed by login, clinic deactivation blocking login, owner protection on the status route, reset token after reactivation.
- **Proposed, awaiting owner decision:** delete reset tokens on deactivation and keep passkeys; let only the platform owner change the status of privileged accounts; decide whether closed accounts may be reactivated (distinguishing them durably would need a schema change); add the missing tests.
- **Deferred:** other session stores and stale-session restoration stay with T04. Auditing refused status changes is an audit-policy decision.
- **Evidence:** existing `PlatformAccountsTest` and `ClinicUserTest` ran within the full backend suite for T02 (822 passed). No file other than this review changed for T03.
- **Approved and implemented (3 December 2026):** deactivation deletes password reset tokens and keeps passkeys; only the platform owner may change the status of a privileged account, or reactivate an account its holder closed. This supersedes "awaiting owner decision" above, and its statement that telling closed accounts apart needs a schema change: closure is read from the append-only audit log (latest `user.account_closed` or `user.activated`), with no schema change. An account closed without that signed event is treated as ordinarily deactivated.
- **Files:** `app/Services/Users/PlatformAccounts.php`, `lang/fa-AF.json`, `lang/ps-AF.json`, `tests/Feature/AccountStatusTest.php`.
- **Verification:** `AccountStatusTest` passed 6 tests with 42 assertions; the full backend suite passed 828 tests with 11,772 assertions on in-memory SQLite; TypeScript passed; the `clinic-users` and `close-account` component tests passed 5 tests.
- **Frontend and localization:** both account pages already display the status error. Two messages added in Dari and Pashto; native-speaker review and browser verification were not done.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope, with the browser and translation-review limits above.

#### T02 - Account deletion and dependency protection: remaining items (3 December 2026)

- **Administrative removal:** no route or service deletes an account. Platform and clinic pages only deactivate. The only account `DELETE` route is `settings/profile`, which deactivates (the other, `platform/security/user-roles`, removes a role assignment).
- **Dependency defect (confirmed on in-memory SQLite):** a direct model delete of an account holding only a platform role and a passkey succeeds and silently removes both through `ON DELETE CASCADE` (`user_roles.user_id`, passkeys). Restrictive foreign keys protect other history only. Root cause: nothing refuses physical deletion of `users`.
- **Missing coverage:** no test asserts that administrative removal is unavailable or that physical deletion is refused. Refused self-closure (wrong password, platform owner) writes no audit event.
- **Proposed, awaiting owner approval:** keep deactivation as the only removal; add an additive SQLite migration refusing `DELETE` on `users` and insert replacement of an existing id, username or email, with rollback and tests. `TutorialTest` and `BranchMembershipTest` already expect a direct user delete to fail, so they should still pass; this is not yet run with a guard. Audit of refused closures is an audit-policy decision. Last-administrator protection stays with roadmap T16.
- **Regression:** `ProfileUpdateTest`, `PlatformAccountsTest` and `ClinicUserTest` passed 20 tests with 473 assertions. No application file or migration changed for T02 in this step.
- **Implemented (owner approved 3 December 2026):** `2026_12_03_020000_protect_users_from_deletion` refuses `DELETE` on `users` and insert or update replacement of an existing id, username or email, on SQLite. Rollback drops only its three triggers. PostgreSQL protection is deferred. A later rebuild of the `users` table must recreate the triggers. This supersedes the "awaiting owner approval" wording above.
- **Verification:** `UserDeletionGuardTest` passed 5 tests with 39 assertions. The full backend suite passed 822 tests with 11,730 assertions on in-memory SQLite. Pint was run on both new files.
- **Deployment (owner approved):** backed up to `database/database.sqlite.before-user-delete-guard-20261203-121343`, then applied only this migration (batch 61). Triggers went from 158 to 161, table data outside `migrations` is unchanged, integrity check is `ok`, foreign-key violations are zero and nothing is pending.
- **Frontend and translations:** no interface change; not applicable.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope. Auditing of refused closures remains an audit-policy decision.

#### T01 - Schema and foreign key reconciliation (3 December 2026)

**Status: Accepted 3 December 2026 (SQLite scope).** The baseline amendments and additive guard are approved. See the deployment record under Step 09. The current SQLite table has 16 columns. The original table and Fortify columns are in batch 1, the platform-account alignment is in batch 12, and the branch membership, one-clinic, platform role scope and employee guards are recorded in batches 43, 50, 52 and 53.

| Baseline field | Applied SQLite definition | Reconciliation |
| --- | --- | --- |
| `id` | `INTEGER PRIMARY KEY AUTOINCREMENT` | Same field. |
| `clinic_id` | Absent. Clinic association derives from memberships and employee links. | Proposed architectural amendment. Clinic accounts can exist without either link. |
| `username` | Required `VARCHAR`. Unique `BINARY` index. | Same field. Application accounts normalize identifiers and enforce length 64. |
| `password_hash` | Required `password VARCHAR` | Proposed mapping to the Laravel authentication field and hashed cast. |
| `full_name` | Required `name VARCHAR` | Proposed field mapping. |
| `user_scope` | Required `scope VARCHAR` with `CHECK` for platform or clinic and default platform | Proposed field mapping. |
| `email` | Required `VARCHAR`. Unique `BINARY` index. | Same field. Application account maintenance normalizes identifiers and limits email to 255 characters. |
| `preferred_locale_code` | Nullable `locale_code VARCHAR` referencing `locales.code`, `RESTRICT` on update and delete | FK target matches. Proposed field mapping. |
| `is_active` | Required `TINYINT(1)`, default 1, no database boolean-domain check | Same field. Eloquent casts it to boolean. |
| `last_login_at` | Nullable `DATETIME` | Same field. |
| `mfa_enabled` | Absent. Fortify retains nullable secret, recovery codes and confirmation timestamp. | Proposed baseline amendment to accept Fortify state and optional MFA. |
| `created_at` | Nullable `DATETIME` | Same field. |
| `updated_at` | Nullable `DATETIME` | Same field. |

Five additional nullable Laravel fields are `email_verified_at`, `remember_token`, `two_factor_secret`, `two_factor_recovery_codes` and `two_factor_confirmed_at`. Existing authentication uses the session guard, active user provider and password hash verification. Scope and case-normalized login and account writes were covered by the prior 68-test run. The applied SQLite `VARCHAR` declarations do not impose a length limit. Exact-value uniqueness is enforced by the two `BINARY` indexes. Case-variant values written directly through SQL are outside that guarantee. A read-only diagnostic found zero collisions under SQLite ASCII `lower()`.

The 16 incoming FKs all target `users.id`. `RESTRICT` applies on update and delete for announcement creators, branch closure creators, clinic UI translation reviewers, both cross-border approval actor fields, employees, subscription actors, tutorial progress, branch memberships and branch role assigners. Role-permission audit performers and both role-permission request actor fields use update `NO ACTION` and delete `RESTRICT`. Passkeys and the `user_roles.user_id` assignment use update `NO ACTION` and delete `CASCADE`. `user_roles.assigned_by` uses update `NO ACTION` and delete `SET NULL`. The only outgoing FK is the locale FK above. The read-only checks found zero user-related FK violations and zero employee-scope, membership-scope or employee-to-membership clinic mismatches.

The membership and employee triggers check scope and clinic consistency when linking records. The applied `users_scope_assigned_guard` covers existing platform role assignments. The existing platform-role guard remains intact. The approved additive migration, 2026_12_03_010000_protect_linked_clinic_user_scope, adds a SQLite trigger blocking clinic-to-platform changes for users linked to employees or branch memberships. It preserves same-scope and unrelated writes. Rollback only removes the new trigger. PostgreSQL implementation of the new protection is deferred.

**Actual test:** `PlatformAccountsMigrationTest` passed **1 test with 13 assertions** on verified in-memory SQLite with FK enforcement enabled and no configuration cache. It exercised invalid scope rejection and preserved account hashes, verification data and the passkey relationship through migration and rollback. The additive linked-scope guard is implemented and has passed the Step 08 regression below.

**Approved baseline amendments:** Retain the current 16-column users schema, including password, name, scope and locale_code as the approved mappings. Clinic ownership continues through memberships or employee links, and Fortify continues to represent optional MFA state. Keep the existing username and email indexes, collations and application normalization. The three preference fields are deferred to T11. The owner approved the additive SQLite scope guard for implementation and disposable testing.

##### Step 08 - Manual implementation verification

- **Root cause and correction:** ClinicUserScopeIntegrityTest.php imported RefreshDatabase without applying it inside the class. Laravel skipped the database refresh and isolation hook, so all six new cases errored during fixture creation. The test class now declares use RefreshDatabase;. No assertion or migration changes were needed for this correction. PHP lint passed and reflection confirmed the trait, the Tests\TestCase parent and the inherited Laravel setUp().
- **Isolation:** The Laravel preflight confirmed the testing environment, SQLite :memory: with no backing file, foreign-key enforcement enabled and configuration cache disabled. A temporary PHP file avoided the Windows PowerShell inline argument parsing error. That file-based rerun independently produced the same passing counts below.
- **Actual regression results:** The standalone ClinicUserScopeIntegrityTest passed 6 tests with 109 assertions, zero failures or errors, exit code 0. The combined ClinicUserScopeIntegrityTest, PlatformAccountLoginTest and ClinicUserTest run passed 15 tests with 484 assertions, zero failures or errors, exit code 0.
- **Verified behavior:** Employee-only, membership-only, combined, expired and revoked links prevent incompatible scope changes. Rejection preserves scope and dependent records. Unrelated updates remain possible. Rollback and reapplication preserved existing triggers, platform-role protection and records. The regression found no foreign-key violations on disposable SQLite.
- **Remaining gates:** At Step 08, Step 09 and final owner acceptance were pending; see Step 09 below. The new migration ran only on disposable SQLite. Persistent deployment is not authorized. PostgreSQL implementation and runtime verification of the new guard are deferred. T02 has not started.

##### Step 09 - Database integrity verification (3 December 2026)

- **Workspace database (opened read-only):** `PRAGMA integrity_check` returned `ok`; the full `foreign_key_check` returned zero rows. Two users. No invalid scope or `is_active` value, no case-variant username or email collision, and no platform account with an employee or branch membership link. The file hash was unchanged.
- **Schema comparison:** a fresh migration on in-memory SQLite differs from the workspace schema by one object only, the trigger `users_linked_clinic_scope_guard`. No shared table, index or trigger SQL differs (compared with whitespace normalized).
- **Deployment state:** `2026_12_03_010000_protect_linked_clinic_user_scope` is **not applied** to the workspace database. Until it is, a direct write there is not blocked by this guard from changing a linked clinic account to platform scope.
- **Constraint checks (in-memory, isolation verified first):** rejected an unknown locale on insert and update, renaming and deleting a referenced locale, a duplicate username, a duplicate email and an invalid scope. A null locale was accepted. Foreign-key check returned zero rows. Run from a temporary script, not added as repository tests.
- **Regression:** `php artisan test` on `PlatformAccountsMigrationTest`, `ClinicUserScopeIntegrityTest`, `PlatformAccountLoginTest` and `ClinicUserTest` passed 16 tests with 497 assertions, exit code 0.
- **Not applicable:** T01 changes no interface or translation text.
- **Limits:** PostgreSQL not run. SQLite does not enforce `VARCHAR` lengths or an `is_active` domain; these remain as in the approved baseline. No application file or migration was changed.
- **Deployment (owner approved, 3 December 2026):** backed up to `database/database.sqlite.before-scope-guard-20261203-120822` (byte-identical), then applied only `2026_12_03_010000_protect_linked_clinic_user_scope` (batch 60). Afterwards the trigger exists, triggers went from 157 to 158, table data outside `migrations` is unchanged, integrity check is `ok`, foreign-key violations are zero and no migration is pending. The earlier "not applied" statements above describe the state before this step.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope. Other persistent databases need separate approval.

#### T05 - Platform and clinic authentication: Step 02 current behavior verification (3 December 2026)

**Status: Step 02 executed. Final acceptance pending. Next checkpoint: Step 03 (requirements and defect verification).** Branch `fix/privileged-account-email`, uncommitted working tree. No application file, test or migration was changed.

##### Isolation (verified before PHPUnit)

A temporary PHP preflight outside the repository applied the `phpunit.xml` environment and booted Laravel: `APP_ENV=testing`; effective driver `sqlite`, database `:memory:`; `PRAGMA database_list` showed only `main` with no file; `PRAGMA foreign_keys=1`; configuration not cached; resolved URL, read and write overrides empty; session, cache and mail `array`; queue `sync`; reset tokens use the default connection. The shell had no inherited `APP_*`, `DB_*` or `SESSION_*` variables, and there is no `.env.testing` or `phpunit.xml.dist`. All 18 suites apply `RefreshDatabase` (reflection) and a source scan found no connection override. No shell environment variable was set.

The development `database.sqlite` was last written at 11:54:56 local time; the first test log was created at 12:01:14 and the timestamp was unchanged at 12:03. A hash comparison was not obtained because another process held the file.

##### Regression results

Each suite ran separately from the repository root in Windows PowerShell:

`php vendor/bin/phpunit tests/Feature/<Suite>.php --colors=never --display-skipped --testdox --log-junit <scratch>/<Suite>.xml`

| Suite (`tests/Feature/`) | Tests | Assertions | Failures | Errors | Skipped | Exit |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Auth/AuthenticationTest | 6 | 13 | 0 | 0 | 0 | 0 |
| PlatformAccountLoginTest | 4 | 71 | 0 | 0 | 0 | 0 |
| PlatformAccountsTest | 2 | 70 | 0 | 0 | 0 | 0 |
| ClinicUserTest | 5 | 304 | 0 | 0 | 0 | 0 |
| ClinicAccessAcceptanceTest | 6 | 82 | 0 | 0 | 0 | 0 |
| BranchMembershipTest | 7 | 146 | 0 | 0 | 0 | 0 |
| Settings/ProfileUpdateTest | 13 | 99 | 0 | 0 | 0 | 0 |
| PrivilegedAccountEmailTest | 6 | 60 | 0 | 0 | 0 | 0 |
| DashboardTest | 2 | 3 | 0 | 0 | 0 | 0 |
| Auth/PasswordResetTest | 5 | 10 | 0 | 0 | 0 | 0 |
| Auth/EmailVerificationTest | 7 | 18 | 0 | 0 | 0 | 0 |
| Auth/VerificationNotificationTest | 2 | 6 | 0 | 0 | 0 | 0 |
| Auth/PasswordConfirmationTest | 2 | 10 | 0 | 0 | 0 | 0 |
| Auth/TwoFactorChallengeTest | 4 | 35 | 0 | 0 | 0 | 0 |
| Auth/RegistrationTest | 1 | 6 | 0 | 0 | 0 | 0 |
| Settings/SecurityTest | 6 | 71 | 0 | 0 | 0 | 0 |
| AuditLogTest | 8 | 92 | 0 | 0 | 0 | 0 |
| PlatformRoleAccessTest | 5 | 44 | 0 | 0 | 0 | 0 |
| **Total** | **91** | **1,140** | **0** | **0** | **0** | **all 0** |

Rate limiting, logout and session tests are inside these suites. No browser, frontend, PostgreSQL or database-session-driver login run was made. Laravel skips CSRF verification in tests.

##### Verification matrix

"Source" means read in code and not exercised by a test.

| Requirement ID | Authentication requirement | Test evidence | Actual result | Status | Remaining action |
| --- | --- | --- | --- | --- | --- |
| P-01 | Platform login by username and email, case-normalized and trimmed | PlatformAccountLoginTest (any case) | Four variants sign in | VERIFIED | None |
| P-02 | Reject wrong password, unknown and blank login | PlatformAccountLoginTest; AuthenticationTest | Error on `email`, guest | VERIFIED | None |
| P-03 | Reject inactive account | PlatformAccountLoginTest; PlatformAccountsTest | Rejected; resumed session and old remember token refused | VERIFIED | Revocation breadth stays T04 |
| P-04 | Reject closed account | ProfileUpdateTest (closure revokes credentials) | Login by email rejected | VERIFIED | Username after closure not separately asserted |
| P-05 | Platform dashboard access | DashboardTest; PlatformAccountLoginTest | Guest redirected; user gets 200 or `/dashboard` redirect | VERIFIED | D01 |
| P-06 | Platform user refused unauthorized resources | PlatformRoleAccessTest | 403 on platform pages without a grant | PARTIALLY VERIFIED | No test sends a platform account to a clinic branch gate; source requires clinic scope |
| P-07 | Login rate limiting | AuthenticationTest (rate limited) | 429 after the counter is preset to 5 | PARTIALLY VERIFIED | Test real repeated attempts, reset on success, username/email keys, throttled audit row |
| P-08 | Remember me | None for login with `remember` | Not exercised. Source passes the flag to the guard | NOT COVERED | Test recaller cookie, resume, logout invalidation |
| P-09 | Session regeneration on login | None | Source: guard and Fortify regenerate | NOT COVERED | Assert session ID changes |
| C-01 | Clinic login | ClinicAccessAcceptanceTest | Username `staff` signs in and reaches `/dashboard` | VERIFIED | None |
| C-02 | Clinic login by email and case variants | None for a clinic-scope account | Source: same callback, no scope filter | PARTIALLY VERIFIED | Add clinic-scope email case |
| C-03 | Clinic account refused by platform pages | ClinicUserTest (no platform page or action); PlatformRoleAccessTest | 403/404 on every `platform/` route, open access on | VERIFIED | There is no separate platform login portal: authorization only (D01) |
| C-04 | Account without membership | ClinicAccessAcceptanceTest (multiple memberships) | 403 on the branch gate | VERIFIED | Dashboard sign-in without membership is allowed (source) |
| C-05 | Active membership access | ClinicAccessAcceptanceTest; BranchMembershipTest | 200 and granted permission | VERIFIED | Gate is a test-only route; no clinic-facing screen exists |
| C-06 | Suspended or revoked membership refused | ClinicAccessAcceptanceTest; BranchMembershipTest | 403 over HTTP; access service false | VERIFIED | None |
| C-07 | Expired or not-yet-started membership refused | BranchMembershipTest (UTC period) | Access service false | PARTIALLY VERIFIED | No HTTP gate assertion |
| C-08 | Unauthorized branch and cross-clinic | ClinicAccessAcceptanceTest | 403 other and foreign branch; 404 wrong clinic/branch pair | VERIFIED | None |
| C-09 | Suspended clinic or branch denies access | BranchMembershipTest (inactive parents) | Access service false | PARTIALLY VERIFIED | No HTTP gate assertion; sign-in itself is not blocked |
| C-10 | Closed clinic or branch denies access | None for access (closed is tested for grants and role listing) | Source excludes `closed` | NOT COVERED | Add access-denial cases |
| C-11 | No automatic privilege assignment | ClinicAccessAcceptanceTest; ClinicUserTest | New account gets 403 on the gate; self-escalation 403 | PARTIALLY VERIFIED | No direct zero-rows assertion on `user_roles`, memberships and branch roles after creation |
| S-01 | Existing `/dashboard` behavior | DashboardTest | `auth` only; both scopes share it (no `verified`, no scope check) | VERIFIED | D01 |
| S-02 | Post-login redirects, both scopes | PlatformAccountLoginTest; PlatformAccountsTest; ClinicAccessAcceptanceTest | Platform asserts `/dashboard`; clinic asserts only a redirect | PARTIALLY VERIFIED | Assert clinic target; intended-URL redirect untested |
| S-03 | Logout | AuthenticationTest | Redirect home, guest | VERIFIED | None |
| S-04 | Session invalidation and CSRF token regeneration on logout | None | Source: Fortify calls `invalidate` and `regenerateToken` | NOT COVERED | Assert both |
| S-05 | Failure messages | PlatformAccountLoginTest | Generic error on `email`; message text not asserted; no distinct account-status message | PARTIALLY VERIFIED | Localization defects L1-L3 |
| S-06 | Email verification compatibility | EmailVerificationTest; VerificationNotificationTest; PlatformAccountLoginTest | Passed | VERIFIED | Real mail delivery not verified (log mailer previously recorded) |
| S-07 | Password reset compatibility | PasswordResetTest | Request, screen, valid and invalid token pass | PARTIALLY VERIFIED | Inactive/closed reset refusal, login with new password, reset audit, localization |
| S-08 | Two-factor challenge compatibility (optional MFA retained) | TwoFactorChallengeTest; AuthenticationTest; SecurityTest | Passed; nothing changed. Passkeys are not in the enabled feature list | VERIFIED | None |
| S-09 | Login success and failure audit | AuditLogTest (outcomes, fails closed) | Both recorded, no credentials; login fails if audit storage fails | VERIFIED | D03 |
| S-10 | Rejected-authentication audit coverage | AuditLogTest; TwoFactorChallengeTest | Wrong password and failed second factor covered | PARTIALLY VERIFIED | Inactive, unknown and throttled rows untested; failure rows carry no account ID |
| S-11 | Logout audit | None | Source: no `Logout` listener, no event recorded | AWAITING APPROVAL | D02 |
| S-12 | Localization (en, Dari, Pashto) | Dictionary and source check; preflight translation lookup | Auth messages stay English in fa-AF and ps-AF | FAILED | L1-L3 |
| S-13 | Safe reactivation and comprehensive session revocation | Out of scope | Not established by login tests | NOT APPLICABLE | T03, T04 |

##### Confirmed defects (localization only; no functional failure reproduced)

- **L1.** `auth.failed` resolves to English in `fa-AF` and `ps-AF` (preflight lookup). `passwords.sent`, `passwords.user` and `passwords.reset` do the same.
- **L2.** `resources/js/pages/auth/login.tsx` translates only the "Email or username" label. "Log in" (head and button), "Password" and its placeholder, "Remember me", "Forgot your password?", and the layout title and description are hardcoded English. `auth-simple-layout.tsx` does not translate them.
- **L3.** `forgot-password.tsx`, `reset-password.tsx`, `verify-email.tsx` and `confirm-password.tsx` do not use the translation hook.

##### Localization gaps

- Keys absent from both `fa-AF.json` and `ps-AF.json`: `auth.failed`, `passwords.*`, "Log in", "Log in to your account", the login description, "Remember me", "Forgot your password?", "Forgot password", "Email password reset link", "Or, return to", "Reset password", "Please enter your new password below", "Email verification", "Resend verification email", "Forbidden", "Page Expired", "Too Many Attempts.".
- No `lang/fa-AF` or `lang/ps-AF` PHP message files and no `validation.required` key, so login required-field validation is expected in English (source inference). The 403, 419 and 429 pages are framework defaults.
- Already present but unused on hardcoded pages: "Password", "Email", "Email address", "Confirm password". "Log out" is translated in the user menu but hardcoded on the verify-email page. Logout has no message.
- `en.json` is empty by design: English is the source text. No translations were added.

##### Observations to confirm in Step 03 (source only, not verified defects)

- The reset-link request returns a distinct "can't find a user" error, which can reveal whether an active account exists.
- The login limiter keys on the submitted identifier plus IP, so username and email give one account two buckets.
- The login callback checks the password hash only for a found, active user, so response time may differ.
- Clinic or branch suspension and closure do not block sign-in; they deny branch authorization only.

##### Missing regression coverage

Remember-me; session ID and CSRF token rotation; clinic email/case login and redirect target; closed clinic/branch access denial and HTTP denial for expired and suspended parents; platform account at a clinic gate; real rate-limit sequence and its audit row; rejected inactive/closed/unknown audit rows; password-reset refusal, audit and follow-up login; no-automatic-assignment row assertions; localized failure messages; any login-page frontend test.

##### Pending owner decisions (all open)

- **D01.** Does the shared `/dashboard` satisfy portal separation, or are separate landing pages needed? Verified today: both scopes land on it; platform pages are protected by authorization.
- **D02.** Does ordinary successful logout need a signed audit event? None is recorded today.
- **D03.** Existing events: `auth.login` success and failure, `auth.mfa` failure, `user.password_reset`, `user.email_verified`, MFA, recovery-code and passkey changes, `user.account_closed`. Candidates for genuinely missing security events: password-reset link request (low priority) and the target account on failed or throttled logins (an enrichment, not a new event). Logout is D02.

Optional MFA and passkey settings are retained unchanged. T01 (integrity sign-off, persistent deployment) and T02 (administrative removal and refusal coverage) remain open; T03 and T04 remain pending. T06, T07 and T08 were not started.

##### Step 03 and implementation (3 December 2026)

- **Owner approved:** fix L1-L3 and add the missing tests; keep the shared `/dashboard` (D01 closed); record a signed `auth.logout` event (D02); give the same answer to every reset-link request; add no other audit events (D03 closed); leave MFA and passkeys unchanged.
- **Implemented:** `auth.logout` for explicit sign-out (an audit storage failure is reported and does not block sign-out); unknown, inactive and throttled reset requests answer like a sent link, with a neutral message in `lang/en/passwords.php`, Dari and Pashto; login, forgot, reset, verify and confirm pages and the auth layout use translation; Dari and Pashto auth messages and labels added. `lang/en.json` stays empty.
- **Tests added:** `AuthenticationAcceptanceTest` (clinic email login, remember me, session and token rotation, logout audit, real rate limit, uniform reset answer, translated failure), a closed and suspended clinic/branch HTTP case in `ClinicAccessAcceptanceTest`, and `auth-pages-localization.test.tsx` (forgot-password page only).
- **Verification:** full backend suite 844 passed (11,885 assertions) on in-memory SQLite; component tests 163 passed; type check passed. An earlier backend run failed once because entries had been put in `lang/en.json`; they were moved.
- **Limits:** no browser or RTL check; no native-speaker review; lint not run. Reset-request response time can still differ between existing and unknown accounts. Login timing and the separate username/email rate-limit buckets are unchanged. Validation messages and the 403, 419 and 429 pages are still English.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope, with the limits above. This supersedes the "pending" statuses in the Step 02 record.

#### T06 - User scope validation: inspection (3 December 2026)

- **Existing:** scope `CHECK`; account services accept only their own scope and never change it; scope is not mass assignable; `user_roles` accepts platform users and platform roles only; platform-role and linked-clinic guards block incompatible scope changes; `PlatformAccess` requires an active platform account; branch access requires a clinic account.
- **Defect (confirmed on in-memory SQLite):** with a clinic account placed in the owner id, every maintainer and viewer list and master-data open access switched on, 94 of 95 defined abilities were refused and `platform.permissions.view` was allowed. Root cause: the `permissions.viewer_ids` branch of that gate checks neither scope nor active state.
- **Missing tests:** a sweep over all abilities for a clinic account and an inactive account; a platform account at a branch gate.
- **Proposed, awaiting owner approval:** require an active platform account for the viewer list and add the two tests. No migration.
- **Approved and implemented (3 December 2026):** the viewer list now requires an active platform account (`app/Providers/AppServiceProvider.php`); `UserScopeAuthorizationTest` sweeps every defined ability for a clinic and an inactive account and checks a platform account at a branch gate. This supersedes "awaiting owner approval" above.
- **Verification:** the new tests passed 4 tests with 6 assertions. The first full run had 1 failure (`LicenseTypeTranslationTest`, "Not a valid Inertia response"); the class passed alone and the full suite then passed 848 tests with 11,891 assertions. `public/build` was rewritten during the first run, a likely cause. No interface or translation change.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope.

#### T07 - Username and email validation: inspection (3 December 2026)

- **Existing:** account maintenance trims, NFC-normalizes and lower-cases username and email; username is limited to 64 characters of `a-z 0-9 . _ -` starting alphanumeric (so it cannot look like an email); email is format-checked, limited to 255; both are unique, with a database unique index and a handled race. Profile and reset requests lower-case email. Login accepts either identifier in any case.
- **Gap 1 (from code, not reproduced):** self-service profile update does not handle a concurrent duplicate email, so the unique index would surface as a server error.
- **Gap 2:** username and email validation messages are English for Dari and Pashto users (no translated validation messages).
- **Gap 3 (from code):** the self-service profile name skips the safe-text check that account maintenance applies.
- **Already accepted at T01:** SQLite does not enforce widths, and direct SQL can store case variants.
- **Missing tests:** username format and length boundaries, email length, profile duplicate race, translated messages.
- **Proposed, awaiting owner approval:** handle the profile race, add translated field messages to account and profile validation, apply the safe-text rule to the profile name, and add the tests. No migration.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope, with the limits above.

#### T08 - Password security: inspection (3 December 2026)

- **Existing:** passwords are stored through the `hashed` cast and hidden from serialization; changes require the current password and confirmation and are rate limited (6 per minute); reset tokens expire after 60 minutes; sessions are revoked on change and reset (T04); production requires 12 characters with mixed case, numbers, symbols and a breach check.
- **Gap 1 (confirmed with PHP):** bcrypt ignores bytes after the 72nd, so two long passwords sharing the first 72 bytes both verify. No maximum is enforced.
- **Gap 2:** the strong policy applies only when `APP_ENV=production`; any other deployed environment falls back to the framework default of 8 characters.
- **Gap 3 (from routes):** the current-password checks on account closure and password confirmation, and the reset submission, have no route rate limit.
- **Gap 4:** password validation messages are English for Dari and Pashto users.
- **Not proposed:** password history or forced expiry. The breach check calls an external service and does not block when that service is unavailable.
- **Proposed, awaiting owner approval:** reject passwords over 72 bytes; apply the production policy everywhere except `local` and `testing` (breach check stays production only); rate limit the three routes to 6 per minute; translate the password messages; add tests. No migration; existing passwords are unaffected.
- **Approved and implemented (3 December 2026):** new passwords over 72 bytes are refused; the strong policy applies outside `local` and `testing`, with the breach check in production only; account closure, password confirmation and reset submission are limited to 6 per minute each; password validation messages added in Dari and Pashto (the generic `validation.*` entries also translate those rules elsewhere). This supersedes "awaiting owner approval" above. No migration.
- **Verification:** `PasswordSecurityTest` passed 6 tests with 53 assertions; the full backend suite passed 868 tests with 12,044 assertions; the route limits persist through `route:cache`. A first run failed twice because the Fortify route limits were not attached; fixed.
- **Limits:** no browser check or native-speaker review; field names inside generic messages stay in English; the breach check was not run. Sign-in with an existing password longer than 72 bytes is unchanged.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope, with the limits above.

#### T10 - Preferred locale validation: inspection (3 December 2026)

- **Existing:** account maintenance accepts a null or active `locales.code` of at most 20 characters; the database restricts the foreign key on update and delete (T01); the interface uses the preference only when that language is configured and enabled, otherwise the default.
- **Defect (from code, not reproduced):** the clinic users page always resubmits `locale_code`, and the server requires an active language, so editing any field of a clinic account whose language was later disabled would be refused. The platform page avoids resubmitting it, but neither page lists the disabled current value.
- **Gap:** the invalid-language message is not translated.
- **Not covered by this task:** no self-service screen stores a user's preferred language; the language switcher changes the session only.
- **Missing tests:** inactive and unknown values, editing an account whose language was disabled, interface fallback for it.
- **Proposed, awaiting owner approval:** allow an unchanged existing value, still refuse newly choosing a disabled one; list the current value on both pages; translate the message; add tests. No migration.
- **Approved and implemented (3 December 2026):** an unchanged language is not revalidated or rewritten, so a disabled current value is kept; newly choosing a disabled or unknown language is refused with a translated message; the clinic page lists the current value. Correction to the inspection above: the platform page already listed it. This supersedes "awaiting owner approval". No migration.
- **Verification:** `PreferredLocaleTest` passed 3 tests with 26 assertions; full backend suite 871 passed (12,070 assertions); component tests 166 passed; type check passed.
- **Limits:** no browser or RTL check; no native-speaker review; lint not run.
- **Final acceptance:** ACCEPTED by the owner on 3 December 2026, SQLite scope, with the limits above.

### P03.04 roles

#### R1.1 steps 1 and 2: findings and approval request (5 December 2026)

**Step 1 done. Step 2 sent, awaiting written approval. No code, schema or data changed.** This supersedes older counts below.

- **Exists:** both roles migrations, `Role` model, `RoleService` (transaction, signed audit with old and new name), `RoleQuery`, `RoleController`, `routes/roles.php`, `config/roles.php` with `roles:sync` as the seed, refused-write auditing and the React page.
- **Missing against the checklist:** no policy, no Form Request (the service validates inline), no factory, one `platform.roles.manage` ability instead of separate view, create and update.
- **Legacy** (`D:dentaldentalMIS`, migration file only): `id, code(100, globally unique), name(150), scope(30), description, is_system, is_active, created_at, updated_at`; no `clinic_id`.
- **Workspace database (read-only):** 9 roles (7 clinic templates, 1 platform system, 1 platform custom), longest code 16 and name 26, 2 `user_roles`, 0 role permissions and role translations, 0 foreign-key violations. `audit_log_changes` now exists; no retirement storage.
- **Checks:** 7 role-related backend suites, 37 tests and 678 assertions passed on in-memory SQLite (migrations run there); 9 tests in the three role component files passed. No browser run.
- **Dependency:** Clinics is **not signed off**. Its approved changes are implemented but uncommitted, with browser gaps and owner sign-off open.

| Column | Current | Proposed by checklist | Recommendation |
| --- | --- | --- | --- |
| id | integer primary key | BIGINT identity | Keep |
| clinic_id | nullable, SQLite triggers / PostgreSQL FK | nullable FK clinics.id | Keep |
| code | 100 | 40 | Keep 100 |
| name | 150 | 180 | Keep 150 |
| scope | 16, platform or clinic | 40 | Keep 16 |
| is_system | required boolean | required boolean | Keep |

Uniqueness: the existing per-clinic index plus one code space for roles without a clinic satisfies "unique code within clinic".

Approval requested:

- **A1.** Confirm the six columns with current widths; no migration.
- **A2.** Add `RolePolicy`, create and update Form Requests and a `RoleFactory`; add `platform.roles.view`, `.create` and `.update`, with `.manage` still covering all three. This adds permission catalog entries; syncing a persistent database stays a separate owner step.
- **A3.** "Limited to the signed-in clinic": keep role administration platform-only, with clinic accounts denied, because accounts have no signed-in clinic context.
- **A4.** Proceed before the Clinics sign-off, or wait for it. Recommended: sign off Clinics first; A2 touches the same permission files that are uncommitted there.
- **A5.** Leave role retirement (R03, proposal below) outside this checklist.

**Step 2 approved (5 December 2026):** the owner replied "Approve as recommended": A1, A2, A3 and A5 as written, and under A4 Clinics is signed off before Roles is built. Steps 3 to 7 have not started. This reply does not sign off Clinics.

#### R1.1 steps 3 to 7: implementation and results (5 December 2026)

The owner then wrote "I sign off Clinics, start Roles" (recorded in P05-module-review.md). **Implemented, verified and SIGNED OFF by the owner on 5 December 2026 ("I sign off Roles"), SQLite scope, with the open items below. Nothing committed.**

- **Schema (A1):** no migration. Added `RoleFactory`; the seed stays `config/roles.php` with `roles:sync`.
- **Access (A2, A3):** `platform.roles.view`, `.create` and `.update` added, with `.manage` covering all three; `RolePolicy`; Store and Update form requests (shape only; field rules and their audit stay in `RoleService`); the service checks the matching ability. Translations still need `.manage`. Clinic accounts are denied.
- **Screen:** actions follow the abilities (none by default), a loading message, and the translated access-denied page.
- **Defect fixed:** role search missed names with non-ASCII capitals (reproduced by a failing test first).
- **Backend:** full suite 897 passed, 12,598 assertions, in-memory SQLite; role filter afterwards 73 passed, 1,341 assertions. New `RoleAccessTest.php`.
- **Frontend:** 173 component tests and 4 query tests passed; type check and production build passed. One test added to `roles.test.tsx`; its existing renders now pass the abilities explicitly, assertions unchanged.
- **Browser (disposable SQLite):** create, duplicate and invalid code refusal, rename, search, empty state, second page; Dari and Pashto right-to-left list, Dari add form, Pashto 375 px; view-only account sees no actions and gets 403 on create; unprivileged account sees Access denied.
- **Audit:** 13 role events in that database, 0 invalid signatures; integrity `ok`, 0 foreign-key violations. The audit re-run after `audit_logs` is covered, as that table exists.
- **Another clinic:** clinic accounts cannot read or change any role (tests).

**Files:** `app/Models/Role.php`, `app/Models/Permission.php`, `app/Providers/AppServiceProvider.php`, `config/permissions.php`, `bootstrap/app.php`, `app/Policies/RolePolicy.php`, the two role requests, `database/factories/RoleFactory.php`, `routes/roles.php`, `RoleController.php`, `HandleInertiaRequests.php`, `RoleService.php`, `RoleQuery.php`, the roles page, `app-sidebar.tsx`, `global.d.ts`, `roles.test.tsx`, `RoleAccessTest.php`. Four of the first five also hold uncommitted Clinics changes.

**Open:** run the permission catalog sync on the development database (not run; until then the three new permissions cannot be granted there). No native-speaker review; role names stay English until translations are supplied (R04); the browser's "required" tooltip follows the browser language. Edit and translation dialogs not checked right-to-left; PostgreSQL not run; retirement (R03) is outside this checklist.

#### Step 1 read-only refresh (5 December 2026)

- **Current inventory:** Base roles migration `2026_11_22_000020_create_roles_table.php`, clinic-link migration `2026_11_28_070100_link_roles_to_clinics.php`, `app/Models/Role.php`, `routes/roles.php`, `app/Services/Roles/RoleService.php`, and `resources/js/pages/platform/security/roles/index.tsx` remain in place. Do not rebuild.
- **Legacy:** Rechecked the migration-defined fields: `id, code, name, scope, description, is_system, is_active, created_at, updated_at`. Legacy code is globally unique; no direct `clinic_id` is declared in the create migration. No live legacy database was queried.
- **Workspace evidence:** Read-only SQLite confirmed migrations in batches 13 and 20, nine role rows, zero orphaned clinic links and zero scoped FK violations. This supersedes the earlier eight-row snapshot for current counts. No tests or migrations were repeated.
- **Dependency and status:** No final Clinics owner sign-off found in the repository reviews. Roles Step 1 inspection is complete; dependency and overall acceptance are not. Only this report changed; Step 2 and Users T11 were not advanced.

#### R1.1 checklist reconciliation (3 December 2026)

- **Existing:** Base roles and clinic-link migrations, `Role` model, permission-gated `routes/roles.php`, transactional `RoleService`, and the React roles page with search and pagination. Existing migration-seeded templates should be retained; no standalone role factory or seeder was found. The authorized platform catalog can list clinic-owned roles; this does not authorize clinic accounts to browse other clinics or grant themselves access.
- **Legacy migration-defined fields:** `id, code, name, scope, description, is_system, is_active, created_at, updated_at`, from `D:\dental\dentalMIS\database\migrations\2026_10_06_100713_create_roles_table.php`. Legacy code is globally unique; no direct `clinic_id` is declared in that migration. No live legacy database was queried.
- **Schema decision:** All six proposed fields already exist. Current widths are code 100, name 150, scope 16, versus proposed 40, 180, 40. Recommend retaining current widths, per-clinic uniqueness, unique unowned codes, immutable identifiers and existing ownership rules. SQLite uses clinic integrity triggers; PostgreSQL source declares the restrictive FK. A hard 40-character code limit would need preflight and validation changes, not silent truncation.
- **Approval and blockers:** No final clinics sign-off found. Confirm the six-field contract and whether to retain current widths. If exact widths are required, approve a forward migration and handling of existing codes longer than 40. Separately approve the retirement storage and dependent authorization integration below if included. Keep protected template and self-elevation restrictions unchanged.
- **Verification and status:** Prior evidence below covers 44 backend tests (858 assertions), nine component tests and Edge form checks in English, Dari and Pashto. No fresh tests or migrations ran here. Only this report changed. Roles are not accepted; role_permissions implementation has not started under this checklist. This inspection does not accept or advance Users T11.

**2 December 2026 · 14 verified, 9 remaining, 1 approved non-applicable out of 24. Completion is 60.9% of 23 applicable checkpoints. CRUD partial.** Other table assessments and the historical module rollup remain as recorded.

The applied roles table matches the six baseline column names. SQLite has an auto-increment integer primary key, nullable integer clinic_id, required code VARCHAR(100), name VARCHAR(150), scope VARCHAR(16) and is_system boolean with default false. Scope and ownership checks permit platform roles with no clinic, unowned clinic system templates and clinic-owned custom roles. Role codes must use lower-case letters, digits or underscores and begin with a letter. A partial unique index reserves each unowned code once; a composite unique index protects (clinic_id, code), permitting the same custom code in different clinics. The extra unique (id, clinic_id) index supports dependent ownership. SQLite does not enforce name width by declaration, so the service's 150-character rule matters. The baseline clinic relationship is implemented by SQLite triggers rather than a declared FK. PostgreSQL migration source declares a restrictive clinic FK. Detailed schema and extension acceptance remain pending.

Read-only inspection of database/database.sqlite found eight roles (one platform and seven clinic system templates), zero clinic-owned roles, one user_roles association and zero role_permissions, user_branch_roles and role_translations rows. Scoped foreign-key checks returned zero violations. An explicit role-to-clinic join found zero orphaned clinic IDs because the SQLite clinic relationship is trigger-based. The creation and clinic-link migrations are recorded in batches 13 and 20.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Inspected schema, model, services, registered routes, React and role dependencies. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Original six fields and scope uniqueness verified. Roles remain stored under their original identities. | Approve the additive retirement marker and any further cross-scope code reservation. | R01, R03 |
| 03 | Migration | VERIFIED | Applied database/migrations/2026_11_22_000020_create_roles_table.php and 2026_11_28_070100_link_roles_to_clinics.php. Fresh disposable Laravel SQLite tests passed. | — | — |
| 04 | Model | VERIFIED | app/Models/Role.php maps clinic, permissions, user assignments and translations. Model tests verify code, scope, ownership and system status change guards and deletion refusal. | — | — |
| 05 | Database tests | VERIFIED | RoleSchemaTest and 10 standalone constraint assertions passed. Replay used applied DDL plus minimal disposable fixtures. | — | — |
| 06 | Validation | PARTIAL | RoleValidationRules and RoleService enforce code syntax, normalized name, clinic ownership and name-only update. | Generic HTTP Request and inline rules. Confirm whether a clinic-first code can later be reserved globally by a platform role. | R01, R03 |
| 07 | Service | PARTIAL | Scoped and authorized create/rename and system catalog handling passed. Clinic permission and translation restrictions are retained under the approved policy. | Implement retirement after schema and integration approval. | R03 |
| 08 | Authorization | VERIFIED | Direct and HTTP writes require platform.roles.manage. The service reloads and locks the actor, clears request-local permission state and rechecks the gate. Refusal regressions pass. | — | — |
| 09 | Audit | PARTIAL | Creation and renaming carry signed event and change evidence on disposable SQLite. Unauthorized, protected-template and immutable-identifier refusals have signed reason categories outside the failed write transaction. | Existing audit detail table is absent from the workspace database. Retirement events require the retirement workflow. | R03, R05 |
| 10 | Controller/routes | VERIFIED | Five registered routes below use authentication and platform.roles.manage. Focused HTTP tests passed. | — | — |
| 11 | Listing | VERIFIED | RoleQuery and RoleController include clinic-owned roles and clinic labels. ClinicAccessAcceptanceTest verifies a newly created clinic role appears only to authorized viewers. | — | — |
| 12 | Search | VERIFIED | Server query searches code, canonical name and enabled-language translated names. | — | — |
| 13 | Sorting | VERIFIED | RoleQuery allowlists name, code and scope with deterministic code/ID ties. | — | — |
| 14 | Filtering | VERIFIED | Server filters scope, system/custom kind and translation locale. | — | — |
| 15 | Pagination | VERIFIED | Server pagination retains filters, supported by focused listing tests. | — | — |
| 16 | React interface | PARTIAL | Edge created and renamed a role through the Forms UI with SQLite persistence. The create form was checked with English, Dari and Pashto text. | Clinic translation editing and full keyboard/mobile workflow remain open. | R04, R06 |
| 17 | Sidebar | VERIFIED | AppSidebar gates the Roles link using manageRoles. React regression checks permitted and denied navigation. | — | — |
| 18 | Multilingual | PARTIAL | Fresh Edge forms verified English LTR, Dari RTL and Pashto RTL with native sample text. RoleTranslationTest and the focused run passed with active-locale validation and deterministic fallback. | Workspace role translations remain empty. Supply approved localized labels for currently supported role types. | R04 |
| 19 | Reports | NOT APPLICABLE — APPROVED | Owner explicitly excluded standalone PDF and Excel for P03.04. | — | — |
| 20 | Backend testing | PARTIAL | Disposable SQLite passed 44 tests with 858 assertions. Scope isolation, direct denial, protected templates, permission-grant boundaries and audit detail are covered. | Add retirement, code reservation after retirement, effective revocation and lockout regression cases after implementation. | R03, R05 |
| 21 | Frontend testing | VERIFIED | Nine React tests passed. Edge exercised create and rename and checked the role form in three languages on disposable SQLite. | — | — |
| 22 | Database acceptance | VERIFIED | Disposable Laravel SQLite and the independent schema replay passed. | — | — |
| 24 | CRUD | PARTIAL | Authorized platform and clinic role creation, listing and permitted renaming passed. Existing physical deletion protection remains. | Controlled retirement is approved in principle. Its persistence and integration have no implementation approval yet. | R03 |
| 23 | Final approval | AWAITING APPROVAL | All checkpoints assessed, including CRUD. | Owner acceptance after remaining tasks close. | R08 |

#### Registered routes and integration evidence

Laravel route:list confirmed GET/HEAD and POST /platform/security/roles, PUT /platform/security/roles/{role}, and PUT/DELETE /platform/security/roles/{role}/translations/{locale}. Each uses web, auth and can:platform.roles.manage. The translation DELETE removes localized text only. Role model deletion throws. Dependent associations to inspect before any approved removal include role_permissions, user_roles, user_branch_roles and role_translations, plus role permission requests and audit. The current role assignment and approval tests exercise platform grant restrictions, cross-clinic branch rejection, membership-dependent effective access and revocation. Role creation/rename grants no membership or permission. The service and routes now enforce the same ability.

- **Clinic roles missing from the view:** resolved in the current authorized listing and tested with a disposable clinic role. The workspace has no clinic-owned roles to demonstrate it there.
- **Clinic-role permission changes:** still disabled in RolePermissionScopeGuard. Owner-only diff review, password approval and execution remain enforced for eligible custom platform roles. System templates remain protected.
- **Clinic-owned translations:** still unsupported by RoleTranslations save/remove and the editor. Any expansion needs a tenant-scope decision.
- **Audit:** Create/rename events remain transactional. Refusals are logged outside the service transaction or around the HTTP route gate when that gate denies first. Signed before/after values are available with the existing audit detail table, whose deployment remains pending for the inspected database.
- **Test evidence:** 44 tests and 858 assertions passed against disposable Laravel SQLite, covering RoleTest, RoleSchemaTest, RoleTranslationTest, ClinicAccessAcceptanceTest, PlatformRoleAccessTest, RolePermissionWorkflowTest and the matching UserRoleTest and BranchRoleTest. Nine React tests passed. TypeScript and the isolated production build passed. The build used existing generated routes and skipped Wayfinder regeneration. Fresh Edge confirmed create and rename persistence and the three language form directions. Earlier applied DDL replay verified ten constraints.

#### Prioritized remaining tasks

| Task ID | Checkpoint | Issue | Required action | Priority | Dependency |
| --- | --- | --- | --- | --- | --- |
| R01 | 02, 06 | SQL and service ownership/code rules differ in representation | Approve the schema, cross-scope code reservation, role name and immutable-field contract. Add validation cases. | P1 | Owner, clinics |
| R03 | 02, 07, 09, 20, 24 | Retirement policy approved, schema and integration pending | Approve the additive marker below, then implement revocation, assignment guards, audit and preservation tests. | P1 | Owner, effective access, role grants and memberships |
| R04 | 18 | Workspace role labels are unseeded | Provide approved English, Dari and Pashto labels for existing supported types. Preserve clinic-owned translation restrictions. | P2 | Owner content |
| R05 | 09, 20 | Workspace audit detail table absent; template sync policy open | Approve audit detail table rollout and any remaining system-template sync evidence. | P1 | Audit contract |
| R06 | 16–18, 21 | Keyboard/mobile and navigation denial not exercised in the browser | Complete keyboard/mobile, protected-row and denied-navigation coverage. | P2 | R04 |
| R08 | 23 | Final acceptance pending | Review approved scope and evidence after the remaining checkpoints close. | P3 | R01, R03–R06 |

The owner has approved controlled retirement, retained the clinic-role and protected-template restrictions, and excluded standalone exports. The pending decision is the additive retirement schema and the corresponding dependent integration scope, followed by final acceptance.
#### Additive retirement proposal for owner approval

Add a separate append-only role_retirements table. Keep the six roles columns intact. Proposed fields are role_id as primary key and restrictive FK to roles.id, retired_by as a restrictive FK to users.id, retired_at in UTC, and a bounded reason validated under the audit contract. A database insert guard should reject system templates. Prevent updates and deletion of retirement markers. Keep the original role row and its identifiers so existing scoped unique indexes continue reserving the original code. Preflight the existing schema, triggers and referenced IDs without rewriting stored role or assignment data.

Implement a gated, transactional retirement action after approval. Recheck actor and role inside the transaction, coordinate with writers that assign the role, and verify an independent active administrator retains access. Reject protected templates and changes that remove the last approved recovery path. Write a signed actor, role, clinic, reason, timestamp and before/after event in the same transaction. Keep user_roles, user_branch_roles, role_permissions, role_translations and prior approvals intact for history.

Effective platform and branch permission lookups must exclude retirement markers. Assignment writers must reject marked roles and cached grants must be invalidated at the approved boundary. Membership itself stays unchanged. Role-permission review and execution need explicit integration approval to reject a role retired during an in-flight workflow. No P03.05 or P03.07 code was changed. Run disposable SQLite acceptance for duplicate retirement, code reuse rejection, owner lockout prevention, race behavior, permission loss and dependent row preservation before verifying CRUD.

Current read-only workspace check found eight roles, one platform user-role association and zero role-permission, branch-role and role-translation associations, with no scoped FK violations. Neither role_retirements nor audit_log_changes exists in that workspace database. No migration or real row was changed. The audit detail regression uses the pre-existing supporting migration in disposable tests.

Modified files for this pass are app/Services/Roles/RoleWriteAudit.php, app/Services/Roles/RoleService.php, app/Http/Middleware/AuditRefusedRoleWrites.php, tests/Feature/RoleTest.php and this P03.04 assessment. Refusal reasons are fixed codes, with no rejected submitted value copied into audit details.


### P03.05 role_permissions

#### R1.1 checklist refresh (5 December 2026)

| Step | Status | Evidence or remaining gate |
| --- | --- | --- |
| 1 — Inspect | Complete; Roles dependency open | Current create migration, Role/Permission pivot relations, `routes/role-permissions.php`, workflow services and React review page are in place. Legacy migration defines only `role_id` and `permission_id`, with cascading parent deletes. Permissions has SQLite owner acceptance; Roles has no final sign-off. |
| 2 — Approve | Approved for retained scope | Prior written owner confirmation retains the two-column schema and controlled grant/revoke. No patient-access, permission-policy, or database scope-guard change was approved. |
| 3 — Schema | Verified for SQLite | Read-only workspace check confirmed batch 14, both required columns, composite PK, restrictive delete FKs, and the permission_id index. Scoped FK check returned no violations. Prior disposable migration verification stands. The parent relations represent the pivot; no standalone factory or grant seeder was added. |
| 4 — Access and logic | Verified for existing controlled workflow | Verified-email and owner-only authorization, validated request/approval/execution, transactional changes, signed audit evidence, and protected scopes. No direct editing or expansion to clinic-owned roles or system templates. |
| 5 — Screen | Existing workflow verified; broader acceptance open | Dedicated review screen, not parent-form editing. Prior Edge checks cover grant/revoke and English LTR, Dari RTL and Pashto RTL. Source has validation, empty and processing states. Denied navigation and keyboard/mobile evidence remain open. |
| 6 — Test | Verified from existing results | Disposable SQLite: 31 passed, 443 assertions, including AuditLogTest with audit tables present, workflow, concurrency, and access regressions. No duplicate test run. |
| 7 — Close | Awaiting acceptance | Roles sign-off and final role_permissions owner acceptance are outstanding. No application or data change in this refresh; user_roles not advanced. |

#### R1.1 checklist reconciliation (3 December 2026)

- **Current and legacy schema:** Both define only required `role_id` and `permission_id`, with a composite primary key and FKs to the parent IDs. The legacy migration `2026_10_06_100725_create_role_permissions_table.php` in `D:\dental\dentalMIS` cascades parent deletion; the current migration restricts it and adds a reverse lookup index on `permission_id`. Recommend retaining the current schema, with no additive migration for these two fields. Legacy source was inspected; no legacy database was queried.
- **Owner confirmation and rerun:** Owner confirmed retention of the two-column schema and controlled grant/revoke workflow. No database-level scope guard, patient-access change, or other policy expansion was authorized or implemented. Fresh disposable SQLite run: **31 tests passed, 443 assertions** across workflow, concurrency, audit, clinic access and platform role access. An initial run failed three worker-readiness checks when SQLite PDO was enabled only in the parent PHP process; the rerun shared the PHP configuration with the workers and passed. No persistent database or application code changed. Roles sign-off and final acceptance remain outstanding.
- **Existing:** Parent model relations represent the pivot without a standalone model, factory or seeder. Owner-gated routes, a transactional request/review/approve/execute workflow, protected scopes, signed audit events and a dedicated React review page already exist. Recommend retaining the dedicated reviewer and controlled grant/revoke rather than adding direct parent-form editing.
- **Approval and gaps:** Permissions accepted in SQLite scope; roles not signed off. Workflow scope checks already apply, but the pair constraints only enforce referential integrity and uniqueness. Confirm whether a database scope guard is required and specify the permitted role/permission combinations before proposing one. No clinic-role or system-template grants, patient access, or permission policy changes are approved by this inspection.
- **Evidence and status:** Prior disposable runs include the audit suite: 30 backend tests, 404 assertions; nine React tests; Edge checks of grant/revoke and English LTR, Dari RTL and Pashto RTL. No fresh tests or migrations ran here. Only this report changed. Final acceptance awaits dependency sign-off and written owner approval. Neither `user_roles` nor the next Users task was started.

**2 December 2026 · 11 of 24 verified, 13 remaining, 45.8% complete. CRUD partial pending owner acceptance.** No approved exclusions. This scoped update leaves other assessments and their earlier module rollup as recorded.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Reviewed the pair schema, model relations, protected routes, services, UI and audit dependencies. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Two required IDs match baseline. The composite primary key prevents duplicate pairs and FKs restrict parent deletion. SQLite replay passed seven assertions. | Confirm owner decision on DB-level scope guards and retention policy. | RP01 |
| 03 | Migration | VERIFIED | Applied database/migrations/2026_11_22_093422_create_role_permissions_table.php, batch 14. Fresh Laravel SQLite migrations passed. | — | — |
| 04 | Model | VERIFIED | Role::permissions and Permission::roles expose the association. Workflow tests exercise both directions. | — | — |
| 05 | Database tests | VERIFIED | Earlier seven-assertion disposable DDL replay plus current workflow database constraints, rollback and race tests passed. | — | — |
| 06 | Validation | PARTIAL | Route and service rules validate operation, IDs, password payload, scope, reason, seal, expiry and current assignment. | Approve any additional contract or Form Request refactor. | RP01 |
| 07 | Service | PARTIAL | Active queue and duplicate detection share the expiry predicate. Pending, approved and consumed transitions serialize under two concurrent SQLite connections. | Clinic-role grants and protected template changes remain intentionally unavailable. | RP02 |
| 08 | Authorization | VERIFIED | Route and service use the same owner-only gate. Verified active platform identity, password confirmation and owner relocking are enforced. Protected template, clinic-role and unauthorized permission attempts were covered. | — | — |
| 09 | Audit | VERIFIED | Successful grant/revoke retain signed events and immutable before/after assignment evidence; rejected HTTP writes now emit signed failures after business rollback. Tests verify owner, request ID, failure signatures and unchanged assignment rows. | — | — |
| 10 | Controller/routes | VERIFIED | routes/role-permissions.php exposes protected GET list/review, POST request, POST approval and POST execution. Same owner gate retained. | — | — |
| 11 | Listing | VERIFIED | Controller returns the role permission list and uses the shared active query before its 50-row approval limit. Regression placed 50 expired records ahead of a valid request without hiding it. | — | — |
| 12 | Search | PARTIAL | Escaped server-side permission-code search. | Approve broader labels and localized search if required. | RP03 |
| 13 | Sorting | PARTIAL | Stable permission code order and newest-first request/audit order. | Decide whether to expose selectable sort. | RP03 |
| 14 | Filtering | PARTIAL | Role, assignment state and sensitivity filters exist. | Approve additional history or review-state filters. | RP03 |
| 15 | Pagination | PARTIAL | Permission list paginates at 25, retaining filters. Approval and audit collections are capped at 50. | Decide whether the request and audit histories need pagination and independent access rules. | RP03 |
| 16 | React interface | PARTIAL | Edge completed both workflows in the real parent UI with a verified test owner. | Workspace owner verification remains an operational dependency; keyboard/mobile acceptance is open. | RP04 |
| 17 | Sidebar | PARTIAL | Owner-gated sidebar link exists and sidebar suite passed. | Complete role-permissions-specific navigation denial and accessibility coverage. | RP04 |
| 18 | Multilingual | VERIFIED | Edge rendered English LTR, Dari RTL and Pashto RTL. Existing interface dictionaries are used; permission codes remain stable identifiers. | — | — |
| 19 | Reports | AWAITING APPROVAL | No role permission export route. | Decide whether any restricted PDF/Excel output is approved. | RP05 |
| 20 | Backend testing | PARTIAL | 30 passed with 404 assertions, including request, approval and execution races, expiry, queue release, scope, failure audit and rollback. | Approve any additional rejected-event detail or retention cases and complete those tests. | RP01, RP06 |
| 21 | Frontend testing | VERIFIED | Two React suites passed nine tests. Edge verified request, diff review, password confirmation, execution and persistence for grants and revocations on disposable SQLite. | — | — |
| 22 | Database acceptance | VERIFIED | Fresh Laravel runs used disposable SQLite, including a separate two-worker database per race. | — | — |
| 24 | CRUD | PARTIAL | Create by approved grant, read in the scoped list, update by diff review and approval, and delete by approved revocation all exercised. No direct pair editing. | Owner acceptance of the controlled lifecycle remains outstanding. | RP02, RP07 |
| 23 | Final approval | AWAITING APPROVAL | All 24 checkpoints reviewed, including CRUD. | Owner acceptance after outstanding policy decisions and delivery. | RP07 |

#### Changes and verification

- app/Services/RolePermissions/RolePermissionWorkflow.php centralizes active requests. app/Services/RolePermissions/RolePermissionRequestService.php and app/Http/Controllers/Platform/RolePermissionController.php use it. Expired requests remain available as evidence and cannot block a replacement, be approved, or be executed.
- app/Http/Middleware/AuditRefusedRolePermissionWrites.php and routes/role-permissions.php record signed refusal events on the HTTP request, approval and execution boundaries. Rejected events contain the authenticated actor where available, the request ID when present, the outcome and timestamp. They omit passwords, seals and raw submitted values. The new events do not encode a reason category. Existing successful events and immutable assignment diffs remain unchanged.
- tests/Feature/RolePermissionWorkflowTest.php adds queue and rejected-event regressions. tests/Feature/RolePermissionConcurrencyTest.php races independent SQLite connections at all three stages.
- Disposable feature filter: RolePermissionWorkflowTest, RolePermissionConcurrencyTest, AuditLogTest, ClinicAccessAcceptanceTest and PlatformRoleAccessTest. **30 passed, 404 assertions.** React role-permissions and app-sidebar suites: **9 passed**. TypeScript check passed. Production build passed to a temporary directory using the existing generated routes and a temporary Vite config without Wayfinder code generation. Edge used existing compiled assets, an isolated account and a separate fresh disposable SQLite database. Both approved operations persisted and the page rendered in all three directions.
- No schema, permission catalog, real record, or unfinished P03.03 file was changed by this work. The selected suite had no unrelated failures. P03.03 regressions were outside this run.

#### Remaining tasks and consolidated owner decisions

| Task | Issue | Required action | Priority |
| --- | --- | --- | --- |
| RP01 | Scope is enforced in the workflow and access resolver; the pair FKs only protect identity. | Confirm whether a DB-level scope rule or extra validation contract is required. | P1 |
| RP02 | System templates and clinic-owned roles are protected from the current grant workflow. | Confirm the current prohibition or approve a separately specified clinic/template policy that preserves owner-only review. Accept controlled grant/revoke as the CRUD contract. | P1 |
| RP03 | Code-only search, fixed order, capped review and audit history. | Approve optional query and history controls and decide how expired evidence should be discoverable. | P2 |
| RP04 | Operational owner verification and broader browser acceptance. | Verify the workspace owner via the normal workflow and finish keyboard/mobile and denied-navigation checks. | P2 |
| RP05 | Reporting approval absent. | Decide whether a restricted export is required. | P3 |
| RP06 | Refusals have outcomes but no reason category. | Confirm whether an approved reason taxonomy or additional audit coverage outside the HTTP workflow is required. | P2 |
| RP07 | Final approval pending. | Close approved follow-up work and record owner acceptance. | P3 |


### P03.06 user_roles

#### R1.1 checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete; Roles dependency open | Existing create migration, User/Role pivot relations, `routes/user-roles.php`, `UserRoleAssignments` and dedicated React page. Legacy fields: `user_id, role_id, assigned_by, created_at, updated_at`. Users has SQLite owner acceptance; Roles does not. |
| 2 — Approve | Approved for retained scope | Owner confirmed retaining the current four-column contract and separate platform grant/revoke workflow on 5 December 2026. No stricter attribution or timestamp migration, patient-access change, or permission-policy change was approved. |
| 3 — Schema | Existing schema verified; proposed differences open | Read-only SQLite: batch 18, two rows, no null assigners and no scoped FK violations. Composite PK, indexed nullable `assigned_by` with SET NULL, and required `assigned_at` stored as DATETIME. Current service supplies the assigner, but the schema does not require one or declare PostgreSQL TIMESTAMPTZ. Parent models represent the pivot; no separate factory or grant seed was added. |
| 4 — Access and logic | Existing workflow verified | Owner-only view/grant/revoke, input validation in the service, transactions, actor attribution and signed events. Grants confer no branch rights. Do not add direct editing or change access policy. |
| 5 — Screen | Partially verified | Dedicated page with translated labels, validation and empty states, and controls disabled during writes. Existing component coverage is not interactive English/Dari/Pashto RTL or denied-screen verification. Retain dedicated page pending approval rather than embedding grants in parent forms. |
| 6 — Test | Existing SQLite evidence reused | Prior Users Step 6 passed 48 tests/1,024 assertions, including UserRoleTest and AuditLogTest with audit tables present. Covers successful audited grant/revoke, self-grant denial and rollback. No repeat run. |
| 7 — Close | Awaiting final acceptance | Roles dependency, interactive verification and final owner acceptance remain open. Step 2 approval is not final acceptance. No application or database changes; role_translations was not advanced. |

#### R1.1 checklist reconciliation (3 December 2026)

- **Current implementation:** The assignment migration, User/Role pivot relations, `routes/user-roles.php`, `UserRoleController`, `UserRoleAssignments`, and the React platform assignment page already exist. No standalone pivot factory or seeder was found. The owner-only transactional service derives the actor and time on grant, rejects self-changes, and writes signed grant/revoke events. Platform assignment scope guards exist; branch rights require separate membership and branch assignments.
- **Legacy migration-defined fields:** `user_id, role_id, assigned_by, created_at, updated_at`, from `D:\dental\dentalMIS\database\migrations\2026_10_06_100731_create_user_roles_table.php`. Legacy uses a unique user/role pair, cascading user and role deletion, and nullable assigner with SET NULL. No live legacy database was queried.
- **Four-column contract:** Current `user_id` and `role_id` form the primary key and reference their parents; role deletion is restricted. `assigned_by` is indexed but nullable with SET NULL; current service grants supply it. `assigned_at` is required but uses Laravel timestamp rather than PostgreSQL TIMESTAMPTZ. The separate `user_role_events` table preserves historical actor IDs.
- **Owner decision:** Recommend retaining the current schema and explicit platform grant/revoke workflow, without manufacturing historical actor IDs. If strict NOT NULL and TIMESTAMPTZ are required, approve a forward migration only after checking null attribution and agreeing deletion handling, source timezone and data conversion. Do not introduce editable grants into the parent forms or change patient access, permission, or branch policy without explicit approval.
- **Evidence and acceptance:** Existing `UserRoleTest`, `UserRoleListingTest`, and React coverage are available. No fresh tests or migrations ran here; rerun grant, self-denial, audit and isolation on verified disposable SQLite after approval and verify interactive LTR/RTL behavior. No final users or roles sign-off found. Only this report changed; `role_translations` has not started.

Applied SQLite rows **1**. Scoped FK check returned zero violations.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located the table, `app/Models/User.php; app/Models/Role.php`, routes/user-roles.php, query, React entry and focused tests. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Baseline and live schema comparison above. | Confirm distinct platform and clinic grant contracts and verify same-request cache behavior if permissions change during a request. | T09 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_22_100000_create_user_roles_tables.php` applied in SQLite batch 18. Disposable Laravel migrations and focused suite completed. | — | — |
| 04 | Model | VERIFIED | `app/Models/User.php; app/Models/Role.php`. Focused service and HTTP tests exercise the mapping and composite association. | — | — |
| 05 | Database tests | PARTIAL | Scoped SQLite FK check returned zero rows. UserRoleTest contributes behavior or constraint coverage. | Extend direct constraint cases for this table, including write paths and PostgreSQL parity. | T11 |
| 06 | Validation | PARTIAL | UserRoleAssignments validates user/role input and rejects tenant context and self-change. | Confirm request-boundary and service validation coverage against the approved contract. | T11 |
| 07 | Service | PARTIAL | Idempotent grant/revoke with assigned_by and timestamp. Clinic roles use separate branch-membership assignments. | Confirm distinct platform and clinic grant contracts and verify same-request cache behavior if permissions change during a request. | T06 |
| 08 | Authorization | VERIFIED | Owner-only management; effective authorization excludes clinic and inactive accounts. Branch grants require active, scoped membership. The focused tests exercised this existing scope. | — | — |
| 09 | Audit | PARTIAL | Assignment changes record actor and timestamp plus signed events; rejected decision evidence open. | Confirm required event set and test rejection and attribution. | T07 |
| 10 | Controller/routes | VERIFIED | Registered routes and focused HTTP tests confirm protected entry points. See routes/user-roles.php and the route matrix. | — | — |
| 11 | Listing | VERIFIED | Joined platform-only user/role list. Branch role listing is attached to membership. Evidence in app/Http/Controllers/Platform/UserRoleController.php and the focused suites. | — | — |
| 12 | Search | VERIFIED | User and canonical role terms; translated role search absent. | — | — |
| 13 | Sorting | VERIFIED | Allowlisted sort, stable pair tie-breakers. | — | — |
| 14 | Filtering | PARTIAL | Role/scope controls; route and query accept only platform assignments. | Verify complete supported filter and scope behavior. | T13 |
| 15 | Pagination | VERIFIED | Server-side page size with retained filters. | — | — |
| 16 | React interface | PARTIAL | Separate Platform User Roles and branch membership assignment views. See `resources/js/pages/platform/security/user-roles/index.tsx`. | Interactive browser acceptance and any outstanding approved controls remain. | T13 |
| 17 | Sidebar | PARTIAL | `resources/js/components/app-sidebar.tsx` contains the relevant navigation and permission checks. | Confirm role-specific navigation and approved inherited placement. | T13 |
| 18 | Multilingual | PARTIAL | Every t() key on the page has Dari and Pashto text (checked 1 Dec) | RTL/LTR not checked in a browser | T12 |
| 19 | Reports | AWAITING APPROVAL | No dedicated P03 PDF/XLSX route found. | Owner reporting decision outstanding. | T15 |
| 20 | Backend testing | PARTIAL | Passed focused run includes `tests/Feature/UserRoleTest.php`, `tests/Feature/UserRoleListingTest.php`, `tests/Feature/PlatformRoleAccessTest.php`, `tests/Feature/BranchRoleTest.php`, `tests/Feature/BranchMembershipTest.php`, `tests/Feature/ClinicAccessAcceptanceTest.php`. | Extend security and lifecycle acceptance in the outstanding areas above. | T14 |
| 21 | Frontend testing | PARTIAL | user-roles.test.tsx static rendering | Interaction and browser behavior untested | T13 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite checked; PostgreSQL source reviewed. | No approved disposable PostgreSQL target for this checkout. | T16 |
| 23 | Final approval | AWAITING APPROVAL | Inspection and task list ready for owner review. | Owner decisions, remaining delivery and explicit acceptance pending. | T17 |

### P03.07 role_translations

#### R1.1 checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete; Locales dependency open | Migration, `RoleTranslation` model, protected routes in `routes/roles.php`, `RoleTranslations` service, and embedded Roles editor exist. Legacy fields: `role_id, locale_code, display_name, description`. Roles now has SQLite sign-off; no final Locales sign-off was found. |
| 2 — Approve | Approved for retained scope | Prior owner confirmation retained the existing four columns and 160-character display-name limit, rather than 120. No additive migration or database text checks approved. |
| 3 — Schema | Verified for existing SQLite contract | Read-only workspace check: batch 18, composite PK, restrictive FKs to roles.id and locales.code, locale index, zero rows and zero scoped FK violations. Prior disposable migration verification stands. No dedicated factory or seed data found. |
| 4 — Access and logic | Implemented; audit detail open | Role-management gate, transactional upsert/remove, active-locale and text validation in the service, signed save/remove events. One row per role/language; fallback uses enabled languages and the canonical role label. Events identify the role, not the specific locale or field diff. |
| 5 — Screen | Partially verified | Editor is embedded on Roles; parent UI evidence does not establish interactive translation create/edit/remove, loading/error/denied states or English/Dari/Pashto direction behavior in that editor. |
| 6 — Test | Prior results reused | 30 tests and 605 assertions passed on disposable SQLite across RoleTranslationTest, RoleTest and AuditLogTest. The suite exercised upsert, duplicate-row rejection and fallback; it does not establish locale-specific audit attribution. No duplicate run. |
| 7 — Close | Awaiting final acceptance | Locales sign-off, audit evidence and interactive editor verification remain open. No application or database changes; audit_logs not advanced. |

#### R1.1 checklist reconciliation (3 December 2026)

- **Existing:** The create migration, `RoleTranslation` model, protected translation routes in `routes/roles.php`, transactional `RoleTranslations` service, and translation fields on the React Roles page are in place. Save updates the existing role/language pair, rejects disabled locales and invalid text, and records a signed event; remove is audited when a row is deleted. Resolution uses enabled exact, base and configured fallback locales, then the canonical role name in the consumer. Clinic-owned translation editing is not enabled. No dedicated factory or seed data was found.
- **Legacy migration-defined fields:** `role_id`, `locale_code`, `display_name`, `description`, from `D:\dental\dentalMIS\database\migrations\2026_11_11_140000_create_role_translations_table.php`. Legacy uses the composite key, restrictive parent FKs, and database checks for nonblank names up to 160 and descriptions up to 4,000. No live legacy database was queried.
- **Current versus proposed:** Both have the four columns, composite key and restrictive FKs to `roles.id` and `locales.code`. Current name width and service limit are 160, not the proposed 120; optional description is TEXT with a service limit of 4,000. The current create migration lacks the legacy text CHECKs. Recommend retaining 160 and existing fallback/access behavior; no migration is required for that contract. A narrower limit or new DB CHECKs need written approval and a preflight of existing values before any forward migration.
- **Owner confirmation and rerun:** Owner confirmed retention of the current schema and 160-character limit, without added database text checks. `RoleTranslationTest`, `RoleTest` and `AuditLogTest` passed on disposable in-memory SQLite (30 tests, 605 assertions). This rerun does not add dedicated translation audit attribution or interactive RTL evidence. No application code or persistent database changed. Dependency sign-offs and final acceptance remain pending.
- **Evidence and acceptance:** `RoleTranslationTest` covers save/remove, enabled-language fallback, write denial and duplicate-pair rejection; duplicate saves deliberately update the existing row rather than creating a second. Dedicated audit attribution and translated editor evidence should be verified before closing. No fresh tests or migrations ran. No final locales or roles sign-off was found. Only this report changed; audit_logs work has not started under this checklist.

Applied SQLite rows **0**. Scoped FK check returned zero violations.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located the table, `app/Models/RoleTranslation.php`, routes/roles.php, query, React entry and focused tests. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Baseline and live schema comparison above. | Decide clinic-owned translation support and reconcile the locale FK. Test dependent labels and record locale in audit. | T09 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_28_040000_create_role_translations_table.php` applied in SQLite batch 18. Disposable Laravel migrations and focused suite completed. | — | — |
| 04 | Model | VERIFIED | `app/Models/RoleTranslation.php`. Focused service and HTTP tests exercise the mapping. | — | — |
| 05 | Database tests | PARTIAL | Scoped SQLite FK check returned zero rows. RoleTranslationTest contributes behavior or constraint coverage. | Extend direct constraint cases for this table, including write paths and PostgreSQL parity. | T11 |
| 06 | Validation | PARTIAL | RoleTranslations validates SafeText, required 160-character name, optional 4,000-character description and active locale on save. | Confirm request-boundary and service validation coverage against the approved contract. | T11 |
| 07 | Service | PARTIAL | Exact/base/configured fallback and canonical parent default. Save/remove intentionally query only roles with null clinic_id; owner approval of that boundary is unverified. | Decide clinic-owned translation support and reconcile the locale FK. Test dependent labels and record locale in audit. | T06 |
| 08 | Authorization | PARTIAL | Shares manage-roles gate, repeated inside service; clinic-owned writes are excluded. | Confirm remaining authorization matrix, including the relevant cross-module boundaries. | T06 |
| 09 | Audit | PARTIAL | Signed save/remove identify role ID and omit locale and change details. | Confirm required event set and test rejection and attribution. | T07 |
| 10 | Controller/routes | VERIFIED | Registered routes and focused HTTP tests confirm protected entry points. See routes/roles.php and the route matrix. | — | — |
| 11 | Listing | VERIFIED | Role list supplies all role translation data for current rows. Evidence in app/Services/Roles/RoleQuery.php; app/Http/Controllers/Platform/RoleController.php and the focused suites. | — | — |
| 12 | Search | VERIFIED | Code/name plus active translated display names. | — | — |
| 13 | Sorting | VERIFIED | Inherited canonical name/code/scope sorting. | — | — |
| 14 | Filtering | VERIFIED | Inherited scope, kind and locale existence tests. | — | — |
| 15 | Pagination | VERIFIED | Inherited parent-role pagination. | — | — |
| 16 | React interface | PARTIAL | Roles page offers editor for shared roles only. See `resources/js/pages/platform/security/roles/index.tsx`. | Interactive browser acceptance and any outstanding approved controls remain. | T13 |
| 17 | Sidebar | PARTIAL | `resources/js/components/app-sidebar.tsx` contains the parent navigation and permission checks. | Confirm role-specific navigation and approved inherited placement. | T13 |
| 18 | Multilingual | PARTIAL | Every t() key on the page has Dari and Pashto text (checked 1 Dec); no stored translation rows | RTL/LTR not checked in a browser | T12 |
| 19 | Reports | AWAITING APPROVAL | No dedicated P03 PDF/XLSX route found. | Owner reporting decision outstanding. | T15 |
| 20 | Backend testing | PARTIAL | Passed focused run includes `tests/Feature/RoleTranslationTest.php`, `tests/Feature/RoleTest.php`. | Extend security and lifecycle acceptance in the outstanding areas above. | T14 |
| 21 | Frontend testing | PARTIAL | roles.test.tsx static rendering | Interaction and browser behavior untested | T13 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite checked; PostgreSQL source reviewed. | No approved disposable PostgreSQL target for this checkout. | T16 |
| 23 | Final approval | AWAITING APPROVAL | Inspection and task list ready for owner review. | Owner decisions, remaining delivery and explicit acceptance pending. | T17 |

### P03.08 audit_logs

#### R1.1 checklist refresh (5 December 2026)

| Step | Status | Evidence or next gate |
| --- | --- | --- |
| 1 — Inspect | Complete | Existing audit migrations, AuditLog model, `routes/audit-logs.php`, AuditTrail service and React timeline identified. Legacy fields: `id, clinic_id, actor_user_id, subject_type, subject_id, action, old_values, new_values, metadata, ip_address, user_agent, created_at`; later migration adds `branch_id, event_result, reason`. Clinics and Users now have SQLite sign-off; neither sign-off accepts audit_logs. |
| 2 — Approve | Approved for retained scope | Owner confirmed retention of the existing signed-log contract on 5 December 2026. Preserve signed rows and their verification format. No branch attribution, composite tenant FK, branch-reader access, free-text reasons or additional metadata collection approved. |
| 3 — Schema | Existing SQLite schema verified; proposed extension open | Read-only ledger confirms batches 18, 57 and 59. Current columns: `id, occurred_at, actor_id, action, entity_type, entity_id, clinic_id, result, source, scope, integrity_hash`. ULID PK, nullable actor/target, scoped indexes, no base-table FKs. No branch, reason or general metadata column. Signed details are separate. Both tables have update/delete/replacement guards. No new migration, factory or seed proposed. |
| 4 — Access and logic | Existing platform workflow verified; branch scope missing | Authorized GET only, no HTTP mutation route. Trusted services append signed events, and the platform viewer excludes clinic-origin records. No branch-scoped viewer or clinic/branch FK exists; exclusion is not proof of branch isolation. |
| 5 — Screen | Partially verified | Read-only timeline with filters and pagination exists. Dedicated interactive English/Dari/Pashto, RTL, loading, validation and access-denied verification is outstanding. |
| 6 — Test | Existing evidence reused; branch cases open | AuditLogTest was included in the previously passed disposable SQLite Step 6 suite (48 tests, 1,024 assertions across suites). It covers append, signature integrity, update/delete refusal, rollback and clinic-origin exclusion. Cross-clinic branch linking and branch-reader denial cannot be verified against an absent branch contract. No duplicate run. |
| 7 — Close | Awaiting final acceptance | Step 2 approval is not final acceptance. Interactive timeline verification and written final acceptance remain open. Branch requirements remain outside the approved implementation scope unless approved separately. No application or database changes; countries not advanced. |

#### R1.1 checklist reconciliation (3 December 2026)

- **Existing:** The audit migration, `AuditLog`, `AuditTrail`, protected read-only route/controller, and React timeline exist. Services append signed events; the platform viewer filters out clinic-origin events and supports filtering and pagination. The database rejects update/delete and SQLite replacement of existing IDs; PostgreSQL migration source also rejects truncate. Signed change details use a separate table where applicable. No dedicated factory or seeded audit evidence was found.
- **Legacy migration-defined fields:** `id, clinic_id, actor_user_id, subject_type, subject_id, action, old_values, new_values, metadata, ip_address, user_agent, created_at`; a compatibility migration adds `branch_id, event_result, reason`. Sources: `2026_10_13_034740_create_audit_logs_table.php` and `2026_11_12_110000_add_p03_audit_compatibility_fields.php` in the legacy repository. No legacy database was queried.
- **Current 11-column contract:** `id` is ULID, `clinic_id` and `actor_id` are nullable without FKs, `action` is VARCHAR(80), `entity_type` VARCHAR(40), `entity_id` nullable VARCHAR(80), `result` VARCHAR(10), `occurred_at` DATETIME, and `source`, `scope`, and `integrity_hash` are required. No `branch_id`, free-text `reason`, or general `metadata_json`. Scoped indexes cover clinic and actor, not branch. Current behavior supports events without an authenticated actor and nonnumeric targets.
- **Approval proposal:** Preserve existing signed rows, identifiers, and verification format. Do not rewrite evidence or require actors for anonymous/system events. If branch attribution is required, approve a forward-only extension with composite clinic/branch validation, index and signed attribution for new events; test mismatch rejection without broadening the viewer. Approve an explicit branch-reader policy separately. Store no free-text reason, arbitrary metadata or PHI by default; approve any bounded categories and allowlisted fields before implementation.
- **Evidence and acceptance:** Existing `AuditLogTest` verifies mutation rejection, signatures, rollback, protected listing and clinic-origin exclusion; it passed in the prior 30-test SQLite role-translation regression. No fresh tests or migrations ran here. Branch attribution, cross-clinic linking rejection, branch access and interactive RTL verification remain open. No final clinics or users sign-off found. Only this report changed; countries have not started.

Applied SQLite rows **99**. Scoped FK check returned zero violations.

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located the table, `app/Models/AuditLog.php`, routes/audit-logs.php, query, React entry and focused tests. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Baseline and live schema comparison above. | Approve safe actor/clinic/branch attribution, reason and metadata redaction, rejected-event coverage and evidence retention. | T09 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_28_050000_create_audit_logs_table.php` applied in SQLite batch 18. Disposable Laravel migrations and focused suite completed. | — | — |
| 04 | Model | VERIFIED | `app/Models/AuditLog.php`. Focused service and HTTP tests exercise the mapping. | — | — |
| 05 | Database tests | VERIFIED | Scoped SQLite FK check returned zero rows. Focused schema or integrity assertions passed in AuditLogTest. | — | — |
| 06 | Validation | PARTIAL | AuditTrail validates event shape and enums; AuditLogController validates query filters. Baseline reason and metadata are absent. | Confirm request-boundary and service validation coverage against the approved contract. | T11 |
| 07 | Service | PARTIAL | Signed append-only events verify integrity and can roll back mutations on audit failure. Per-row HMAC does not establish log completeness. | Approve safe actor/clinic/branch attribution, reason and metadata redaction, rejected-event coverage and evidence retention. | T06 |
| 08 | Authorization | VERIFIED | Dedicated view gate, platform-origin filters, no-store and encrypted Inertia history. The focused tests exercised this existing scope. | — | — |
| 09 | Audit | PARTIAL | Login, MFA, approvals and successful P01/P02 writes are recorded | Probes: refused (403) role create and logout write nothing; refused P01/P02 changes likewise unrecorded | T07 |
| 10 | Controller/routes | VERIFIED | Registered routes and focused HTTP tests confirm protected entry points. See routes/audit-logs.php and the route matrix. | — | — |
| 11 | Listing | VERIFIED | Platform security viewer returns projected events and signature validity; clinic-origin records excluded. Evidence in app/Http/Controllers/Platform/AuditLogController.php and the focused suites. | — | — |
| 12 | Search | VERIFIED | Action, entity type/ID and numeric actor. | — | — |
| 13 | Sorting | PARTIAL | Allowlisted occurred_at/action/result with timestamp and ULID ties. | Confirm required sorting behavior and direct coverage. | T13 |
| 14 | Filtering | VERIFIED | Action, result, clinic and dates; branch filter unavailable. | — | — |
| 15 | Pagination | VERIFIED | 25 rows with retained filters and stable ties. | — | — |
| 16 | React interface | PARTIAL | Read-only audit viewer and integrity status. No reason, branch or metadata display. See `resources/js/pages/platform/security/audit-logs/index.tsx`. | Interactive browser acceptance and any outstanding approved controls remain. | T13 |
| 17 | Sidebar | PARTIAL | `resources/js/components/app-sidebar.tsx` contains the relevant navigation and permission checks. | Confirm role-specific navigation and approved inherited placement. | T13 |
| 18 | Multilingual | PARTIAL | Every t() key on the page has Dari and Pashto text (checked 1 Dec) | RTL/LTR not checked in a browser | T12 |
| 19 | Reports | AWAITING APPROVAL | No dedicated P03 PDF/XLSX route found. | Owner reporting decision outstanding. | T15 |
| 20 | Backend testing | PARTIAL | Passed focused run includes `tests/Feature/AuditLogTest.php`, `tests/Feature/MasterDataAuditTest.php`, `tests/Feature/ClinicAccessAcceptanceTest.php`. | Extend security and lifecycle acceptance in the outstanding areas above. | T14 |
| 21 | Frontend testing | MISSING | No component test imports the audit log page | Viewer UI untested | T13 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite checked; PostgreSQL source reviewed. | No approved disposable PostgreSQL target for this checkout. | T16 |
| 23 | Final approval | AWAITING APPROVAL | Inspection and task list ready for owner review. | Owner decisions, remaining delivery and explicit acceptance pending. | T17 |

## C. Remaining task list

Sections C and D are the 1 December rollup. For P03.01, the P03.01 section above supersedes them.

| Task ID | Table | Checkpoint | Issue | Required action | Priority | Dependency |
| --- | --- | --- | --- | --- | --- | --- |
| T01 | users | 08, 20 | The current working tree protects privileged email changes and logs refusals. | Accept the owner/account-holder policy. Cover reset-link behavior and role/email concurrency. | P1 | Owner |
| T02 | users, user_roles | 07, 09, 20, 24 | Self-deletion returns 500 with tutorial progress; it silently removes accounts that hold platform roles | Decide whether accounts may be deleted at all; otherwise guard every restrictive reference and record role removal | P1 | Owner; clinics, branches |
| T03 | roles | 08 | RoleService does not check the manage-roles ability | Check the ability inside the service; test direct calls | P1 | — |
| T04 | role_permissions | 16 | Development owner (user 1) has an unverified email, so no permission can be granted; MAIL_MAILER is log | Verify the address through the normal link (from the log) or approve another method. No data was changed | P1 | Owner |
| T05 | users, permissions | 08 | Access depends on .env: maintainer id lists name user 1; definition maintainers unset, so nobody can maintain definitions; MASTER_DATA_OPEN_ACCESS=true gives user 2 master data access; platform_admin holds no permission | Plan role grants, then retire the id lists and the open switch without locking the owner out | P1 | T04 |
| T06 | permissions, roles, users, user_roles | 06, 07 | Validation and service rules have no approved contract; clinic permission grants are disabled | Approve the contract; decide clinic-role permissions and clinic-role translations | P1 | T09; clinics |
| T07 | all, audit_logs | 09 | Refused operations, logout and before/after values are not recorded; no branch, reason or metadata | Approve event coverage and any schema addition, with redaction tests | P1 | T09 |
| T08 | users | 08 | A deactivated user's session stays valid unless the database session is deleted; no per-request check | Add an active-account check, or record that the database session driver is mandatory | P2 | Owner |
| T09 | all | 02 | Baseline, v5.1 and applied schema differ (section D) | Approve fields, lengths, keys, locale reference and extensions | P1 | Owner |
| T10 | P01 dependency | 10 | bootstrap/app.php still imports and prioritises the removed BlockCountryMutationsAndExports class (introduced in bb9a66b) | Point it at the current middleware or remove the line, with a test | P2 | — |
| T11 | permission_translations, users, role_permissions, user_roles, role_translations | 05 | Direct constraint tests incomplete; role_permissions has no database scope guard | Add constraint tests; decide on a database guard | P2 | T09 |
| T12 | all | 18 | No stored en/Dari/Pashto permission or role translations; RTL unchecked; no calendar, numbering or time-zone preference | Supply content, approve the preferences, browser pass | P2 | T09; P01 locales |
| T13 | all | 11–17, 21 | No component tests for permissions, platform users or audit pages; navigation and several listings only partly accepted | Add component and listing tests; browser pass | P2 | T01–T06 |
| T14 | all | 20 | Security and lifecycle tests incomplete | Add tests for T01–T08 behaviour | P1 | T01–T08 |
| T15 | all | 19 | No report approved or built | Decide whether any PDF/Excel export is wanted | P3 | Owner |
| T16 | Other six tables | 22 | PostgreSQL never run | Provide an approved disposable database | P2 | T09, T11 |
| T17 | all | 23 | No acceptance | Owner acceptance, then STOP | P3 | all |

## D. Final summary

- **Total tables:** 8. **Total checkpoints:** 186.
- **Verified:** 69. **Remaining:** 117. **Completion:** 37.1%.
- **By status:** VERIFIED 69, PARTIAL 83, FAILED 1, MISSING 3, NOT VERIFIED 0, BLOCKED 6, AWAITING APPROVAL 24, NOT APPLICABLE — APPROVED 0.
- **Approved non-applicable:** 0, so all 186 count.

**Existing bugs:** account self-deletion returns 500 for a user with tutorial progress (T02); stale middleware reference in bootstrap/app.php (T10); permission grants impossible on the development database (T04).

**Security findings:** Current users code mitigates the previously reported privileged email-change path (T01). Open findings include the role service check (T03), session invalidation outside the database driver (T08) and the master-data switch (T05).

**Schema and FK inconsistencies:** users has 16 columns against 13, with name, password, scope and locale_code in place of full_name, password_hash, user_scope and preferred_locale_code, no clinic_id and no mfa_enabled; audit_logs keeps 11 columns with different meaning (no branch_id, reason or metadata_json); translation tables reference locales.code where the roadmap also names locales.id; audit_logs has no foreign keys; preferred_calendar_code, preferred_numbering_system_code and preferred_time_zone do not exist.

**Authentication issues:** reset-link regression coverage (T01); deletion behaviour (T02); deactivation relies on the database session driver (T08); logout not audited. Public registration is disabled, inactive accounts cannot sign in, MFA is optional and was not changed.

**Authorization issues:** T01, T03, T05. Clinic-role permission changes are deliberately disabled.

**Missing backend:** clinic permission approval; user presentation preferences; refused-event and before/after audit.

**Missing frontend:** preference controls; audit branch, reason and metadata; browser acceptance.

**Missing translations:** no stored permission or role translation rows. Interface keys are complete in Dari and Pashto on the P03 pages.

**Missing audit:** refused operations including P01/P02, logout, before/after values, translation locale for permission and role translations.

**Missing tests:** reset-link and role/email concurrency, deletion, direct service calls, component tests for three pages, browser, PostgreSQL.

**Cross-module dependencies:** P01 (locales, master data gate, stale middleware line), P02 (translation audit shares the audit table), clinics, branches and memberships (clinic user scope, branch roles, deletion references), tutorials (deletion failure).

**Pending owner approvals:** T01, T02, T04, T05, T06, T07, T09, T15, T16, T17.

**Recommended order:** 1) T01. 2) T02, T03, T10. 3) T04 then T05. 4) T09 and T06, T07 decisions. 5) T07, T08, T11, T14. 6) T12, T13. 7) T15, T16, T17.

**Owner approval pending. This inspection changed only the report.**

## E. Historical re-verification before the privileged email guard (1 December 2026, at bb9a66b)

Changes from the earlier draft: added the takeover path (it had recorded no P0), the deletion failure, the unverified owner, the stale middleware line and the missing component tests; users 07 and 08 are now FAILED; task list replaced. Rows not named here keep the earlier draft's assessment and were not individually re-tested; the full suite covering them passed.

| Check | Result |
| --- | --- |
| `php artisan test` (in-memory SQLite) | 722 passed, 10,390 assertions |
| P03-focused filter | 185 passed, 3,104 assertions |
| `npm test` | 135 component tests and 4 query tests passed |
| Throwaway probe tests outside the repository, in-memory SQLite, test accounts | Takeover, deletion (500 and silent role removal), service boundary, refused and logout audit, live session after deactivation: reproduced as described |
| Development database, read-only | integrity ok; 8 tables with 0 FK violations; permissions 88, users 2, roles 8, role_permissions 0, user_roles 1, translations 0, audit_logs 99; no clinic roles or memberships |
| Abilities evaluated on a copy of the development database | User 1: all P03 abilities except definition management and role-permission management. User 2: none of them; master data yes through open access; countries no |
| `php artisan permissions:sync` (preview) | Nothing to add or update |
| Clinic role, clinic user and membership workflows | Covered by ClinicAccessAcceptanceTest, ClinicUserTest, BranchMembershipTest, BranchRoleTest in the full run; not repeated in a browser |
| Browser, PostgreSQL | Not run |

## F. Users-only update

### R1.1 users checklist reconciliation (3 December 2026)

#### Step 1 read-only refresh (5 December 2026)

- **Current inventory:** Base users and platform-account alignment migrations, `app/Models/User.php`, `routes/platform-users.php`, clinic account routes in `routes/clinics.php`, `app/Services/Users/PlatformAccounts.php`, and the platform and clinic Users React pages. Existing behavior includes scoped account maintenance, active-account authentication, last-login tracking and signed audit events. The legacy migration-defined field inventory below remains unchanged.
- **Workspace schema correction:** The current read-only SQLite inspection shows 19 columns. All three preference columns are present and the T11 migration is recorded in batch 62. This supersedes earlier workspace-state wording that says the migration was not applied. The ledger establishes application, not who applied it or final owner acceptance. No migration or database write ran during this refresh.
- **What remains:** T11 final acceptance and interactive layout evidence are not recorded; T12 last-login code exists but task-specific verification remains open. The Users review also lists last-administrator protection, refused-operation audit policy and broader UI/RTL acceptance as open. Do not rebuild existing functionality or treat unverified items as missing code.
- **Dependency sign-off:** No final written acceptance found for either clinics or locales in their current reviews. Step 1 inspection is complete; dependency and overall Users acceptance remain open. No new tests ran, and only this report changed.

#### Step 2 — written approval request (5 December 2026)

| Proposed field | Recommended disposition |
|---|---|
| id | Retain generated primary key; SQLite INTEGER, not a new identity column. |
| clinic_id | Do not add a direct FK; retain clinic ownership via membership or employee links. |
| username | Retain required unique username and application limit of 64, not 180. |
| password_hash | Retain required Laravel hashed password field; do not impose CHAR(64). |
| full_name | Retain required name field. |
| user_scope | Retain required scope field and platform/clinic CHECK. |
| email | Retain required unique email and application limit of 255, not nullable VARCHAR(254). |
| preferred_locale_code | Retain nullable locale_code FK to locales.code. |
| is_active | Retain required active flag with existing default and cast. |
| last_login_at | Retain nullable timestamp; tracking already exists. |
| mfa_enabled | Do not add the flag or enable or require MFA. Leave existing optional Fortify support and fields unchanged. |
| created_at | Retain existing nullable Laravel timestamp; no NOT NULL or timezone migration proposed. |
| updated_at | Retain existing nullable Laravel timestamp; no NOT NULL or timezone migration proposed. |

- **Prior decisions:** T01 approved retaining the SQLite baseline and mappings. T11 separately approved nullable `preferred_calendar_code VARCHAR(32)`, `preferred_numbering_system_code VARCHAR(32)`, and `preferred_time_zone VARCHAR(64)` (IANA identifier) for self-service display. All three are present in workspace SQLite (batch 62); T11 final acceptance and browser evidence remain open.
- **Proposed changes:** None beyond the existing additive preference migration. This step does not authorize or execute another migration, change access, or enable MFA.
- **Step 2 approved (5 December 2026):** The owner confirmed the reconciled contract above in writing: retain the existing SQLite schema and three approved preferences, add no direct clinic FK or MFA flag, and do not enable or require MFA. No new migration or application change was approved or performed. Clinics and locales sign-offs, T11 final acceptance, and overall Users acceptance remain outstanding.

#### Step 3 — approved SQLite schema verification (5 December 2026)

- **Existing migration and model:** The base and account-alignment migrations, scope/deletion guards and additive preference migration already exist. Read-only inspection confirmed 19 columns, including nullable preference overrides (batch 62), and the integer primary key on `id`. Approved mappings remain `name`, hashed `password`, `scope`, and `locale_code`; there is no direct `clinic_id` or `mfa_enabled`. SQLite reports the preference types as VARCHAR without enforcing widths; migration declarations are 32/32/64 and the app validates the values.
- **Keys and indexes:** The only standalone indexes observed are the unique username and email indexes. `locale_code` is a nullable FK to `locales.code` with RESTRICT on update/delete, but is not separately indexed. No `clinic_id` index is applicable to the approved membership-based model. A separate locale index would be an additive change requiring approval. The scoped FK check returned no violations.
- **Factory and seed:** The `User` model uses `UserFactory`; `DatabaseSeeder` already defines a sample account. No duplicate factory or seeder was added and no seed ran against the workspace.
- **Disposable SQLite evidence:** Reused the recorded 42-test, 998-assertion run, which exercised the existing migrations on in-memory SQLite and verified preference upgrade preservation, null defaults, FK integrity and existing triggers. No fresh suite ran; PHP was not on PATH and the prior portable runtime was not at its earlier temporary path.
- **Status:** Step 3 verified for the approved SQLite schema using current read-only inspection and prior disposable test evidence. No new migration was written or applied. This does not close dependency, T11, or overall Users acceptance.

#### Step 5 — Users screens (5 December 2026)

- **Existing:** Both React pages provide account lists, create/edit forms, search and pagination. Field validation displays errors, empty lists show feedback, list requests set a loading indicator and aria-busy, and in-flight forms disable Save. The shared translated access-denied screen preserves HTTP 403 for covered GET paths. No screen was rebuilt.
- **Language and tests:** All 47 distinct literal translation keys extracted from both pages and the shared forbidden screen have Dari and Pashto catalog entries; English uses source labels. This check does not cover dynamic keys or translation quality. Three component tests passed across the clinic Users and shared forbidden suites using a temporary test configuration. Those tests are static; they do not prove interactive pagination, form errors, loading transitions, or visual RTL.
- **Open:** Run both pages in a browser with disposable accounts to verify English LTR, Dari and Pashto RTL, and create/edit, search, pagination, validation, empty, loading and forbidden paths. PHP was not available at the earlier portable path or on PATH; no interactive end-to-end run was performed. Step 5 is partially verified; only this report remains changed.

#### Step 6 — Users regression and audit verification (5 December 2026)

- **Isolation:** Restored checksum-verified portable PHP 8.4.28 in the temporary directory. Ran with testing environment, SQLite in-memory, blank DB URL and no configuration cache. PlatformAccountsTest asserts SQLite isolation before refreshing.
- **Results:** Initial focused run: 44 passed, 960 assertions. Expanded run with UserAccountMaintenanceTest: 48 executed, 46 passed, 2 failed, 998 assertions. AuditLogTest was rerun with the audit tables present in the disposable schema.
- **Verified cases:** Platform and clinic account create/update requests succeeded and signed audit detail name changes were found before the failing assertions. ClinicAccessAcceptanceTest verifies cross-clinic read denial and rejects self-grants; ClinicUserTest and BranchMembershipTest cover cross-clinic association denial and scoped status writes. Platform accounts cannot be linked as clinic members. A clinic-scoped account may be unlinked before onboarding under the approved contract; once linked it cannot be reassigned to another clinic through these paths. AccountStatusTest and PlatformAccountsTest verify inactive sign-in denial; UserRoleTest verifies platform self-grant denial.
- **Failing audit regression:** Both platform and clinic UserAccountMaintenanceTest cases expect the deactivation detail to change from `1` to `0`; actual stored detail changes from `1` to an empty string. `UserChangeAudit::snapshot` casts a raw PHP boolean false to string without normalizing the boolean, yielding an empty string. The tests stopped before their secret-redaction assertions in these two cases; do not count those assertions as passed.
- **Historical disposition:** The proposed normalization and rerun were subsequently completed; see the accepted correction below.

##### Audit serialization correction and verification (5 December 2026)

- **Defect and root cause:** The account audit snapshot cast PHP false to a string, producing an empty string instead of the expected `0` in signed deactivation details.
- **Correction and files:** `app/Services/Users/UserChangeAudit.php` now normalizes true/false to `1`/`0` while retaining null and the existing casts for other values. `tests/Feature/UserAccountMaintenanceTest.php` retains existing assertions and verifies both transitions, persisted account status, and parent and detail signatures for platform and clinic accounts. This report is the only documentation change.
- **Evidence:** Focused formerly failing cases passed (2 tests, 38 assertions). Full Step 6 rerun passed (48 tests, 1,024 assertions, zero failures or errors) on disposable in-memory SQLite, with a blank DB URL, no cached configuration and isolation assertions in the suite. AuditLogTest and ClinicAccessAcceptanceTest covered existing audit-failure rollback. The first expanded run passed 47 of 48; the branch listing failed with a missing Vite font asset logged. The complete rerun passed without changes to branch code or tests.
- **Final owner acceptance (5 December 2026): RESOLVED AND ACCEPTED.** The owner accepted this specific defect correction and its SQLite evidence. No users schema, migration, persistent database, historical audit row or signing algorithm changed. This does not accept T19 or the overall Users module. No tests were repeated and no next task was implemented during acceptance.

- **Current implementation:** Base users and platform-account alignment migrations, `User` model, `UserFactory` and sample seed, `routes/platform-users.php`, `PlatformAccounts`, and separate React pages for platform and clinic users. Existing features include active-account sign-in checks, login timestamp tracking, scoped account maintenance, search and pagination, signed audit events, and linked-account scope guards. Login tracking exists; T12 acceptance has not been run.
- **Legacy migration-defined fields:** `id, name, email, email_verified_at, password, remember_token, created_at, updated_at, two_factor_secret, two_factor_recovery_codes, two_factor_confirmed_at, clinic_id, user_scope, is_active, last_login_at, auth_session_version, username, preferred_locale_code, deleted_at, preferred_calendar_code, preferred_numbering_system_code, preferred_time_zone`. Source: migrations in `D:\dental\dentalMIS\database\migrations`; no legacy database queried.
- **Approval and schema:** T01 already accepted the SQLite baseline and mappings for the 13 proposed fields. Retain the Laravel password hash, `name`, `scope`, and indexed locale FK mapping in place; do not add a direct clinic FK or a duplicate MFA flag. Clinic ownership is linked by membership or employee records; a clinic-scoped account may be unlinked before onboarding. T11 separately approved the three nullable overrides; implementation exists, with verification and deployment still pending. No new schema change is proposed here.
- **No-MFA decision:** Do not enable or require MFA or add `mfa_enabled`. Retain existing optional Fortify support and fields per T01; removal would require a separate policy decision.
- **Missing acceptance evidence:** No final sign-off found for clinics or locales. Verify rather than rebuild: tenant isolation, self-elevation denial and audit coverage under the remaining users tasks. See the latest T11 verification below. Users are not signed off; roles have not started.

### T11 implementation and verification update

- **Approval:** Owner approved the nullable additive schema and self-service scope. Persistent migration was not approved or run.
- **Implemented:** New migration `2026_12_03_030000_add_user_presentation_preferences.php`; `ProfileUpdateRequest` validates the three optional overrides and `ProfileController` writes only to the signed-in user through the existing profile transaction. The Profile page offers localized controls and a personal date/time preview using the active locale defaults when overrides are blank. No other display surfaces or operational settings changed.
- **Modified files:** New migration, Profile controller/request/page, Dari and Pashto JSON catalogs, ProfileUpdateTest, new profile-preferences frontend test, and this report. English uses the translation source strings.
- **Verification:** Ran 42 tests (998 assertions) with portable PHP 8.4.28 on disposable in-memory SQLite: ProfileUpdateTest, LocaleFieldsTest, BranchSettingsTest, PlatformAccountsTest and ClinicUserTest. Verified upgrade preservation of an existing account and database triggers, null defaults, FK integrity, guest denial, cross-account isolation, clear/omit semantics, invalid values, and English LTR/Dari and Pashto RTL response props. TypeScript check passed. Six component tests passed across the preference and close-account suites using a temporary Vite configuration with existing generated routes. No interactive browser layout check was performed.
- **Acceptance:** Awaiting owner acceptance of the verified T11 scope. No persistent migration was run, and T12 has not started.
- **Deployment (owner approved, 3 December 2026):** backed up to `database/database.sqlite.before-user-preferences-20261203-140137`, then applied only `2026_12_03_030000_add_user_presentation_preferences` (batch 62). Three columns exist, integrity check `ok`, zero foreign-key violations, 161 triggers unchanged, nothing pending. Compared with the backup on pre-existing columns, only the live `sessions` row differs. This supersedes "No persistent migration was run" above. T11 acceptance is still pending.

### P03.03 T11 - Original pre-approval inspection (3 December 2026)

- **Existing:** Account `locale_code` controls interface language when no session choice is set; locale-level calendar and digit defaults and branch settings are separate. No per-user preference fields or controls were found. This is the users-only T11, not section C's historical cross-table task.
- **Gap and cause:** T01 deferred all three overrides pending owner approval. No existing locale defect was identified in this inspection.
- **Proposed:** One additive migration with nullable `preferred_calendar_code` (`VARCHAR(32)`), `preferred_numbering_system_code` (`VARCHAR(32)`), and `preferred_time_zone` (`VARCHAR(64)`); no backfill, indexes or foreign keys. Reuse locale presentation allowlists and IANA identifiers. Null uses defaults. Scope to self-service profile and personal display, without changing dental numbering, branch business time, stored timestamps, authorization or MFA.
- **Approval and blockers:** Owner schema and scope approval required. Any persistent database migration requires separate approval. T11 is not implemented or accepted; T12 has not started.
- **Files and verification:** Only this report changed. Reviewed existing `LocaleFieldsTest`, `BranchSettingsTest` and `ProfileUpdateTest` coverage and the historical SQLite evidence below; none verifies the proposed user fields. No new tests or browser verification ran. After approval, verify schema and row preservation on confirmed disposable SQLite, preference round trips and validation, cross-account write denial, and English, Dari and Pashto profile behavior before requesting final acceptance.

The users section uses 24 checkpoints and disposable SQLite for step 22. The other tables retain their prior scope except for the later role-permissions update. Users progress is **5 of 24 verified, with 19 remaining**.

- Proposed v5.1 preferences remain absent from the model, schema and user forms. Owner approval is pending for nullable preferred_calendar_code VARCHAR(32), preferred_numbering_system_code VARCHAR(32) and preferred_time_zone VARCHAR(64) using an IANA zone name. Clinic ownership follows branch membership. Account creation and maintenance grant no branch privileges. The baseline MFA flag maps to Laravel Fortify state, with optional MFA unchanged.
- The current working tree adds privileged email protection in app/Services/Users/PlatformAccounts.php and matching locked-field state in the platform and clinic user pages. Successful privileged-email protection checks do not establish production delivery of verification/reset mail or concurrent assignment behavior.
- The focused rerun passed 41 tests with 670 assertions on disposable SQLite. It covered PlatformAccountsTest, PlatformAccountsMigrationTest, PlatformAccountLoginTest, PrivilegedAccountEmailTest, ClinicUserTest, ClinicAccessAcceptanceTest, AuthenticationTest, TwoFactorChallengeTest and ProfileUpdateTest. The deletion issue above is based on the prior isolated result and current source. It was not independently rerun.

## P03.03 Users completion pass (5 December 2026)

This section supersedes the users checkpoint table, the earlier trackers and section F wherever they differ. Nothing is committed. **ACCEPTED by the owner on 5 December 2026, SQLite scope** (see the acceptance record at the end of this section).

### Changes in this pass

- **Settings screens were partly English in Dari and Pashto** (seen in the browser): the settings heading and tabs, breadcrumbs, the password form and the unverified-email notice now use translation. Ten keys added per language. `breadcrumbs.tsx` is shared, so breadcrumb titles with a catalog entry are now translated on other pages too.
- **Clinic user search missed non-ASCII capitals** (reproduced by a failing test): the term was lower-cased by PHP while SQLite lower-cases ASCII only. It now lower-cases both sides in the database, as the platform list does.
- **Clinic user status changed on one click:** it now asks for confirmation, as the platform page does. Language options show native names.
- **Tests added:** `UserListingTest.php`, `platform-users.test.tsx`. No assertion was removed or weakened.
- Another process was running its own T11 check in this folder. Its uncommitted changes (preference validation messages, profile page translation, three catalog keys) were kept and are covered by the results below. Its `t11-*` files, servers and temporary folder were not touched; its results are not used here.

### Task tracker

| Task ID | Task | Current status | Remaining issue | Implemented correction | Verification evidence | Acceptance |
| --- | --- | --- | --- | --- | --- | --- |
| T01 | Schema and FK reconciliation | ACCEPTED | SQLite scope only | Earlier record | Earlier record; full run | Accepted 3 Dec |
| T02 | Deletion and dependency protection | ACCEPTED | Refused closures not audited | Earlier record | UserDeletionGuardTest in full run | Accepted 3 Dec |
| T03 | Activation and deactivation | ACCEPTED | — | Earlier record | AccountStatusTest; browser | Accepted 3 Dec |
| T04 | Session revocation | ACCEPTED | No multi-device browser check | Earlier record | SessionRevocationTest | Accepted 3 Dec |
| T05 | Platform and clinic authentication | ACCEPTED | — | Earlier record | Authentication suites; browser sign-in | Accepted 3 Dec |
| T06 | User scope validation | ACCEPTED | — | Earlier record | UserScopeAuthorizationTest | Accepted 3 Dec |
| T07 | Username and email validation | ACCEPTED | SQLite does not enforce widths | Earlier record | AccountIdentifierValidationTest; browser duplicate refusal | Accepted 3 Dec |
| T08 | Password security | ACCEPTED | Breach check not run | Earlier record | PasswordSecurityTest | Accepted 3 Dec |
| T09 | Optional MFA | EXCLUDED | Excluded by owner | None | — | Not applicable |
| T10 | Preferred locale validation | ACCEPTED | — | Earlier record | PreferredLocaleTest | Accepted 3 Dec |
| T11 | User preference fields | ACCEPTED | Option labels are raw identifiers | Settings frame, breadcrumbs and password form translated | Browser en, fa-AF, ps-AF; ProfileUpdateTest | Accepted 5 Dec |
| T12 | Last-login tracking | ACCEPTED | Remember-me resume not tested on its own | Tests added | UserListingTest | Accepted 5 Dec |
| T13 | Authorization consistency | ACCEPTED | — | None needed | UserAccountMaintenanceTest, UserScopeAuthorizationTest; browser 403 | Accepted 5 Dec |
| T14 | Tenant and branch isolation | ACCEPTED | Clinic accounts are maintained only from the platform | None needed | ClinicUserTest, ClinicAccessAcceptanceTest | Accepted 5 Dec |
| T15 | Self-elevation prevention | ACCEPTED | Concurrent role and email change not tested | None needed | PrivilegedAccountEmailTest, UserRoleTest | Accepted 5 Dec |
| T16 | Administrator lockout prevention | ACCEPTED | No counted last-administrator guard (decision U1) | None (policy) | Owner and self-deactivation protection: AccountStatusTest; browser | Accepted 5 Dec |
| T17 | Privileged email protection | ACCEPTED | Locked field not exercised in browser | None needed | PrivilegedAccountEmailTest | Accepted 5 Dec |
| T18 | Clinic membership integration | ACCEPTED | Employee-only link lists as unassigned (decision U2) | None (preserved membership rule) | ClinicUserTest, BranchMembershipTest | Accepted 5 Dec |
| T19 | Audit logging | ACCEPTED | Most refused operations unrecorded (decision U3) | Boolean serialization fix (accepted earlier) | 20 browser change rows and all events verify | Accepted 5 Dec |
| T20 | Controller and route protection | ACCEPTED | — | None needed | 8 account routes listed; denial tests | Accepted 5 Dec |
| T21 | Listing, search, sort, filter, pagination | ACCEPTED | Platform ignores bad query values; clinic rejects them | Clinic search now matches non-ASCII capitals | UserListingTest; browser | Accepted 5 Dec |
| T22 | React interface | ACCEPTED | Clinic list has no separate detail view; platform pages show no breadcrumb | Clinic status confirmation; native language names | Component tests; browser | Accepted 5 Dec |
| T23 | Sidebar | ACCEPTED | — | None needed | app-sidebar.test.tsx; no account links for an unprivileged user | Accepted 5 Dec |
| T24 | English, Dari, Pashto | ACCEPTED | No native-speaker review; see limitations | 10 keys added per language | Browser; component tests | Accepted 5 Dec |
| T25 | RTL and LTR | ACCEPTED | Mobile width checked on Profile only | None needed | Browser screenshots reviewed, not stored | Accepted 5 Dec |
| T26 | PDF and Excel reports | EXCLUDED | No report approved (decision U4) | None built | — | Accepted 5 Dec |
| T27 | Database constraint tests | ACCEPTED | SQLite only | None needed | See database results | Accepted 5 Dec |
| T28 | Backend regression | ACCEPTED | — | — | 889 tests, 12,491 assertions | Accepted 5 Dec |
| T29 | Frontend component tests | ACCEPTED | Static rendering only | platform-users.test.tsx added | 172 component and 4 query tests | Accepted 5 Dec |
| T30 | Browser workflows | ACCEPTED | See limitations | — | Disposable file SQLite | Accepted 5 Dec |
| T31 | TypeScript | ACCEPTED | — | — | tsc --noEmit clean | Accepted 5 Dec |
| T32 | Production build | ACCEPTED | — | — | npm run build succeeded | Accepted 5 Dec |
| T33 | Disposable SQLite acceptance | ACCEPTED | PostgreSQL not run | — | integrity ok, 0 FK violations | Accepted 5 Dec |
| T34 | CRUD completion | ACCEPTED | Removal is deactivation only | — | CRUD matrix | Accepted 5 Dec |
| T35 | Review report update | ACCEPTED | — | This section | — | Accepted 5 Dec |
| T36 | Final owner acceptance | ACCEPTED | — | — | — | Accepted 5 Dec |

**Completion:** of 36 tasks, 34 accepted and 2 excluded (T09 by instruction, T26 by ruling U4).

### 23 checkpoints

| Checkpoint | Status |
| --- | --- |
| 01 Inspection | ACCEPTED |
| 02 Schema/FK approval | ACCEPTED (T01, T11 schema) |
| 03 Migration | ACCEPTED (no new migration) |
| 04 Model | ACCEPTED |
| 05 Database tests | ACCEPTED |
| 06 Form Requests | ACCEPTED |
| 07 Service | ACCEPTED |
| 08 Authorization | ACCEPTED (U1) |
| 09 Audit | ACCEPTED (U3) |
| 10 Controller/routes | ACCEPTED |
| 11 Listing | ACCEPTED (query is in the controllers, not a separate query service) |
| 12 Search | ACCEPTED |
| 13 Sorting | ACCEPTED |
| 14 Filtering | ACCEPTED |
| 15 Pagination | ACCEPTED |
| 16 React listing and forms | ACCEPTED |
| 17 Sidebar | ACCEPTED |
| 18 Multilingual, RTL/LTR | ACCEPTED (no native review) |
| 19 Reports | EXCLUDED (U4) |
| 20 Backend tests | ACCEPTED |
| 21 Frontend and browser tests | ACCEPTED |
| 22 Disposable SQLite | ACCEPTED |
| 23 Owner acceptance | ACCEPTED |

### CRUD matrix

| Operation | Platform accounts | Clinic accounts | Evidence |
| --- | --- | --- | --- |
| Create | Works | Works | Browser; feature tests |
| List and read | List and detail dialog | List | Browser; UserListingTest |
| Update permitted fields | Works; scope fixed, password not editable here | Same | Browser; feature tests |
| Activate and deactivate | Works, confirmed | Works, now confirmed | Browser; AccountStatusTest |
| Self-service closure | Deactivates and signs out; sign-in then refused | Same rule | Browser (platform); ProfileUpdateTest |
| Administrative removal | Deactivation only; physical delete refused by guard | Same | UserDeletionGuardTest |
| Unauthorized operation | 403, 404 for wrong scope | Same | Browser 403; feature tests |
| Signed audit events | created, updated, activated, deactivated, closed, profile updated, sign-in and sign-out | Same | Signature verification below |

### Results

- **Backend:** full suite 889 passed, 12,491 assertions, in-memory SQLite. Users-related filter: 195 passed, 2,411 assertions. The full run includes the other uncommitted clinic work in this folder.
- **Frontend:** 49 files, 172 component tests and 4 query tests passed. `tsc --noEmit` clean. Production build succeeded. Pint passed on the two PHP files of this pass; `vp check` passed on its changed TSX files.
- **Database constraints:** covered by UserDeletionGuardTest, ClinicUserScopeIntegrityTest, PlatformAccountsMigrationTest and UserListingTest within the full run.
- **Browser:** built-in browser against a new SQLite file outside the repository (testing environment, effective database path checked before seeding, database sessions).
  - Profile preferences: save, reload, clear and invalid-value refusal; English LTR, Dari and Pashto RTL; Profile fits 375 px.
  - Platform users (English): create, duplicate refusal, edit, view, deactivate, activate, own-account refusal, search, sort, paging. Dari and Pashto RTL list.
  - Clinic users: create, edit, cancel and confirm deactivation, reactivate, non-ASCII search (English); Dari and Pashto RTL list.
  - Security page in Pashto; unprivileged account gets Access denied on both lists; self-service closure, then sign-in refused.
- **Browser database after the run:** integrity `ok`, 0 foreign-key violations, 15 audit events and 20 change rows, 0 invalid signatures.
- **Workspace database:** read-only check: integrity `ok`, 0 foreign-key violations, 19 users columns, 2 users, 93 ledger rows for 93 migration files; last written before this pass.
- **Migrations:** none added or changed; none applied to a persistent database.

### Files changed in this pass

`app/Http/Controllers/Platform/ClinicUserController.php`, `resources/js/pages/platform/tenants/clinic-users/index.tsx`, `resources/js/layouts/settings/layout.tsx`, `resources/js/components/breadcrumbs.tsx`, `resources/js/pages/settings/security.tsx`, `resources/js/pages/settings/profile.tsx`, `lang/fa-AF.json`, `lang/ps-AF.json`, `tests/Feature/UserListingTest.php`, `tests/frontend/platform-users.test.tsx`, this report. `public/build` was rebuilt.

### Owner decisions

- **U1 (T16).** Today the configured platform owner cannot be deactivated, closed or changed by others, and can restore any access. There is no rule that counts remaining administrators, and the protection depends on `ROLE_PERMISSION_OWNER_ID` naming an active account. Recommended: accept this as the lockout rule.
- **U2 (T18).** An account linked to a clinic only by an employee record shows as "Not assigned to a clinic yet". Recommended: keep membership-based ownership and accept the label.
- **U3 (T19).** Only the refused privileged email change is audited among refused account operations (refused sign-ins are recorded). Recommended: accept for this module and decide refusal auditing with P03.08.
- **U4 (T26).** Recommended: no account PDF or Excel report.

### Limitations and open dependencies

- SQLite only; PostgreSQL not run. No final clinics or locales sign-off found.
- No native-speaker review. Still English: "Toggle sidebar", the appearance page body, two-factor and passkey details not shown in this run, the "Show password" label on pages that do not pass one, and attribute capitalisation in some English messages. The Pashto search hint does not mention the username. Month names in the Pashto preview come from the browser and appear in Latin letters.
- Not exercised in a browser: password reset and change, two-factor sign-in, the locked privileged email field, clinic list paging, mobile widths other than Profile.
- The development, production and PostgreSQL behavior of earlier accepted items is unchanged.

### Owner acceptance (5 December 2026)

The owner replied "Accept as recommended": rulings U1 to U4 are adopted as recommended above, and P03.03 Users is accepted for the SQLite scope with the listed limitations.

- U1: platform owner protection is the lockout rule; no counted last-administrator guard.
- U2: membership-based clinic ownership stays; the unassigned label for employee-only links is accepted.
- U3: current Users audit coverage is accepted; wider refusal auditing is decided with P03.08.
- U4: no account PDF or Excel report.

The acceptance does not cover PostgreSQL, native-language review, other modules or a commit. Work on Users stops here; Roles has not been started.

### T11 final browser rerun (5 December 2026, after acceptance)

A pasted note from the interrupted T11 check said its rerun after the last label correction was unconfirmed. That script was run from a copy (port, screenshot folder and catalog path changed) in headless Edge against commit `8bec84e` and a new disposable SQLite file. It passed in English LTR, Dari RTL and Pashto RTL: labels and options, save and reload, invalid-value refusal, desktop and 375 px bounds, guest denial, persistence across sign-out and sign-in, clearing, account isolation, and no page errors. ProfileUpdateTest passed 16 tests with 176 assertions and the two related component suites 6 tests. This closes the T11 browser gap; no application code changed.
