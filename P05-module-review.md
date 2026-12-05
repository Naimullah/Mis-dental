# P05 module review

**Platform / System Admin · 1 December 2026**

Inspected checkout `bb9a66b`, including existing local changes. Findings use the supplied baselines and the P05 entries of the [v5.1 sequenced roadmap](<D:/dental/photo/docs/flow docs of development/DentalMIS_v5_1_207_Tables_Sequenced_Development_Implementation_Roadmap.docx>). The roadmap gives field lists and reference targets. Approved detailed DDL and acceptance decisions remain open.

## A. Module status summary

| Table | Verified steps | Remaining steps | Progress | Status |
| --- | ---: | ---: | ---: | --- |
| P05.01 `clinics` | 11 | 12 | 47.8% | Phase A exists; final activation blocked |
| P05.02 `tutorial_steps` | 11 | 12 | 47.8% | Management works; content and clinic audience open |
| P05.03 `tutorial_progress` | 6 | 17 | 26.1% | Platform checklist works; clinic tracking missing |
| P05.04 `announcement_posts` | 14 | 9 | 60.9% | Built; not accepted |
| P05.05 `announcement_translations` | 11 | 12 | 47.8% | Built; not accepted |

## B. Individual table assessment

### Schema and applied migrations

The SQLite file `database/database.sqlite` was opened read-only. The first three tables match the supplied column names and counts. Each returned zero scoped `PRAGMA foreign_key_check` violations. The two announcement tables and their migrations were absent from both schema and ledger. SQLite does not enforce VARCHAR widths by type declaration alone. Application or explicit check limits are identified below.

| Table | Type, nullability and constraints | Live SQLite evidence |
| --- | --- | --- |
| clinics | Integer auto-increment PK. Required unique code VARCHAR(32), name VARCHAR(160), facility/ownership VARCHAR(30), status VARCHAR(20) default draft and locale VARCHAR(20). Short name VARCHAR(80), logo key VARCHAR(500) and timestamps nullable. Locale FK targets locales.code with restrictive update/delete. Checks enforce code format, nonblank name and facility/ownership/status enums. Model blocks code changes and deletion. No equivalent code-immutability trigger was observed. | Batch 20; one row. Locale and status indexes. Insert/update triggers maintain clinic supported locale membership. |
| tutorial_steps | Integer auto-increment PK. Required step_code VARCHAR(60), locale VARCHAR(20), title VARCHAR(160), description TEXT, integer sort order default 0 and boolean active default true. Nullable applies_to_role VARCHAR(100). Unique (step_code, locale_code), locale index and restrictive locale FK to locales.code. Checks cover code, title, order 0–9999 and active flag. The service requires nonblank description up to 4,000, validates active locale and validates a shared role by code. | Batch 21; zero rows. No separate canonical step table or role FK. |
| tutorial_progress | Integer auto-increment PK, nullable bigint-compatible clinic_id, required bigint-compatible user_id, required step_code VARCHAR(60), required completed_at timestamp. Clinic and user FKs restrict update/delete. Unique clinic/user/step, plus partial unique user/step for null clinic. | Batch 21; zero rows. No step_code FK and no clinic/user membership ownership constraint. |
| announcement_posts | Baseline proposes id, clinic_id, branch_id, title, body, published_at, expires_at, created_by and status; roadmap lists clinics.id, clinic_branches.id and users.id. Types, nullability, composite ownership and lifecycle rules await approval. | No migration or table. |
| announcement_translations | Proposed v5.1 columns are clinic_id, announcement_id, locale_code, title and body. Roadmap names clinics.id, announcement_posts.id and locales.id. The locale_code column suggests a code key while the roadmap names an ID target. P01 uses locales.code as its key, as do the applied clinics/tutorial FK references. There is no applied announcement schema to reconcile. | No migration or table. |

A plain FK on progress.step_code cannot reference the localized tutorial rows because step_code alone is not unique. The tutorial service checks logical code availability during HTTP completion, while persistence accepts a code without a matching canonical step. Locale versions share ordering, audience and active fields through the service. Separate first-language requests could pass the application-level uniqueness check in a concurrent server database and create different locale rows for the same code. That race is a source-level risk, pending PostgreSQL verification.

At the clinic root, support tables such as settings, supported locales, translations, legal entities, subscriptions, branches and memberships remain separate extensions. The inspected 11-column clinic record contains no added fields. Detailed owner approval for these P05 boundaries was not established from the roadmap.

### Registered routes

Observed from `php artisan route:list --json` and cross-checked against source. GET also registers HEAD.

