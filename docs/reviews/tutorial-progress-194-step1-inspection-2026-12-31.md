# 194 tutorial_progress | SQLite acceptance and closure | 31 December 2026

R4.1 · P05 Tenant root and platform onboarding · Working day 361

**Accepted and closed on in-memory SQLite on 31 December 2026.** The owner approved the inspection and recommendations in writing on 31 December 2026 with “Approve 194 as recommended.”

## Inspection before implementation

- [Migration](../../database/migrations/content/2026_11_28_080100_create_tutorial_progress_table.php) and [model](../../app/Models/Tutorials/TutorialProgress.php) exist. Restrictive clinic and user foreign keys, a user index, unique (clinic_id, user_id, step_code) and a partial unique (user_id, step_code) for NULL clinics already exist. The model has user and clinic relations and a datetime cast. No dedicated progress factory, seeder, policy or form request was found.
- [Routes](../../routes/tutorials.php), [controller](../../app/Http/Controllers/Tutorials/GettingStartedController.php) and [React checklist](../../resources/js/pages/getting-started.tsx) expose GET /getting-started and POST and DELETE /getting-started/{stepCode}/complete. This is a personal checklist without an administrative list, form, search or pagination.
- [Service](../../app/Services/Tutorials/TutorialProgressService.php) allows active platform users to complete offered steps transactionally and idempotently. Unticking physically deletes the row. Neither action is audited. [Guide](../../app/Services/Tutorials/TutorialGuide.php) reads personal NULL-clinic completions. Clinic tracking is disabled. [Branch membership](../../app/Services/Access/BranchMembershipAccess.php) checks clinic users. It cannot itself grant a platform administrator clinic access.
- Development SQLite inspected read-only has zero progress rows. Its step table is still in the original localized form. Apply the accepted [193 normalization](tutorial-steps-193-step1-inspection-2026-12-31.md) first in disposable tests. Both the 193 service and SQLite trigger block step archival when progress exists. Preserve this dependency, including across SQLite table renames.
- No corresponding legacy table or fields were found in accessible PHP, SQL, TypeScript or Markdown under D:\dental\dentalMIS or in the schemas of database/database.sqlite (10 application tables and views), p03_dev.sqlite and four adjacent backups (46 each). No external database was inspected.
- SQLite dependencies are signed off. See [clinics, 5 December](../../P05-module-review.md#L345) and [owner confirmation covering users and clinics](appointment-events-066-step1-inspection-2026-12-17.md#L70). Users are global. A user FK alone does not establish tenant membership.

## Five approved field decisions

| Field | Current | Recommended |
|---|---|---|
| id | Generated PK | Keep required BIGINT identity PK and existing IDs. |
| clinic_id | Nullable FK | Require BIGINT FK to clinics.id for all tenant records. Retain NULL solely for existing platform self-service, an explicit exception to the proposed NOT NULL. |
| user_id | Required FK | Keep required BIGINT FK to users.id. Verify target membership for tenant operations. |
| step_code | Required VARCHAR(60) | Required VARCHAR(40) with restrictive FK to normalized tutorial_steps.step_code. Reject invalid or orphaned codes before copying. |
| completed_at | Required timestamp | Nullable TIMESTAMPTZ stored in UTC. NULL means incomplete. Set completion time on the server. |

## Approved changes

1. Use a forward migration with preflight and transactional verification of IDs, timestamps, scope, counts and uniqueness. Stop on conflicts without truncating codes or assigning a guessed clinic. Preserve both unique indexes and the user index. The tenant key already starts with clinic_id. Add a step lookup index and nullable deleted_at for SoftDeletes. Keep the 193 archive guard working against live progress, including retained history.
2. Keep the personal platform checklist separate from tenant management. Never mix NULL rows into a tenant query. Require explicit view, create and update grants for platform or system administrators and trusted signed-in clinic authority. Deny missing or unauthorized context, including for platform users. Never accept a submitted clinic ID as authority. Validate the target user and step eligibility on writes. Use the existing personal checklist only for the authenticated user's own offered steps.
3. Untick by clearing completed_at. Reserve archive and restore for separately authorized actions with retention, protected-code, membership, eligibility and uniqueness checks. Never auto-restore or hard-delete. Preserve one record per scope, user and step. Use transactions and audit actual changes, including personal checklist changes, without clinical data.
4. Extend the existing model, guide, service and tests. Add a factory, idempotent demo fixtures for disposable environments, form requests and a policy. Add a scoped React management list and form with search, sorting, filters, pagination, English, Dari, Pashto, RTL, validation, loading, empty and denied states.
5. Verify fresh and populated SQLite migrations, duplicate prevention, archived rows, role and membership denial, cross-clinic isolation, audit rollback, personal checklist compatibility and the 193 guard. Review the diff before requesting owner acceptance. No persistent database change or table 195 work is included.

## Baseline

TutorialTest and P05RulesTest passed 18 tests with 290 assertions on in-memory SQLite. The getting-started frontend suite passed 3 tests. These results cover the existing behavior only.

## Implementation and operating scope

- The [SQLite migration](../../database/migrations/content/2027_01_01_000400_scope_tutorial_progress.php) runs after 193, verifies copied progress before switching tables and reinstalls the known step archive guard in the same transaction. It rejects unexpected guards and invalid references. Rollback over populated progress is blocked. Other database engines are unsupported by this migration.
- [Personal checklist](../../app/Services/Tutorials/TutorialProgressService.php) uses only the signed-in platform user's NULL-clinic rows. Unticking clears the UTC timestamp. A repeated action leaves the record and audit history unchanged.
- [Clinic policy](../../app/Policies/TutorialProgressPolicy.php) uses the existing platform gates and an explicit server assignment. No trusted platform-to-clinic session binding was found. The chosen [configuration](../../config/tutorial-progress.php) reads TUTORIAL_PROGRESS_CLINICS as a JSON object mapping platform user IDs to single integer clinic IDs. For example, `{"42":7}` assigns platform user 42 to clinic 7. The default is empty. Even the owner needs an assignment and an active clinic. No assignment was installed. A client cannot supply a clinic or completion timestamp.
- The [management page](../../resources/js/pages/platform/tenants/tutorial-progress/index.tsx) is at /platform/tenants/tutorial-progress. The [clinic service](../../app/Services/Tutorials/ClinicTutorialProgress.php) checks membership and step eligibility, retains archived history and records signed audits in the write transaction. Protected onboarding codes cannot be archived or restored. The [demo seeder](../../database/seeders/Content/TutorialProgressSeeder.php) is limited to disposable in-memory tests.

## Verification on 31 December 2026

- In-memory SQLite passed 59 tests with 909 assertions across TutorialProgressTest, TutorialTest, P05RulesTest, ProfileUpdateTest, PermissionCatalogTest, RolePermissionEditorTest and RolePermissionWorkflowTest. [Progress cases](../../tests/Feature/TutorialProgressTest.php) include populated migration and orphan rejection, the 193 guard, scope isolation, missing authority, view-only access, invalid assignments, audit rollback, duplicate prevention, archive and restore, filtering, pagination and seed replay.
- Vitest passed 35 tests across tutorial progress, tutorial steps, getting started and sidebar suites. Headless Chrome exercised the React page with simulated Inertia responses in English, Dari and Pashto at 360 and 1280 pixels. All six cases passed page width and direction checks, form submission, loading, pagination, archive request, error and empty states. HTTP tests exercised denied access. Live end-to-end testing against a persistent database was outside this run.
- Targeted PHPStan and Oxlint, TypeScript, syntax checks on 21 PHP files, locale key checks and scoped Git whitespace checks passed. Reviewed the changes and new files against the implementation. No persistent database migration, seeding or table 195 work was performed.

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
- [x] 19 Delete / restore
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The project owner accepted and closed 194 on 31 December 2026 with “Accept and close 194 on SQLite.” This acceptance covers in-memory SQLite only. All 23 applicable checkpoints are complete. Table 195 announcement_posts remains outside this review.
