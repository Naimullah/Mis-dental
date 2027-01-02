# 189 notification_templates | SQLite implementation review | 31 December 2026

R3.2 · T09 Consent and notification templates · S · Working day 349

**Accepted and closed on SQLite · 31 December 2026.** The owner approved implementation with “Approve 189 as recommended” and signed off with “Accept and close 189 on SQLite”.

## Inspection before implementation

- Searched migrations, application code, configuration, routes, React pages, tests and design notes. No dedicated table, model, route, service, policy, form request or screen was found. The development SQLite schema contains 208 application tables and views. Its document templates handle print layout and its consent templates have separate versioned content. Neither implements event, channel and language selection. No notification_deliveries table was found.
- Searched source, migrations, SQL, documentation and frontend files under `D:\dental\dentalMIS`. Read-only metadata inspection covered database/database.sqlite (10 application tables and views), p03_dev.sqlite (46) and four adjacent backups (46 each). No matching legacy table or notification template fields were found. There are no identified fields to migrate. External databases were outside this inspection.
- [Clinics](../../P05-module-review.md#L345) received owner sign-off on 5 December 2026 and [locales](currencies-locales-sqlite-acceptance-2026-12-07.md) on 7 December 2026. Both keys exist in the development database. Approval here is limited to SQLite.
- [Document template validation](../../app/Services/Documents/DocumentTemplates.php#L113) checks active locales enabled for the clinic. [Patient preferences](../../database/migrations/patients/2026_12_06_010000_create_patients_table.php#L48) allow a missing preferred_locale_code. [Communication methods](../../database/migrations/patients/2026_12_12_000000_create_patient_communication_methods_table.php#L26) distinguish phone, email and WhatsApp. A phone number alone does not establish permission to send SMS.

## Implemented schema

All eight requested columns are required. The ninth is the approved lifecycle field.

| Column | Type | Constraint |
|---|---|---|
| id | BIGINT identity | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | FK clinics.id, restrict deletion |
| event_code | VARCHAR(40) | Validated event key |
| channel | VARCHAR(40) | Approved channel |
| locale_code | VARCHAR(20) | FK locales.code, restrict deletion |
| subject | VARCHAR(160) | Single line, required for every channel |
| body_template | TEXT | Nonblank plain text |
| is_active | BOOLEAN | Explicit true or false |
| deleted_at | TIMESTAMPTZ nullable | UTC DATETIME on SQLite, SoftDeletes |

- Index clinic_id and locale_code. Add unique (clinic_id, id) for future tenant-safe delivery references. A partial unique index on (clinic_id, event_code, channel, locale_code) where deleted_at is null prevents ambiguous lookup, including duplicate inactive drafts. Restore must reject occupied combinations.
- Add a migration, model, factory and synthetic local/testing fixtures. No persistent migration, seed, permission grant or legacy backfill.

## Approved decisions

1. Start with appointment_reminder, appointment_confirmed and appointment_cancelled across email, sms and whatsapp. Keep the lists configurable. This table manages templates only. No sending, delivery implementation or changes to communication consent.
2. Allow only {{clinic_name}}, {{appointment_date}} and {{appointment_time}} as plain-text placeholders. Reject unknown, malformed or missing substitutions, executable syntax and subject line breaks, including after substitution. Use synthetic previews. Never evaluate template code or render raw HTML.
3. Select an active current template for the signed-in clinic, event, channel and patient's preferred enabled language. Use the clinic default only when the preference is absent. If the language is disabled or a matching template is missing, return unavailable. No automatic translation or silent switch away from an explicit preference.
4. Require explicit clinic administrator view, create, update, archive and restore grants with default denial. Derive clinic identity from authenticated membership. Validate and scope all reads and writes. Use transactions and signed audit metadata without message content or substituted values. No hard deletion. Require deactivation before archival, check dependencies, retention and protected codes, and restore inactive only after fresh authorization and conflict checks. Preserve referenced content when deliveries exist.
5. Provide an English, Dari and Pashto React list and form with search, sorting, filters, pagination, preview, validation, loading, empty and denied states. Test RTL at mobile and desktop widths. Verify migrations on in-memory SQLite, audit rollback, tenant isolation, duplicate prevention, locale selection, safe substitutions and archive/restore. Review the diff before owner acceptance.

## Implementation evidence

- The [migration](../../database/migrations/clinics/2027_01_01_000100_create_notification_templates_table.php) creates nine columns, foreign keys, tenant and locale indexes, current-row uniqueness and retention triggers. [SoftDeletes](../../app/Models/Notifications/NotificationTemplate.php) keeps archived records and includes clinic identity in writes. The demo seeder supplies an inactive synthetic reminder only in eligible demo clinics.
- The [clinic policy](../../app/Policies/NotificationTemplatePolicy.php) uses the existing administrator membership checks. The five grants require explicit assignment. The [service](../../app/Services/Notifications/NotificationTemplates.php) validates languages, checks retention, rechecks permissions, and records signed events within the write transaction. Archived templates restore inactive. An occupied combination prevents restoration.
- The [renderer](../../app/Services/Notifications/NotificationText.php) performs one pass over the three allowed tokens. Patient lookup is an internal service for an authorized patient context. An unavailable explicit preference returns no message. The [React page](../../resources/js/pages/clinic/notification-templates/index.tsx) previews synthetic values and never fetches patient details.
- [HTTP routes](../../routes/notification-templates.php) expose clinic-scoped listing, creation, editing, archival and restoration. No delivery endpoint, automatic translation, patient consent changes or export were added. The future delivery guard recognizes clinic_id with notification_template_id or template_id and blocks content changes on an unknown delivery schema.

## Verification

| Check | Result |
|---|---|
| In-memory SQLite | 65 tests passed with 1,286 assertions across eight targeted suites including [notification template tests](../../tests/Feature/NotificationTemplateTest.php), document and consent templates, permissions and medicine ingredient regression coverage. |
| React | 117 tests passed across 14 Vitest files including [seven cases](../../tests/frontend/notification-templates.test.tsx) for this workflow. |
| Chrome | English, Dari and Pashto passed at 360 and 1280 px. Checked direction, overflow, pagination, preview, creation, editing, archival and restoration with application CSS, simulated Inertia props and mocked HTTP. |
| Localization | All 50 workflow keys are present exactly once in both Dari and Pashto JSON catalogs. |
| Static and source review | TypeScript and targeted PHPStan passed. All 18 PHP files passed syntax checks. Scoped Git whitespace checks passed. Implementation files, grant definitions and translations were reviewed. |

The initial test run identified the pending React page. An intermediate run encountered a concurrent permission catalog change for patient branch requests. The constant was present on disk and a fresh run passed. The completed run includes the page and the additional tenant and permission checks. Tests used disposable data. No persistent migration, permissions sync, grant, seeding or outbound message was performed. The delivery dependency check used a test table. The actual notification_deliveries schema is still pending.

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

Owner sign-off recorded on 31 December 2026 for SQLite. All 23 applicable checkpoints are complete. Exports are N/A as documented above. This review ends at table 189.
