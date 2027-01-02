# 195 announcement_posts | SQLite acceptance and closure | 31 December 2026

R4.1 · P05 Tenant root and platform onboarding · Working days 362–363

**Accepted and closed on in-memory SQLite on 31 December 2026.** The owner approved the inspection and recommendations in writing on 31 December 2026 with “Approve 195 as recommended.”

## Findings before implementation

- The [applied migration](../../database/migrations/content/2026_12_02_000000_create_announcement_tables.php) creates both announcement tables. Posts have nine fields, a unique (clinic_id, id) key used by translations, a composite tenant FK to branches, restrictive clinic and creator FKs, and indexes on (clinic_id, status, published_at), (clinic_id, branch_id) and created_by. Database triggers prevent deletion and identity, clinic or creator changes. The [model](../../app/Models/Announcements/AnnouncementPost.php) uses a status list. No dedicated PHP status enum, post policy, form request or factory was found.
- [Routes](../../routes/announcements.php) expose the authenticated /announcements feed and /platform/tenants/clinics/{clinic}/announcements management. The [controller](../../app/Http/Controllers/Platform/Announcements/AnnouncementController.php) and [service](../../app/Services/Announcements/Announcements.php) support search, filters, sorting, pagination, transactional saves, signed audits, publish and archive. Management checks platform.announcements.view and platform.announcements.manage and scopes posts to the route clinic. Checking a branch belongs to that clinic does not prove that the actor may access it.
- The [feed](../../app/Services/Announcements/AnnouncementFeed.php) checks effective memberships, includes clinic-wide posts and can combine multiple eligible clinics. It filters by publication and expiry and resolves the reader's language, base language and original text. The [management page](../../resources/js/pages/platform/tenants/clinics/announcements/index.tsx), [reader page](../../resources/js/pages/announcements.tsx) and [demo seed](../../database/seeders/Content/DemoClinicContentSeeder.php) exist. Reuse these internal notices. No publication to the public website.
- Development SQLite inspected read-only has two published clinic-wide posts across two clinics, six translation rows and a maximum original title length of seven. No persistent migration was run.
- No equivalent legacy table or fields were found in accessible application, migration, route, frontend or SQL sources under D:\dental\dentalMIS. Read-only schema searches included database/database.sqlite (10 application tables and views), p03_dev.sqlite and four adjacent backups (46 each). No external database was inspected.

## SQLite dependency sign-offs

