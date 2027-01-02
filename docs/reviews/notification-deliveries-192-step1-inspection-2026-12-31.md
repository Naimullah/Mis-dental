# 192 notification_deliveries | SQLite implementation review | 31 December 2026

R3.2 · S11 Notifications and gated offline facilities · L · Working days 356–359

**Accepted and closed on SQLite · 31 December 2026.** The owner approved implementation with “Approve 192 as recommended” and signed off with “Accept and close 192 on SQLite.”

## Inspection before implementation

No dedicated migration, model, route, service, policy, form request, React page, factory or seeder for patient notification deliveries was found. The development SQLite file has 208 application tables and views. It contains two clinics, two branches, three locales and six patients. Neither notification_templates nor notification_deliveries is installed there. Verify the source migrations in order on in-memory SQLite. No persistent database change is requested.

Two references in the new app need attention.

- [Table 189 retention guard](../../app/Services/Notifications/NotificationTemplates.php#L96) already recognizes clinic_id and template_id. [Its test](../../tests/Feature/NotificationTemplateTest.php#L141) creates a placeholder table with those two columns. Replace that fixture with a valid delivery against real parents and keep the retention assertions.
- [Template selection](../../app/Services/Notifications/NotificationTemplates.php#L124) currently requires clinic administrator template visibility. Extract shared selection and plain-text rendering behind separately authorized callers. Staff must have delivery permissions and patient access without acquiring template administration rights. Keep the existing administrator checks. [Configured channels](../../config/notification-templates.php) are email, sms and whatsapp. [Communication methods](../../database/migrations/patients/2026_12_12_000000_create_patient_communication_methods_table.php#L26) distinguish email, phone and whatsapp and have verification and removal timestamps. A verified contact does not establish permission to send.

## Legacy comparison

Searched migrations, PHP, SQL, frontend and documentation under `D:\dental\dentalMIS`. Read-only metadata inspection covered database/database.sqlite (10 application tables and views), p03_dev.sqlite (46) and four adjacent backups (46 each). No equivalent patient notification delivery table or field mapping was found. External databases were outside this inspection.

The related user_invitation_deliveries table has fields id, invitation_id, invitation_version, encrypted_payload, state, attempts, available_at, lease_token, lease_expires_at, sent_at, last_error_code, created_at and updated_at. These are account invitations. Do not copy their payloads, leases or delivery states into patient history.

## Dependency evidence

| Parent | SQLite acceptance | Reference key |
|---|---|---|
| clinic_branches | [7 December 2026, table 29](Dental-MIS-v5.1-CRUD-inspection.md#L1095) | [clinic_id, id](../../database/migrations/clinics/2026_11_28_090000_create_clinic_branches_table.php#L94) |
| clinics | [5 December 2026](../../P05-module-review.md#L345) | id |
| locales | [7 December 2026](currencies-locales-sqlite-acceptance-2026-12-07.md) | code |
| notification_templates | [31 December 2026, table 189](notification-templates-189-step1-inspection-2026-12-31.md#L5) | [clinic_id, id](../../database/migrations/clinics/2027_01_01_000100_create_notification_templates_table.php#L27) |
| patients | [7 December 2026, table 49](Dental-MIS-v5.1-CRUD-inspection.md#L1500) | [clinic_id, id](../../database/migrations/patients/2026_12_08_010000_add_patient_clinic_identity_index.php#L11) |

## Implemented schema

The 12 approved definitions and both optional snapshots give 14 columns. The owner approved application-issued references and queue admission as the logical attempt time.

| Column | Type | Required | Rule |
|---|---|---|---|
| id | BIGINT identity | Yes | Primary key, SQLite INTEGER PRIMARY KEY AUTOINCREMENT |
| clinic_id | BIGINT | Yes | FK clinics.id |
| branch_id | BIGINT | Yes | Tenant FK to clinic_branches |
| template_id | BIGINT | Yes | Tenant FK to notification_templates only. No consent_templates reference. |
| patient_id | BIGINT | Yes | Tenant FK to patients |
| channel | VARCHAR(40) | Yes | Match the selected active template |
| recipient_masked | VARCHAR(160) | Yes | Server-generated mask only |
| provider_ref | VARCHAR(40) | Yes | Opaque application-issued correlation reference reused for retries |
| status | VARCHAR(40) | Yes | Start queued, PHP enum and SQLite CHECK |
| attempted_at | TIMESTAMPTZ | Yes | Start of the logical delivery attempt, including queue admission |
| delivered_at | TIMESTAMPTZ | No | Present only for delivered, at or after attempted_at |
| error_code | VARCHAR(40) | No | Allowlisted code only for failed, no raw provider errors |
| locale_code_snapshot | VARCHAR(20) | No | FK locales.code, resolved language |
| rendered_content_hash | CHAR(64) | No | Lowercase hex HMAC-SHA-256 of the canonical rendered subject and body using a dedicated server key |

Use UTC DATETIME on SQLite. Restrict deletion of referenced parents. Pair clinic_id with branch_id, template_id and patient_id in composite foreign keys to each parent's (clinic_id, id). Index all five requested FK columns. Add unique (clinic_id, provider_ref) and a branch timeline index on (clinic_id, branch_id, attempted_at, id). Test the actual FK targets via SQLite metadata and reject cross-clinic pairs.

## Approved decisions

1. **Queue semantics.** Issue an opaque reference before the first queue submission. Reuse it for the same operation across timeouts and retries. The required provider_ref is a correlation key supplied to a provider, not evidence of provider acceptance. The required attempted_at is queue admission time, not proof of dispatch. If actual provider-assigned IDs and dispatch times are required instead, both fields must allow null while queued and a separate idempotency key is needed.
2. **Protected snapshots.** Resolve the active template, enabled patient-preferred locale and authorized verified contact server-side. Fall back to the clinic default only for an absent preference. Bind the locale and fingerprint once when rendering for the attempt. Require both before recording sent. Recheck authorization and matching content before dispatch. Refuse changed or missing inputs. Never store or log raw recipients, content, substitutions, provider payloads, tokens or secrets. Keep fingerprints and full references out of UI, audit and export data. Use a disposable key for tests.
3. **Idempotency and history.** Exact same-scope replays return the original result without another row, action or audit. Reject conflicting reuse without revealing another branch's data. Retry transient work only while queued with the same reference. A terminal failure stays historical. A deliberate new attempt needs a new reference. Block physical deletion, replacement, identity edits and terminal changes. No soft deletion, restore or generic status editor.
4. **Access.** Require explicit branch-scoped view, create and update permissions with effective membership and patient visibility. Recheck them on each action. Validate inputs and enforce allowed transitions in a transaction with signed metadata-only audit events. Use named actions only. No action grants access to patients.
5. **Delivery boundary.** Implement the workflow with synthetic local/testing provider outcomes. Do not send live messages. Keep real dispatch and provider confirmations disabled until an authorized provider, contact and consent checks, key provisioning and authenticated receipts are available. Staff may queue or cancel an eligible record. Only a trusted integration or clearly marked test simulator may record provider outcomes. No arbitrary staff assertion of delivery.
6. **Screen and tests.** Provide a branch-scoped React list, filters, sorting, pagination and named action buttons. Use English, Dari and Pashto with RTL checks, validation, loading, empty and denied states. Test migration replay, audit rollback, template retention, state and timestamp integrity, masked data, immutable snapshots, idempotent retries, cross-clinic and branch denial, and no outbound sends. Add a model, factory and synthetic demo seed data. No persistent migration, permission sync or grants.

## Implemented state transitions

| Named action | From | To |
|---|---|---|
| Queue | New | queued |
| Record provider acceptance | queued | sent |
| Confirm delivery | sent | delivered |
| Record final failure | queued or sent | failed |
| Cancel before dispatch | queued | cancelled |

Delivered, failed and cancelled are terminal. Reject all other moves. Duplicate matching receipts are idempotent. Cancellation after provider acceptance is unsupported.

## Implementation evidence

- The [migration](../../database/migrations/clinics/2027_01_01_000200_create_notification_deliveries_table.php) creates the composite keys, indexes, state checks and SQLite retention triggers. [Table 189 tests](../../tests/Feature/NotificationTemplateTest.php) use a real linked delivery. Changing referenced content or deleting history fails. The [status enum](../../app/Enums/NotificationDeliveryStatus.php) restricts named transitions.
- The [policy](../../app/Policies/NotificationDeliveryPolicy.php) combines branch membership, patient view and explicit delivery permissions. Queueing and simulated acceptance also require appointment visibility and sensitive patient access. The [service](../../app/Services/Notifications/NotificationDeliveries.php) scopes records to accessible patients and the operating clinic and branch. No template administration rights are granted. Signed audit records contain action metadata.
- All current template events are appointment-based. [Snapshot resolution](../../app/Services/Notifications/DeliverySnapshot.php) takes the appointment number, resolves the appointment within the branch and derives the patient, local date and time, active template and verified primary contact. Reminders and confirmations use confirmed appointments. Cancellation notices use cancelled appointments. The HMAC binds the rendered subject and body to the appointment, contact and context. Changes to the contact can therefore be detected even when the displayed mask stays the same.
- The [React workflow](../../resources/js/pages/clinic/notification-deliveries/index.tsx) searches by delivery ID and filters by status and channel. Each new queue form generates a UUID. A retry in that form reuses it. The server derives the opaque reference and rejects mismatched snapshots. A newly opened form starts a separate operation. Re-entering the appointment number for simulated acceptance permits revalidation without storing an appointment number or message body on the delivery.
- No live transport, provider receipt handling or sending consent inference was introduced. A dedicated NOTIFICATION_DELIVERY_HMAC_KEY of at least 32 bytes is required for queueing. No persistent key was provisioned. NOTIFICATION_DELIVERY_SIMULATOR defaults off and is honored only in local or testing environments. The [demo seeder](../../database/seeders/Content/DemoNotificationDeliverySeeder.php) adds a cancelled fixture only where a demo clinic has a patient and an active matching synthetic template. It leaves inactive templates unchanged.

## Verification

| Check | Result |
|---|---|
| In-memory SQLite | 77 tests passed with 1,364 assertions across ten targeted suites including [nine delivery tests](../../tests/Feature/NotificationDeliveryTest.php), templates, permissions, communication methods and branch access. |
| Frontend | 129 tests passed in 17 Vitest files including [six delivery cases](../../tests/frontend/notification-deliveries.test.tsx). |
| Chrome | English, Dari and Pashto at 360 and 1280 px passed layout, paging, queue, cancellation and all three simulation controls. Used application CSS and simulated Inertia and HTTP responses. All 47 workflow labels were present once in each translation file. |
| Static and source review | TypeScript, targeted PHPStan, syntax checks on 22 PHP files and scoped Git whitespace checks passed. Reviewed tracked and untracked files, permissions and localization. |

The first integrated run reached the missing React page while it was being built. The final run includes that page and regression coverage for repeated acceptance with a different appointment number. Tests verify the corrected notification_templates target, cross-tenant FK rejection, branch and role denial, retention, masked responses, language selection, snapshot conflicts, replay safety, invalid moves and audit rollback.

Tests used synthetic data and disposable keys. No live messages, persistent migrations, seeds, permissions or grants were applied. PostgreSQL and a deployed browser session were outside this verification.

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
- N/A 19 Delete / restore. Protected deliveries remain in history.
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

Owner sign-off recorded on 31 December 2026 for SQLite. All 22 applicable checkpoints are complete. Two are N/A for the reasons above. This review ends at table 192.