| Area | Methods and endpoints | Controls and source |
| --- | --- | --- |
| Clinics | GET and POST /platform/tenants/clinics; PUT /platform/tenants/clinics/{clinic}; PATCH /platform/tenants/clinics/{clinic}/status; GET /platform/tenants/clinics/export/pdf and /export/xlsx | Web/auth; view for listing and exports, manage for writes. `routes/clinics.php`. |
| Tutorial management | GET and POST /platform/tenants/tutorial-steps; PUT /platform/tenants/tutorial-steps/{stepCode}; PUT /platform/tenants/tutorial-steps/{stepCode}/languages/{localeCode} | Web/auth and platform.tutorials.manage. `routes/tutorials.php`. |
| Guide and progress | GET /getting-started; POST and DELETE /getting-started/{stepCode}/complete | Web/auth and actor-only service writes for active platform users. `routes/tutorials.php`. |
| Announcements | No internal post or translation route registered. | Repository search across application, migrations, UI and tests found no implementation. Future internal content needs its own tenant/branch visibility boundary. |

### Khan hospital and activation dependencies

- **Current record.** `KBL`, Khan hospital, clinic ID 1, is draft. It has one branch, `MAIN`, marked as the only main branch. That branch is draft, with no assigned legal entity, country, currency, time zone or default locale. The clinic has one legal entity record and it is draft. There are zero clinic subscription terms, plan entitlements and branch memberships in the inspected database. There are no clinics missing a main branch in this snapshot.
- **Phase A.** `app/Services/Clinics/ClinicService.php` provisions a clinic, settings and a draft main branch in one transaction. `clinic_supported_locales` triggers synchronize the chosen default. Clinic and branch creation are audited. `app/Console/Commands/DiagnoseClinicBranches.php` provides read-only diagnosis. `RemediateClinicMainBranches.php` is a separate scoped remediation command, exercised only by disposable tests during this inspection.
- **Final activation.** `MainBranchCheck.php` requires an active main branch linked to a registered same-clinic legal entity. `BranchService.php` requires branch configuration and registered entity checks. `ClinicStatus.php` permits draft to active/closed, active to suspended/closed and suspended to active/closed. Closed is terminal. P04 subscription and entitlement services exist, but the inspected clinic status transition calls the main-branch/legal condition only. Final subscription eligibility and its lifecycle behavior are approval and integration blockers. The branch unique index guarantees at most one main branch, while provisioning and service checks supply workflow guarantees.

### P05.01 clinics

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Inspected clinic model, Phase A service, tenant routes, UI, tests and workspace row. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | The applied 11 columns match the baseline list and use locales.code. | Confirm detailed keys, types and allowed extensions. | T01 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_28_070000_create_clinics_table.php` is applied in batch 20; focused SQLite tests migrate fresh. | — | — |
| 04 | Model | VERIFIED | `app/Models/Clinic.php` casts status, binds locale and dependent relations, and protects code and deletion through model events. | — | — |
| 05 | Database tests | VERIFIED | `tests/Feature/ClinicSchemaTest.php` and `ClinicTest.php` passed. Live scoped foreign-key check returned zero violations. | — | — |
| 06 | Validation | PARTIAL | `ClinicService` validates normalized code, names, facility/ownership enums, active locale and allowed inputs. | Uses inline validation. Logo workflow and file rules are absent. | T02, T04 |
| 07 | Service | PARTIAL | Phase A atomically creates draft clinic, settings and a draft main branch. Status gate checks active main branch and registered same-clinic entity. | P04 eligibility and activation/entitlement integration are absent from this gate. | T03 |
| 08 | Authorization | VERIFIED | Routes and ClinicService now both require platform.clinics.manage; refusal tested (P05RulesTest) | — | — |
| 09 | Audit | PARTIAL | Clinic and main-branch events now carry clinic_id; tested | Rejected operations not recorded | T10 |
| 10 | Controller/routes | VERIFIED | Runtime route registry and `ClinicTest` confirm scoped list, store, update and status endpoints. | — | — |
| 11 | Listing | VERIFIED | `app/Services/Clinics/ClinicQuery.php` and `ClinicController` supply server listing; HTTP listing tests passed. | — | — |
| 12 | Search | VERIFIED | ClinicQuery searches clinic code and canonical/localized names; query behavior exercised by ClinicTest. | — | — |
| 13 | Sorting | VERIFIED | Allowlisted ClinicQuery sort with clinic ID tie-breaker, exercised in ClinicTest. | — | — |
| 14 | Filtering | VERIFIED | Status, facility and ownership filters in ClinicQuery; combined listing test passed. | — | — |
| 15 | Pagination | VERIFIED | ClinicController paginates server queries with size and retained parameters, covered by ClinicTest. | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/tenants/clinics/index.tsx` provides listing and maintenance controls. Static render suite passed. | Browser flow, logo and final activation dependency feedback remain. | T03, T04, T11 |
| 17 | Sidebar | PARTIAL | Clinic link is gated in `resources/js/components/app-sidebar.tsx`. | Verify navigation with live permissions in a browser. | T11 |
| 18 | Multilingual | PARTIAL | List checked in the browser in Dari and Pashto (RTL), no console errors | No stored clinic translations; forms not checked | T09, T11 |
| 19 | Reports | PARTIAL | Authorized view gate serves PDF/XLSX via `ClinicController`; both formats passed focused tests. | Owner approval for reporting and exact scope remains unconfirmed. | T12 |
| 20 | Backend testing | PARTIAL | `ClinicTest`, `ClinicSchemaTest`, `ClinicSupportedLocaleTest` and main-branch dependency suites passed. | Add final activation, blocked attempts, logo and service authorization coverage. | T02–T04, T11 |
| 21 | Frontend testing | PARTIAL | `tests/frontend/clinics.test.tsx`, `branches.test.tsx` and `app-sidebar.test.tsx` passed static rendering. | Live forms, upload if approved, and direction remain untested. | T11 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite passed. | Approved PostgreSQL target and parity acceptance pending. | T13 |
| 23 | Final approval | AWAITING APPROVAL | Inspection complete. | Owner acceptance after implementation and testing. | T14 |