- [clinic_branches, table 29, 7 December 2026](Dental-MIS-v5.1-CRUD-inspection.md#L1095)
- [clinics, 5 December 2026](../../P05-module-review.md#L345)
- [users, counted as signed off by owner confirmation](appointment-events-066-step1-inspection-2026-12-17.md#L70)

## Nine approved field decisions

| Field | Recommendation |
|---|---|
| id | Keep required BIGINT identity PK. Preserve existing IDs. |
| clinic_id | Keep required BIGINT FK to clinics.id. Derive and verify clinic scope on the server. |
| branch_id | Keep nullable BIGINT with (clinic_id, branch_id) FK to clinic_branches(clinic_id, id). NULL means clinic-wide. |
| title | Reduce required VARCHAR(200) to VARCHAR(180) for original posts. Require nonblank plain text. Reject incompatible upgrades without truncation. |
| body | Keep required TEXT, nonblank plain text and the existing 10,000 character limit. |
| published_at | Nullable TIMESTAMPTZ, UTC. Set through Publish only, now or a scheduled time. |
| expires_at | Nullable TIMESTAMPTZ, UTC. Require a later time than publication when both exist. |
| created_by | Keep required BIGINT FK to users.id. Derive from the authenticated creator and keep immutable. |
| status | Widen required VARCHAR(20) to VARCHAR(40). Keep draft default and three-value CHECK. Add a PHP enum. |

## Approved state and lifecycle decisions

| Named action | From | To |
|---|---|---|
| Create | New | draft |
| Publish | draft | published |
| Archive | draft or published | archived |

Reject all other transitions, including repeat archive, previously a silent no-op. Drafts may change content, permitted audience and expiry. Preserve audited edits to published text and expiry with the branch and publication time locked. A scheduled post becomes visible at publication. Expiry hides it without changing status. Archived is terminal and read-only. Retain the existing no-delete guard and translation history. Use no deleted_at, SoftDeletes or restore for posts because the archive state already handles removal and translations depend on the retained parent.

## Approved additive work

1. Use a new forward migration on in-memory SQLite. Preserve existing indexes, keys, IDs, creator, timestamps and trigger protections. Use UTC storage on SQLite. Verify row contents and translation links on a populated rehearsal and fail atomically on incompatible data. Do not edit the applied migration or change translation definitions.
2. Add a factory and verify demo seed replay. Add a default-deny policy, dedicated create and update grants, validated requests and server checks inside the existing transactional service. Preserve existing explicit managers' create and update rights only within authorized scope. Require update authority for publish and archive.
3. Require a trusted current clinic and explicit allowed branches for platform management. Where no existing trusted assignment is available, use a server-side administrator mapping to one clinic, allowed branch IDs and a separate clinic-wide capability. Never infer authority from a route, submitted ID or tutorial permission. Check both source and target audiences on edits. Scope listings, search, dropdowns and connected translation routes alike. Limit the staff feed to the current eligible clinic and effective branches. Deny missing or ambiguous scope. Allow eligible staff to see clinic-wide notices.
4. Update the existing screens, validate English, Dari and Pashto including RTL, loading, empty, validation and denied states. Test audited create and update, transitions, schedule and expiry, isolation, unauthorized branch access, retention, migration and seed replay. Review the diff before acceptance. Stop before table 196.

## Baseline

[AnnouncementTest](../../tests/Feature/AnnouncementTest.php) passed 7 tests with 141 assertions on in-memory SQLite. The announcements frontend suite passed 7 tests. These cover the existing behavior only.

## Implementation and operating scope

- The [forward-only migration](../../database/migrations/content/2027_01_01_000500_harden_announcement_posts.php) is SQLite-only. It verifies the original post rows and child references in one transaction. It rejects oversized titles and invalid data. The translation table definition is unchanged. The database and [PHP enum](../../app/Enums/AnnouncementStatus.php) guard the approved states. No post deletion or restore action is available.
- [Administrator policy](../../app/Policies/AnnouncementPostPolicy.php) uses [server configuration](../../config/announcements.php). ANNOUNCEMENT_ADMIN_SCOPES accepts JSON keyed by platform user ID. For example, `{"42":{"clinic":7,"branches":[9,10],"wide":false}}` limits user 42 to branches 9 and 10 of clinic 7. The wide flag separately controls clinic-wide notices. The default mapping is empty. No live assignment was made.
- A mapped administrator needs platform.announcements.view and the applicable create or update grant. Legacy platform.announcements.manage retains both within scope. The assignment also applies to the translation routes. The reader feed requires effective membership in exactly one clinic. A missing or ambiguous clinic is denied.
- Publication may be immediate or scheduled. A repeated archive request fails. An archived announcement retains the original text, creator, timestamps and translations.

## Verification on 31 December 2026

- The normal in-memory SQLite run passed 48 tests with 779 assertions across AnnouncementTest, ClinicTest, P05RulesTest, PermissionCatalogTest, RolePermissionEditorTest and RolePermissionWorkflowTest. An earlier unrelated subscription migration setup failure did not recur on the final run. No migrations were excluded from that run.
- [Announcement tests](../../tests/Feature/AnnouncementTest.php) cover the populated upgrade, rejection of an overlong title, translation references, seed replay, scoped grants, branch and clinic isolation, validation, invalid transitions, scheduling, expiry, archive retention and audit rollback.
- Vitest passed 12 tests across announcements and clinics. Headless Chrome exercised the management page with simulated Inertia responses in English, Dari and Pashto at 360 and 1280 pixels. All six cases passed width, direction, form constraints, loading, filter, publication request, error and empty checks. HTTP tests covered denied access. Live end-to-end testing against a persistent database was outside this run.
- Targeted PHPStan and Oxlint, TypeScript, locale key checks, syntax checks on 19 PHP files and the scoped Git whitespace check passed. Reviewed the changes and new files. No persistent database migration or seed was run. Table 196 was not started.

## Tracker

- [x] 01 Inspect
- [x] 02 Approve schema
- [x] 03 Migration
- [x] 04 Model
- [x] 05 DB integrity
- [x] 06 Validation
- [x] 07 Service
- [x] 08 Authorization
- [x] 09 Audit
- [x] 10 HTTP
- [x] 11 Listing
- [x] 12 Search
- [x] 13 Sorting
- [x] 14 Filtering
- [x] 15 Pagination
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- N/A 19 Delete / restore. Terminal archive preserves post and translation history.
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The project owner accepted and closed 195 on 31 December 2026 with “Accept and close 195 on SQLite.” Acceptance covers in-memory SQLite only. All 22 applicable checkpoints are complete. Table 196 announcement_translations remains outside this review.
