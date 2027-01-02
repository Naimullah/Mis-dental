# 196 announcement_translations | SQLite acceptance and closure | 31 December 2026

R4.1 · P05 Tenant root and platform onboarding · Working day 364

**Accepted and closed on in-memory SQLite on 31 December 2026.** The owner approved the inspection and recommendations in writing on 31 December 2026 with “Approve 196 as recommended.”

## Findings before implementation

- The [original migration](../../database/migrations/content/2026_12_02_000000_create_announcement_tables.php) already defines the five required fields. The [removal migration](../../database/migrations/core/2026_12_08_000000_add_soft_delete_to_removable_records.php) adds deleted_at. The primary key is (announcement_id, locale_code). A restrictive (clinic_id, announcement_id) FK references announcement_posts(clinic_id, id). The locale FK, clinic and locale indexes and identity trigger exist. The parent enforces clinic ownership indirectly. The separate FK from clinic_id to clinics.id is missing.
- [Routes](../../routes/announcements.php) and the [controller](../../app/Http/Controllers/Platform/Announcements/AnnouncementController.php) provide a nested GET page, PUT save and DELETE removal. The [service](../../app/Services/Announcements/Announcements.php) validates active languages and plain text, locks the authorized parent, rejects archived edits and audits changes transactionally. PUT currently creates, overwrites or clears deleted_at. It cannot distinguish duplicate creation from an edit or explicit restoration.
- The [parent policy](../../app/Policies/AnnouncementPostPolicy.php) enforces the assigned clinic and audience. Translation writes use the broad manage grant. No dedicated translation model, factory, policy or form request was found. [DemoClinicContentSeeder](../../database/seeders/Content/DemoClinicContentSeeder.php) supplies demo translations.
- The [React editor](../../resources/js/pages/platform/tenants/clinics/announcements/translations.tsx) handles language direction, validation and removal on a separate page linked from the [parent list](../../resources/js/pages/platform/tenants/clinics/announcements/index.tsx). The [feed](../../app/Services/Announcements/AnnouncementFeed.php) tries the reader's exact and base languages and then original text. It skips the clinic default.
- Development SQLite inspected read-only has six active translations, zero removed, two posts and two clinics. Languages are en, fa-AF and ps-AF. The longest title is 10 characters and longest body 51. SQLite reported no foreign key violations for this table.
- No matching legacy table or fields were found in accessible source, SQL or documentation under D:\dental\dentalMIS. Read-only checks included database/database.sqlite (10 application tables and views), p03_dev.sqlite and four adjacent backups (46 each). No external database was inspected.

## SQLite dependency sign-offs

