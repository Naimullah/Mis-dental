# 193 tutorial_steps | SQLite acceptance and closure | 31 December 2026

R4.1 · P05 Tenant root and platform onboarding · S · Working day 360

**Accepted and closed on in-memory SQLite on 31 December 2026.** The owner approved the inspection and proposed split in writing on 31 December 2026 with “Approve 193 as recommended”.

## Application before implementation

- [Migration](../../database/migrations/content/2026_11_28_080000_create_tutorial_steps_table.php) and [model](../../app/Models/Tutorials/TutorialStep.php) store one row per (step_code, locale_code). The locale FK is restrictive. The locale and listing indexes exist. There is no dedicated step factory, translations table or deleted_at column.
- [Routes](../../routes/tutorials.php) and [controller](../../app/Http/Controllers/Platform/Tutorials/TutorialStepController.php) support listing, creating a step with its first language, updating shared settings and adding or editing a language. The [service](../../app/Services/Tutorials/TutorialStepService.php) authorizes through platform.tutorials.manage, validates inputs, synchronizes settings and records signed transactional audits. Today deactivation is the removal mechanism. No dedicated step policy or form request was found.
- [React page](../../resources/js/pages/platform/tenants/tutorial-steps/index.tsx) and [dialogs](../../resources/js/components/tutorials/tutorial-step-dialogs.tsx) already support grouped listings, search, filters, ordering and pagination. [PlatformContentSeeder](../../database/seeders/Content/PlatformContentSeeder.php) writes the multilingual rows directly. Preserve the existing screens and update their data sources.
- [TutorialGuide](../../app/Services/Tutorials/TutorialGuide.php) resolves active language fallback and role visibility. It reads global role assignments. The [progress migration](../../database/migrations/content/2026_11_28_080100_create_tutorial_progress_table.php) stores step_code without an FK. Progress is an existing logical dependency even though only translations appear downstream on the sheet. Keep progress records, codes and completion semantics intact. Do not start table 194 or expand branch eligibility.
- [Locales](currencies-locales-sqlite-acceptance-2026-12-07.md) received written SQLite acceptance on 7 December 2026. PostgreSQL verification remains deferred.

## Read-only evidence

Development SQLite contains 208 application tables and views, 3 locales, 12 tutorial rows and 0 progress rows. Each of en, fa-AF and ps-AF has four rows. The codes are welcome, clinic.profile, branch.hours and patients.register. No conflicting shared settings, oversized values under the proposed limits or inbound SQLite foreign keys to tutorial_steps were found. All 12 audience values are NULL, meaning everyone. No role uses the proposed reserved value `*`.

No matching legacy table or fields were found in accessible source, migrations, SQL, documentation or frontend files in `D:\dental\dentalMIS`. Read-only inspection included database/database.sqlite (10 application tables and views), p03_dev.sqlite (46) and four adjacent backups (46 each). Legacy onboarding references concern clinic lifecycle. No external database was inspected.

## Eight approved field decisions

| Proposed field | Current storage | Recommended target |
|---|---|---|
| id | Generated integer PK per language row | Required BIGINT identity PK per step. Preserve the lowest existing ID for each code. |
| step_code | VARCHAR(60), required | Required VARCHAR(40), immutable and globally unique, including archived steps. Keep lowercase code syntax. |
| locale_code | VARCHAR(20), required | Required on tutorial_step_translations, restricted FK to locales.code, indexed. |
| title | VARCHAR(160), required | Required VARCHAR(180) on translations, nonblank plain text. |
| description | TEXT, required | Nullable TEXT on translations. Keep the existing 4,000 character application limit. |
| sort_order | INTEGER, required | Required BIGINT on steps. Preserve 0–9999 and deterministic code ordering for ties. |
| applies_to_role | VARCHAR(100), nullable | Required VARCHAR(160) on steps. Convert NULL to reserved `*` for everyone. Validate other values against eligible role codes. |
| is_active | Boolean, required | Required boolean on steps. Retain the active default. |

Add nullable deleted_at to the parent for SoftDeletes. The parent then has six columns. Create only the translation storage needed by 193 with id, tutorial_step_id, locale_code, title and description. Keep each former localized row ID as its translation ID. Use a restrictive parent FK and unique (tutorial_step_id, locale_code). Reuse this table when the translations task arrives.

## Approved changes

1. Use a new forward migration. Do not edit the applied migration. Preflight every database for incompatible lengths, unrecognized roles, missing locales, inconsistent settings and conflicting identifiers. Stop on anomalies without truncating, merging conflicting values or guessing. On disposable SQLite rename the original table to tutorial_steps_legacy, retain it read-only and use distinct index names for the new tables. Copy and verify all IDs, settings, language pairs and text in one transaction. Rehearse 12 localized rows becoming 4 steps and 12 translations. No persistent migration or removal of legacy data.
2. Update the service, models, factory, seed, guide, validation, routes, role checks and existing page together. Keep the admin list and guide compatible. Create the first translation atomically with the parent. Allow edits without changing codes. Add default-deny view, create, update, archive and restore permissions. Preserve existing authorized manager access for view, create and update during transition. Require separate authority to archive and restore. Audit each mutation without copying tutorial text into audit logs. No clinical information is required.
3. Deactivate before archive. Block archival for seeded protected codes or recorded progress. Preserve translations as owned content. Never hard-delete them as a side effect. Require fresh authorization and checks for conflicts, protection, role eligibility and usable translations on restore. Restore inactive. Keep archived steps out of the guide and ensure reseeding never reactivates them.
4. Test migration replay and populated upgrades on in-memory SQLite, audit rollback, authorization, duplicate prevention, language fallback, progress preservation, archive and restore, and updated seed idempotency. Check English, Dari and Pashto including RTL, validation, empty, loading and access-denied states. Review the diff before acceptance.

## Baseline

Before implementation, TutorialTest and P05RulesTest passed 14 tests with 211 assertions on in-memory SQLite. The tutorial management and getting-started frontend suites passed 6 tests. These results cover the existing implementation only.

## Implementation evidence

- The [forward migration](../../database/migrations/content/2027_01_01_000300_normalize_tutorial_steps.php) is SQLite-only. It preserves the original rows in a read-only table and rejects rollback over populated history. No persistent database migration or seed was run. Other database engines remain unverified.
- [TutorialTest](../../tests/Feature/TutorialTest.php) exercises a synthetic 12-row upgrade to four steps and twelve translations, conflicting settings, preserved IDs and completion, reseeding twice, locale fallback, optional descriptions, code limits, transaction rollback on audit failure, default denial, view-only grants, legacy manager restrictions and archive and restore checks. A restored step remains inactive. The existing progress table and completion routes are unchanged.
- The in-memory SQLite run of TutorialTest, P05RulesTest, PermissionCatalogTest, RolePermissionEditorTest and RolePermissionWorkflowTest passed 35 tests with 614 assertions. The tutorial steps, getting started and sidebar Vitest suites passed 33 tests. Targeted PHPStan, PHP syntax checks, TypeScript, Oxlint and the scoped Git whitespace check passed.
- Headless Chrome exercised the React page with simulated Inertia responses in English, Dari and Pashto at 360 and 1280 pixels. All six cases passed the direction and page width checks, add and settings dialogs, archive request, loading, error and empty states. HTTP tests covered validation and denial. These checks do not cover a live browser session against a persistent database.
- Reviewed the scoped diff and new files. No export or hard-delete action was added. Table 194 was not started.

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

The project owner accepted and closed 193 on 31 December 2026 with “Accept and close 193 on SQLite.” This acceptance covers in-memory SQLite only. Table 194 tutorial_progress remains outside this review.