### P05.02 tutorial_steps

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located model, schema, management controller, onboarding guide, UI and tests. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Eight columns match. Locale references locales.code. Step identity is represented by multiple localized rows. | Approve canonical identity, locale reference and shared settings integrity. | T01, T05 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_28_080000_create_tutorial_steps_table.php` applied in batch 21 and tested via fresh SQLite migrations. | — | — |
| 04 | Model | VERIFIED | `app/Models/TutorialStep.php` used by create/settings/guide tests with shared settings and casts. | — | — |
| 05 | Database tests | VERIFIED | `TutorialTest::test_schemas_match_the_specification` passed; live scoped FK check clean. | — | — |
| 06 | Validation | PARTIAL | `TutorialStepService` validates active locale, title/description, order and shared role. | Inline rules; DB only enforces nonblank title, and role is a code string without FK. | T05 |
| 07 | Service | PARTIAL | Service creates first language, edits translations and changes shared settings together; guide resolves exact/base/configured language. | Canonical identity and locale-aware eligibility are incomplete; shared clinic-template audience cannot resolve through platform role assignments. | T05, T06 |
| 08 | Authorization | VERIFIED | Routes and TutorialStepService now both require platform.tutorials.manage; refusal tested | — | — |
| 09 | Audit | PARTIAL | Successful create/settings/language writes are signed and transactional, with locale in language event identity. | Define rejected-operation events and verify coverage. | T10 |
| 10 | Controller/routes | VERIFIED | Four registered management routes confirmed and HTTP write tests passed. | — | — |
| 11 | Listing | VERIFIED | `TutorialStepController` groups language rows into a step-level list; listing test passed. | — | — |
| 12 | Search | VERIFIED | Admin listing searches step code and title; `TutorialTest` covers grouped search. | — | — |
| 13 | Sorting | VERIFIED | step_code and sort_order sorting both directions tested | — | — |
| 14 | Filtering | VERIFIED | Listing tests cover language, audience and active-status filters. | — | — |
| 15 | Pagination | VERIFIED | Grouped pagination tested: two pages without overlap | — | — |
| 16 | React interface | PARTIAL | `resources/js/pages/platform/tenants/tutorial-steps/index.tsx` renders step/language management. Static tests passed. | Browser interaction and empty/content states need acceptance. | T09, T11 |
| 17 | Sidebar | PARTIAL | Permission-gated Tutorial Steps navigation exists. | Verify live owner, delegated viewer and clinic behavior. | T11 |
| 18 | Multilingual | PARTIAL | Admin list checked in the browser in Dari and Pashto with test content | No real content on the development database; editor not checked | T09, T11 |
| 19 | Reports | AWAITING APPROVAL | No report route found. | Owner to approve scope or exclusion. | T12 |
| 20 | Backend testing | PARTIAL | `tests/Feature/TutorialTest.php` passed for schema, validation, fallback, audience and settings. | Add shared identity races and visibility/completion consistency, plus clinic membership scenarios. | T05, T06, T11 |
| 21 | Frontend testing | PARTIAL | `tests/frontend/tutorial-steps.test.tsx` passed. | Live editing, Unicode and direction untested. | T11 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite passed. | Approved PostgreSQL target and parity acceptance pending. | T13 |
| 23 | Final approval | AWAITING APPROVAL | Inspection complete. | Owner acceptance pending. | T14 |

### P05.03 tutorial_progress

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Located schema, model, `TutorialProgressService`, guide, controller and checklist UI. | — | — |
| 02 | Schema and FK approval | AWAITING APPROVAL | Five baseline columns match, with nullable clinic and missing step FK. | Approve stable reference and membership ownership behavior. | T01, T05, T06 |
| 03 | Migration | VERIFIED | `database/migrations/2026_11_28_080100_create_tutorial_progress_table.php` applied in batch 21 and tested via fresh SQLite migrations. | — | — |
| 04 | Model | VERIFIED | `app/Models/TutorialProgress.php` used by completion tests with stored timestamp. | — | — |
| 05 | Database tests | PARTIAL | SQLite tests cover uniqueness and personal idempotence; live scoped FK check clean. | No step FK or DB rule binding clinic to user membership. | T05, T06 |
| 06 | Validation | VERIFIED | Completion now uses the same audience, active-language and fallback rule as the guide; tested | — | — |
| 07 | Service | PARTIAL | Personal completion is idempotent; hidden steps are refused | Clinic progress and tenant context not built | T06 |
| 08 | Authorization | PARTIAL | HTTP takes authenticated actor only and accepts no user target. Correct platform isolation is tested. | Membership-aware clinic authorization is missing. | T06 |
| 09 | Audit | AWAITING APPROVAL | Code explicitly treats progress as personal checklist state and emits no events. | Approve whether create/undo/rejection must be audited. | T10 |
| 10 | Controller/routes | VERIFIED | GET guide and POST/DELETE completion are registered with auth; isolated platform routes passed. | — | — |
| 11 | Listing | VERIFIED | `TutorialGuide` joins the user's own platform completion state into visible steps. HTTP tests passed. | — | — |
| 12 | Search | AWAITING APPROVAL | Guide supplies an ordered checklist without search. | Approve checklist-only design or specify search. | T12 |
| 13 | Sorting | PARTIAL | Checklist uses step order and code, tested in TutorialTest. | No user-selected sort. Order is derived before resolving visible language, so inconsistent stored shared rows would affect ordering. | T05, T12 |
| 14 | Filtering | PARTIAL | Guide filters by active status and role and resolves language. | No checklist filter controls; clinic context and completion filter scope pending. | T06, T12 |
| 15 | Pagination | AWAITING APPROVAL | Checklist is loaded as one collection. | Approve unpaginated checklist or define server pagination. | T12 |
| 16 | React interface | PARTIAL | `resources/js/pages/getting-started.tsx` displays steps and platform completion; clinic writes disabled. | Clinic progress UX and browser interactions remain. | T06, T11 |
| 17 | Sidebar | PARTIAL | Getting Started is reachable from sidebar. | Verify visibility and empty/disabled user states in live sessions. | T11 |
| 18 | Multilingual | PARTIAL | Getting Started checked and a step ticked in the browser in Pashto; Dari checked | No real content on the development database | T09, T11 |
| 19 | Reports | AWAITING APPROVAL | No progress export route found. | Decide whether user-level or aggregated reporting is approved. | T12 |
| 20 | Backend testing | PARTIAL | `tests/Feature/TutorialTest.php` exercises platform personal scope and duplicate behavior. | Add clinic, hidden-step and concurrent completion/undo cases. | T06, T11 |
| 21 | Frontend testing | PARTIAL | `tests/frontend/getting-started.test.tsx` passed. | Live tick/untick, tenant isolation UX and RTL untested. | T11 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite passed with existing platform behavior. | PostgreSQL and clinic workflow acceptance outstanding. | T06, T13 |
| 23 | Final approval | AWAITING APPROVAL | Inspection complete. | Owner acceptance pending. | T14 |

### P05.04 announcement_posts

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Read-only SQLite, repository and runtime routes confirmed announcement_posts is absent. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved the proposal in section E; the migration follows it | — | — |
| 03 | Migration | VERIFIED | database/migrations/2026_12_02_000000_create_announcement_tables.php; runs on disposable SQLite | Not applied to the development database | T07 |
| 04 | Model | VERIFIED | app/Models/AnnouncementPost.php | — | — |
| 05 | Database tests | VERIFIED | AnnouncementTest: columns, composite branch ownership, status, dates, identity and no-delete guards | — | — |
| 06 | Validation | VERIFIED | AnnouncementTest: text limits, hidden characters, branch, dates, server-set fields | — | — |
| 07 | Service | VERIFIED | AnnouncementTest: draft, publish, archive, scheduling and expiry | — | — |
| 08 | Authorization | VERIFIED | AnnouncementTest: view and manage permissions, other clinic, closed clinic, membership-based reading | — | — |
| 09 | Audit | PARTIAL | Changes are audited with clinic and branch | Refused operations are not recorded | T10 |
| 10 | Controller/routes | VERIFIED | routes/announcements.php; HTTP tests | — | — |
| 11 | Listing | VERIFIED | Management list and clinic user feed, server side | — | — |
| 12 | Search | VERIFIED | Title and text including translations; wildcard characters literal | — | — |
| 13 | Sorting | PARTIAL | Title sorting tested both ways | id, status and publication time sorting not tested | T11 |
| 14 | Filtering | VERIFIED | Status and branch filters tested | — | — |
| 15 | Pagination | VERIFIED | Two pages tested | — | — |
| 16 | React interface | PARTIAL | Component tests; create and publish done in the browser | Edit and archive not exercised in the browser | T11 |
| 17 | Sidebar | PARTIAL | Button on each clinic; sidebar link for clinic users seen in the browser | No sidebar test; clinic button not clicked | T11 |
| 18 | Multilingual | PARTIAL | Management checked in Pashto, feed in Dari and English | Not every screen checked in every language | T11 |
| 19 | Reports | AWAITING APPROVAL | No export built | — | — |
| 20 | Backend testing | VERIFIED | AnnouncementTest, 7 tests | — | — |
| 21 | Frontend testing | PARTIAL | announcements.test.tsx static rendering | No interaction tests | T11 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite passes | No PostgreSQL server | T13 |
| 23 | Final approval | AWAITING APPROVAL | Not accepted | Owner acceptance | T14 |

### P05.05 announcement_translations

| Step | Checkpoint | Current status | Evidence | Remaining issue | Required task |
| --- | --- | --- | --- | --- | --- |
| 01 | Project inspection | VERIFIED | Read-only SQLite, repository and runtime routes confirmed announcement_translations is absent. | — | — |
| 02 | Schema and FK approval | VERIFIED | Owner approved the proposal in section E; the migration follows it | — | — |
| 03 | Migration | VERIFIED | database/migrations/2026_12_02_000000_create_announcement_tables.php; runs on disposable SQLite | Not applied to the development database | T07 |
| 04 | Model | PARTIAL | Read and written with the query builder | No Eloquent model; decide whether one is wanted | T08 |
| 05 | Database tests | VERIFIED | AnnouncementTest: parent/locale uniqueness, composite ownership, locale key, identity guard | — | — |
| 06 | Validation | VERIFIED | AnnouncementTest: active language, required title and text | — | — |
| 07 | Service | VERIFIED | AnnouncementTest: save, remove, exact, base and original fallback | — | — |
| 08 | Authorization | VERIFIED | AnnouncementTest: inherits the announcement's clinic, status and permission checks | — | — |
| 09 | Audit | PARTIAL | Changes are audited with clinic and branch | Refused operations are not recorded | T10 |
| 10 | Controller/routes | VERIFIED | routes/announcements.php; HTTP tests | — | — |
| 11 | Listing | VERIFIED | Translation page and coverage count on the parent list | — | — |
| 12 | Search | VERIFIED | Parent search matches translated title and text | — | — |
| 13 | Sorting | AWAITING APPROVAL | Listed by language code | Approve or ask for the control | T12 |
| 14 | Filtering | AWAITING APPROVAL | Inherited from the parent | Approve or ask for the control | T12 |
| 15 | Pagination | AWAITING APPROVAL | All languages on one page | Approve or ask for the control | T12 |
| 16 | React interface | PARTIAL | Translation page with component tests; checked in the browser | Saving and removing not done in the browser | T11 |
| 17 | Sidebar | AWAITING APPROVAL | Reached from the announcement; no own entry | Approve inherited navigation | T12 |
| 18 | Multilingual | PARTIAL | Page checked in Pashto; Dari translation shown to a reader | Not every language checked | T11 |
| 19 | Reports | AWAITING APPROVAL | No export built | — | — |
| 20 | Backend testing | VERIFIED | AnnouncementTest, 7 tests | — | — |
| 21 | Frontend testing | PARTIAL | announcements.test.tsx static rendering | No interaction tests | T11 |
| 22 | Database acceptance | BLOCKED | Disposable SQLite passes | No PostgreSQL server | T13 |
| 23 | Final approval | AWAITING APPROVAL | Not accepted | Owner acceptance | T14 |

## C. Remaining tasks

P0 denotes critical, P1 high, P2 medium and P3 final acceptance or low priority. No P0 incident was established in this inspection.

| Task ID | Table | Checkpoint | Issue | Required action | Priority | Dependency |
| --- | --- | --- | --- | --- | --- | --- |
| T01 | All | 02 | Detailed schema approval and locale reference conflict | Approve DDL, stable keys, FK semantics, nullability and schema extensions, including announcement locale target. | P1 | Owner, P01 |
| T02 | Clinics, tutorial steps | 06–10, 20 | Maintenance service checks weaker than HTTP policy | Align write boundaries with the P03 abilities, verify active actor and tenant scope, and cover denial and privileged owner access. | P1 | P03 |
| T03 | Clinics | 07, 16, 20 | Final activation missing effective subscription/entitlement gate | Agree final activation and reactivation requirements with P04, T01 and T02. Validate readiness and show dependency failures in UI. | P1 | P04, T01, T02 |
| T04 | Clinics | 06, 16, 20 | Logo key exists without an upload path | Approve storage/access policy, content/type/size validation and upload/replacement UX and tests. | P2 | Owner, clinic authorization |
| T05 | Tutorial steps and progress | 02, 05–07, 13, 20 | Localized rows have no canonical reference and may diverge | Approve canonical step identity and consistent shared metadata. Verify migration integrity and concurrent creation behavior. | P1 | T01, P03 role contract |
| T06 | Tutorial steps and progress | 05–08, 14, 16, 18, 20, 22 | Platform-only progress and mismatched eligibility | Use consistent active-locale/audience eligibility for visibility and completion. Approve clinic membership context, clinic roles, ownership and concurrent tick/undo behavior. | P1 | T05, P03, T02 branch memberships |
| T07 | Announcement posts | 03, 09, 13, 16–19, 21 | Built; not applied to the development database | Owner runs the migration and permission sync; finish browser and sort checks | P1 | Owner |
| T08 | Announcement translations | 04, 13–19, 21 | Built; listing controls and model undecided | Approve inherited listing and navigation, or ask for controls | P2 | Owner |
| T09 | Clinics, tutorial and announcement translations | 16, 18 | Localized content missing | Approve and supply English, Dari and Pashto content and locale fallback expectations. | P2 | Owner, P01/P02, T08 |
| T10 | All | 09, 20 | Incomplete audit decisions and scope | Approve outcomes for rejected writes, clinic/branch attribution, and progress audit policy. Add or test applicable signed transactional events. | P1 | P03, T02, T06–T08 |
| T11 | All | 13–18, 20–21 | Missing browser and integration acceptance | Verify interactive UI, RTL/LTR, tenant isolation, visibility windows, input and rendering safety, recoverability and workflow races. | P1 | T02–T10 |
| T12 | All | 11–19 | Report and separate UI scope unresolved | Approve clinic PDF/Excel access and scope, guide checklist behavior, and whether announcements use parent navigation/listing or reporting. | P2 | Owner, T07/T08 |
| T13 | All | 22 | PostgreSQL and parity acceptance pending | Run on approved disposable PostgreSQL after schema approval and compare FK/index and lifecycle behavior to SQLite. | P1 | Approved target, T01, T11 |
| T14 | All | 23 | Final acceptance outstanding | Record owner acceptance of approved functionality and evidence. | P3 | T01–T13 |

## D. Final summary

**5 tables, 115 checkpoints, 53 verified, 62 remaining, 46.1% complete.** Approved non-applicable checkpoints **0**. All 115 count toward progress.

- **Existing bugs and security gaps.** The guide/completion mismatch and the weaker service checks found earlier are fixed (section E). Administrator recovery and lockout remain a P03 dependency.
- **Schema and activation.** The three existing tables match their baseline names and counts. Progress has no canonical step FK. The announcement translation roadmap conflicts with P01 locale-code convention. Khan hospital has a draft main branch; branch setup, registered legal entity and final subscription/entitlement checks remain open. No existing records were changed.
- **Missing backend and frontend.** Clinic logo handling, P04 activation eligibility and membership-aware clinic tutorial progress are incomplete. Both announcement tables and their entire internal publication/translation workflow are absent. No stored XSS issue was established in an announcement feature because no renderer or endpoint exists. Any approved rollout needs safe content handling, creator attribution, scope inheritance, publishing/expiry behavior and browser coverage. Tutorial content uses administrative text fields with no clinical or patient data dependency.
- **Translations and audit.** Workspace tutorial and clinic translation tables are empty. English/Dari/Pashto locale records are active with LTR/RTL directions, but business content and browser direction remain open. Clinics and tutorial management record successful signed events. Tutorial progress explicitly omits logging, announcement logging is absent and rejected-event policy needs approval. P03 audit integration must preserve integrity and limit sensitive data.
- **Dependencies and implementation order.** Approve schema and authorization first with P01 locale and P03 access/audit owners. Close Phase A service-boundary gaps and agree final activation with P04 subscriptions/entitlements, T01 legal registration and T02 active main branch guarantees. Resolve tutorial identity and branch membership eligibility. Build internal announcements and inherited translations only after approval. Then finish approved localization, reports and browser/database acceptance, and request final owner sign-off.

### Executed checks

| Check | Result | Evidence and limits |
| --- | --- | --- |
| Focused backend | **66 passed, 981 assertions** | `phpunit.xml` disposable SQLite. Selected ClinicTest, ClinicSchemaTest, TutorialTest, MainBranchRemediationTest, DiagnoseClinicBranchesTest, ClinicAccessAcceptanceTest, ClinicSupportedLocaleTest, BranchTest, ClinicLegalEntityTest, ClinicSubscriptionTest and PlanEntitlementTest with `--do-not-cache-result`. |
| React static suites | **21 passed across five files** | `tests/frontend/clinics.test.tsx`, `branches.test.tsx`, `tutorial-steps.test.tsx`, `getting-started.test.tsx` and `app-sidebar.test.tsx`. Two runs with temporary Vitest config and existing generated routes. No browser tests. |
| Workspace schema | **Three tables present; two absent; zero scoped FK violations on existing tables** | `database/database.sqlite` opened read-only. Schema/indexes, ledger, clinic/main branch, legal, subscription, locale and membership evidence above. |
| Route registry | **13 matching entries, no announcement entries** | Laravel route list and source cross-check. |
| PostgreSQL | **Pending** | No approved disposable target for this checkout was supplied. No connection or migration attempted. |

**Owner approval pending.**

## E. Development pass (1 December 2026)

Progress went from 25 to 30 verified checkpoints (26.1%). No migration, permission or real record was changed. Khan hospital (KBL) is still draft.

### Changed
- A tutorial step can be ticked only if the user's guide shows it in their language.
- ClinicService and TutorialStepService check the same ability as their routes.
- Clinic and main-branch audit events carry the clinic.
- Files: `app/Services/Tutorials/TutorialGuide.php`, `TutorialProgressService.php`, `TutorialStepService.php`, `app/Services/Clinics/ClinicService.php`, `tests/Feature/P05RulesTest.php` (new), `tests/Feature/ClinicSettingsTest.php` (setup now grants the ability before creating a clinic).

### Test results
| Check | Result |
| --- | --- |
| `php artisan test` (in-memory SQLite) | 732 passed |
| `npm test` | 135 component tests and 4 query tests passed |
| `npm run types:check`, `npm run build` | Passed |
| Browser, throwaway database | Getting Started, tutorial steps and clinics lists in Dari and Pashto; one step ticked; no console errors |
| PostgreSQL | Not run: no server available and none approved |

The checkout also holds the uncommitted P03 email-protection fix, which is included in these test runs.

### Dependency blockers
- **Clinic activation:** only the main-branch and registered legal entity rule is enforced. Subscription and entitlement eligibility (P04) has no approved rule.
- **Clinic tutorial progress:** needs an approved membership and clinic-role audience rule.

### Decisions needed
1. **Activation rule:** must an active clinic have a current subscription term, and what happens when it lapses?
2. **Clinic tutorial progress:** is it approved, and which clinic does a user with several memberships record against?
3. **Progress audit:** the code deliberately does not audit ticks. Keep, or record them?
4. **Announcements:** approve the proposal below.

### Announcement schema proposal (not created)
**announcement_posts** (the nine original columns, no additions)

| Column | Type and rule |
| --- | --- |
| id | bigint, primary key; unique (clinic_id, id) for translations |
| clinic_id | required, FK clinics.id, restrict |
| branch_id | nullable (empty means the whole clinic); composite FK (clinic_id, branch_id) to clinic_branches (clinic_id, id), restrict |
| title | VARCHAR(200), required |
| body | TEXT, required, plain text up to 10,000 characters, never rendered as HTML |
| published_at | nullable timestamp; a future time schedules the notice |
| expires_at | nullable timestamp, later than published_at |
| created_by | required, FK users.id, restrict; set by the server |
| status | draft, published or archived |

**announcement_translations** (the five original columns)

| Column | Type and rule |
| --- | --- |
| clinic_id, announcement_id | composite FK to announcement_posts (clinic_id, id), restrict |
| locale_code | VARCHAR(20), FK locales.code (not locales.id, matching the applied tables) |
| title | VARCHAR(200), required |
| body | TEXT, required, same rules as the parent |
| key | primary key (announcement_id, locale_code) |

**Proposed rules**
- Lifecycle: draft to published to archived; archived is final; nothing is deleted. Expired is derived from the time, not stored.
- Visible only when published, started and not expired.
- A clinic user sees clinic-wide notices and those of branches where their membership is currently effective.
- Language: the reader's language, then its base language, then the original text.
- Management first by platform staff with two new permissions (view and manage announcements). Clinic-side authoring waits for clinic permission grants, which are disabled today.
- Changes audited with clinic and, where set, branch identified in the record id.
- Account deletion must also be blocked for a user who created an announcement.

## F. Announcements built (1 December 2026)

The proposal in section E was approved and built. Progress is 53 of 115 (46.1%). Earlier statements in this report that the two tables, routes and screens do not exist describe the checkout before this section.

### Test results
| Check | Result |
| --- | --- |
| `php artisan test` (in-memory SQLite) | 740 passed |
| `npm test` | 147 component tests and 4 query tests passed |
| `npm run types:check`, `npm run build` | Passed |
| Browser, throwaway database | Created and published a notice; clinic user read it, in Dari with its translation; the unpublished draft was not shown |
| PostgreSQL | Not run |

The browser check found that the translation page replaced the shared interface strings and language list. It was fixed and is covered by a test.

### Files
New: the migration, `app/Models/AnnouncementPost.php`, `app/Services/Announcements/`, two controllers, `routes/announcements.php`, three pages under `resources/js/pages`, `tests/Feature/AnnouncementTest.php`, `tests/frontend/announcements.test.tsx`.
Changed: `bootstrap/app.php`, `Permission.php`, `config/permissions.php`, `AppServiceProvider.php`, `ProfileController.php`, `ClinicController.php`, the clinics page, the sidebar, Dari and Pashto text.

### Not done on the development database
- `php artisan migrate` (creates the two tables). Until then the announcement screens fail there, and so does account deletion, which now checks them.
- `php artisan permissions:sync --apply` (adds the two permissions so they can be granted). The owner can use the screens without it.

### Found outside P05
The department and position translation page passes props named `translations` and `locales`, the same names as the shared interface strings and language list. By code reading it has the same fault; not fixed or checked in a browser.
## R1.1 clinics — inspection and approval gate (3 December 2026)

- **Current implementation:** Existing clinics migration, model, status enum, permission-gated routes, transactional service, and React workflow page. Creation provisions settings and a draft main branch; activation and reactivation require an active main branch with a registered same-clinic legal entity. The service validates allowed transitions and audits successful writes. The logo key is not editable through normal clinic create/update. No dedicated clinic factory or seeder was found.
- **Legacy migration-defined fields:** In `D:\dental\dentalMIS`, create migration `2026_10_04_065325_create_clinics_table.php` defines `id, code, name, phone, address, status, is_active, created_at, updated_at`. Expansion `2026_10_19_120000_expand_clinics_optional_metadata.php` adds nullable `short_name, logo_storage_key` and widens PostgreSQL code/name to 32/160. No legacy database was queried.
- **Schema reconciliation:** All 11 proposed columns already exist. Aligned in purpose: `id` (SQLite integer autoincrement; bigint auto-ID via Laravel on PostgreSQL), required `default_locale_code VARCHAR(20)` with restrictive FK and index, optional `logo_storage_key VARCHAR(500)`, and unique tenant code. Current → proposed sizes: `code` 32→40, `name` 160→180, `short_name` 80→180, `facility_type` and `ownership_type` 30→40, `status` 20→40. Both timestamps are currently nullable and not timezone-aware declarations; the proposal requires both and asks for PostgreSQL TIMESTAMPTZ.
- **Proposed lifecycle:** Persist `provisioning` instead of `draft`; allow provisioning→active/closed, active→suspended/closed, and suspended→active/closed; closed remains terminal. Keep the existing branch/legal readiness gate for activation and reactivation. Approval is required for changing stored values and callers, and separately for any additional subscription gate or logo workflow.
- **Proposed migration approach:** Do not edit applied migrations. Inspect data and dependent checks/triggers before designing a forward migration; preserve IDs and references. Approve an explicit null-timestamp backfill and source timezone before converting timestamps. Test the upgrade and SQLite integrity on a disposable database before requesting any persistent migration.
- **Verification and blockers:** P01 review records locales as not accepted; no written sign-off was found. Existing P05 evidence records SQLite and static component passes, not a fresh run or browser RTL acceptance for this request. No tests, migrations, or application edits were made here. Step 2 awaits written owner decisions on locales, schema, lifecycle and timestamp handling.


## P05.01 clinics owner sign-off (5 December 2026)

The owner wrote "I sign off Clinics, start Roles". Items open at sign-off: edit form, view dialog, server field errors, Pashto forms and mobile width not checked in a browser; permission catalog sync on the development database not run; the Clinics changes are not committed. The sign-off does not cover a commit, a database write or PostgreSQL.