- [announcement_posts, 31 December 2026](announcement-posts-195-step1-inspection-2026-12-31.md)
- [clinics, 5 December 2026](../../P05-module-review.md#L345)
- [locales, 7 December 2026](currencies-locales-sqlite-acceptance-2026-12-07.md)

## Approved schema

| Field | Recommendation |
|---|---|
| clinic_id | Required BIGINT. Add a restrictive direct FK to clinics.id and retain the composite parent FK. |
| announcement_id | Required BIGINT. First PK component and tenant-scoped reference to the parent. |
| locale_code | Required VARCHAR(20). Second PK component and restrictive FK to locales.code. |
| title | Required VARCHAR(200). Keep the translation limit independent of the 180-character original post limit. |
| body | Required TEXT. Retain the nonblank plain-text rule and 10,000-character limit. |
| deleted_at | Retain the existing nullable removal timestamp with explicit composite-key scopes. |

## Approved changes

1. Use a forward migration on disposable SQLite. Verify live and removed rows, text, identities, foreign keys, indexes and triggers before committing. Do not add a surrogate ID. Add a composite-key-safe model and factory, reuse the demo seed and verify replay.
2. Keep the 195 clinic and branch checks on every operation. Derive clinic and parent from authorized context. Add default-deny translation view, create and update grants and distinct removal and restore authorization. Preserve current authorized viewers and managers for existing actions within scope. Require explicit restore authority. Keep archived posts read-only.
3. Separate create, update, remove and restore. Reject duplicate creation including removed keys. Validate active language, parent, retained content and conflicts before restoration. Use transactions and signed audits for each actual change. Never log translation text. No physical deletion.
4. Embed reusable translation fields in the saved announcement editor under clinic settings. Keep the existing nested link compatible. Show available and removed languages, validation, empty, loading and denied states in English, Dari and Pashto. Check RTL.
5. Resolve active, nonremoved translations in order of reader locale, reader base language, clinic default locale, clinic default base language, then original post. Skip duplicate candidates. Cover duplicate and cross-clinic attempts, branch denial, archived parents, fallback, restoration, audit rollback and populated migration. Review the diff before acceptance. Stop before table 197.

## Baseline

[AnnouncementTest](../../tests/Feature/AnnouncementTest.php) passed 14 tests with 201 assertions on in-memory SQLite. The [frontend announcement suite](../../tests/frontend/announcements.test.tsx) passed 8 tests. These cover existing behavior only.

## Implementation evidence

- The [forward-only SQLite migration](../../database/migrations/content/2027_01_01_000600_harden_announcement_translations.php) compares original and copied values including removal timestamps before replacing the table. The direct clinics FK complements the composite parent FK. The [model](../../app/Models/Announcements/AnnouncementTranslation.php) scopes rows by clinic, parent and removal state. The [factory](../../database/factories/Announcements/AnnouncementTranslationFactory.php) accepts an existing post and language. The existing demo seeder passed replay.
- [Nested routes](../../routes/announcements.php) now use POST for creation, PUT for editing, DELETE for logical removal and PATCH on the restore subpath for explicit restoration. Clients previously creating translations with PUT must use POST. Neither creation nor editing can restore a removed language. Restoration validates the retained content and requires an active language and editable parent.
- The [policy](../../app/Policies/AnnouncementTranslationPolicy.php) checks parent clinic and audience authority from 195. Existing scoped viewers and managers retain their previous actions. Restore requires the platform owner or an explicit platform.announcement_translations.restore grant within that same scope. Existing administrator assignments remain necessary. No live permissions were changed.
- The [editor](../../resources/js/pages/platform/tenants/clinics/announcements/translations.tsx) is shared by the saved post editor and the existing nested page. Removed rows expose only their language and removal state. Feed fallback includes clinic default and its base language before original content.

## Verification on 31 December 2026

- In-memory SQLite passed 53 tests with 849 assertions across AnnouncementTest, ClinicTest, P05RulesTest, PermissionCatalogTest, RolePermissionEditorTest and RolePermissionWorkflowTest. [Announcement cases](../../tests/Feature/AnnouncementTest.php) cover active and removed migration data, direct and composite foreign keys, duplicate rejection, updates, fallback, scoped access, explicit restoration, audit rollback and archived parents.
- Vitest passed 13 tests across the announcements and clinics suites. Headless Chrome exercised the embedded editor with simulated Inertia responses in English, Dari and Pashto at 360 and 1280 pixels. All six cases passed layout, creation, editing, restore request, loading, error and empty checks. HTTP tests covered access denial. These browser checks did not use a persistent backend.
- Targeted PHPStan and Oxlint, TypeScript, locale key checks, PHP syntax checks on 14 files and the scoped Git whitespace check passed. Reviewed scoped edits and new files. No persistent migration, seeding or work on table 197 was performed. Other database engines remain unverified.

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
- N/A 13 Sorting. The editor uses a fixed language-code order.
- N/A 14 Filtering. The bounded language list is already scoped to a single saved post.
- N/A 15 Pagination. All languages for the selected post appear together.
- [x] 16 React UI
- [x] 17 Create
- [x] 18 Update
- [x] 19 Delete / restore
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The project owner accepted and closed 196 on 31 December 2026 with “Accept and close 196 on SQLite.” Acceptance covers in-memory SQLite only. All 20 applicable checkpoints are complete. Table 197 subscription_plans remains outside this review.
