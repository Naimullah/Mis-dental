# 205 patient_reviews | SQLite acceptance and closure | 2 January 2027

R4.2 · U02 Patient consent and optional reviews · Working days 378–379

**Accepted and closed on in-memory SQLite on 2 January 2027.** The owner wrote “Approve 205 as recommended.”

## Findings before implementation

- No dedicated patient feedback migration, model, route, service, policy, form request, React page, factory, seed or test was found. The [existing review panel](../../resources/js/components/patients/patient-duplicate-reviews.tsx) and patient_reviews_pair_reviewer index belong to patient_duplicate_reviews. Keep those separate.
- No equivalent legacy table or fields were found in accessible source, routes, migrations, frontend, SQL or documentation under D:\dental\dentalMIS. Read-only schema searches covered database/database.sqlite, p03_dev.sqlite and four backups. No external database was inspected.
- Development SQLite contains all five dependencies and no patient_reviews table. Branches and patients have unique (clinic_id, id) keys. Consents also have (clinic_id, patient_id, id), allowing a same-patient FK without modifying the parent. No consent template code or type containing REVIEW was found.
- [VerifiedPatientPortalIdentity](../../app/Services/Patients/VerifiedPatientPortalIdentity.php) checks a verified, expiring, revocable account binding for one clinic and patient. Its grant list covers consents only and has no branch grants. [PatientConsentPolicy](../../app/Policies/Patients/PatientConsentPolicy.php) and [PatientConsentService](../../app/Services/Patients/PatientConsentService.php) provide reusable access and evidence patterns. A given consent alone does not establish a review purpose.

## Dependency acceptance

SQLite evidence exists for [clinics](../../P05-module-review.md#L345) on 5 December 2026, [clinic_branches](Dental-MIS-v5.1-CRUD-inspection.md#L1095) and [locales](currencies-locales-sqlite-acceptance-2026-12-07.md) on 7 December, [patients](Dental-MIS-v5.1-CRUD-inspection.md#L1569) with 22/22 accepted on disposable SQLite, and [patient_consents](patient-consents-061-2026-12-16.md) closed on 16 December. This review covers SQLite only.

## Approved additive schema

| Field | Definition |
|---|---|
| id | Required BIGINT identity PK, SQLite integer identity |
| clinic_id | Required BIGINT FK clinics.id |
| branch_id | Required BIGINT FK clinic_branches.id in the clinic |
| patient_id | Required BIGINT FK patients.id in the clinic |
| rating | Required BIGINT with integer CHECK from 1 through 5 |
| review_text | Required TEXT, encrypted at rest, nonblank plain text up to 4,000 characters before encryption |
| consent_id | Required BIGINT FK patient_consents.id in the same clinic and for the same patient |
| moderation_status | Required VARCHAR(40), default pending, PHP enum and database CHECK |
| published_at | Nullable TIMESTAMPTZ in UTC, present only for published reviews |
| created_at | Required TIMESTAMPTZ in UTC, server assigned |
| authored_locale_code | Include optional VARCHAR(20) FK locales.code for the original language, no automatic translation |
| deleted_at | Add nullable TIMESTAMPTZ in UTC for authorized soft deletion |

Use restrictive composite FKs for (clinic_id, branch_id), (clinic_id, patient_id) and (clinic_id, patient_id, consent_id). Index clinic, branch, patient, consent and authored locale. Add a forward migration, model, factory and synthetic test seed. Do not populate live reviews or consent evidence.

## Approved access and lifecycle

1. Allow only the verified patient acting for themselves. Require active clinic and branch, an explicit trusted branch allowlist on the portal binding and dedicated view, create and update grants. Default deny missing or expired grants. Derive and verify scope server-side for every lookup. Keep existing consent access unchanged.
2. Require a given, verifiable consent for the exact patient and an explicitly approved review template version. Deny submissions until an eligible version is configured. Never infer consent from treatment or general terms.
3. New and edited reviews are pending. A separately authorized clinic moderator may reject or publish pending text after checking the exact revision for identifiers and clinical details. A moderator may withdraw published reviews back to pending. Patients cannot supply moderation decisions or timestamps. Editing rejected or published content resets it to pending and clears publication. Recheck consent at publication and every public read. Withdrawal or voiding immediately disqualifies content. No public website, public endpoint or external posting in 205.
4. Soft deletion hides the review and clears publication. Require separate delete and restore grants, retention checks, current scope and valid consent for restore. Restore only to pending. No hard delete.
5. Use form requests, transactional changes and signed metadata-only audits. Keep review text out of logs, session flash, URLs, lists, exports and audit payloads. Return plaintext only to authorized detail views. Search by non-sensitive metadata with status, rating, date and language filters, sorting and pagination.
6. Extend the React portal with English, Dari and Pashto including RTL, validation, busy, empty and denied states. Test authorized writes, audits and rollback, clinic, patient and branch isolation, consent purpose and withdrawal, moderation, redaction and restoration. Review the diff and seek owner acceptance before closing. Stop before 206.

## Implementation evidence

- The [migration](../../database/migrations/patients/2027_01_02_000700_create_patient_reviews.php) uses the existing unique consent key from the treatment plan migration. It enforces rating, immutable scope, lifecycle and restrictive foreign keys. A [factory](../../database/factories/Patients/PatientReviewFactory.php) and [demo seeder](../../database/seeders/Patients/DemoPatientReviewSeeder.php) support synthetic tests. The seeder requires a disposable in-memory database.
- The [policy](../../app/Policies/Patients/PatientReviewPolicy.php) checks clinic, active branch and portal identity or moderator membership. The [service](../../app/Services/Patients/PatientReviewService.php) verifies consent wording and revision before moderation, rejects self-moderation, resets edits to pending and records signed metadata-only audits. Consent withdrawal and voiding remove dependent publications in the consent transaction. A privacy confirmation is a human review step. There is no automated detection of identifying or medical content.
- The [React page](../../resources/js/pages/portal/patient-reviews/index.tsx) opens from My consents or the branch patient list. Search uses the review number. Authorized detail requests retrieve text separately with private, no-store responses. Publication records a moderation decision only. No public reader or website was added.
- [Backend tests](../../tests/Feature/PatientReviewTest.php) and the consent, patient registry and permission regression suites passed 69 tests with 1,329 assertions on in-memory SQLite. Coverage includes scoped reads and writes, encrypted storage, audit rollback, branch denial, cross-patient consent links, changed wording, stale revisions, moderation, retention and restoration after revocation.
- Two frontend suites passed 7 tests. Headless Chrome with simulated server responses passed at 360 and 1280 pixels in English, Dari and Pashto, covering layout, RTL, creation, validation, moderation, access denial, empty results and pagination. TypeScript, Oxlint and targeted PHPStan passed.
- The scoped diff and PHP syntax checks passed. No persistent migration, configuration, real portal grants or public content changes were made. PostgreSQL was outside this verification.

## Activation requirements

- Configure [patient-reviews.php](../../config/patient-reviews.php) with a list of explicitly approved review consent template version IDs per clinic under `versions`. The default empty list blocks submission and publication. Only effective versions with verified wording and current self-signed consent qualify. Set `retention_holds` to the clinic IDs where removal and restoration must be blocked.
- Use the existing trusted directory with integer `review_branch_ids` and explicit `portal.patient_reviews.view` plus applicable create, update, delete and restore permissions on the verified self entry. The existing consent screen uses its own grants. The moderator requires an active clinic branch membership with `clinic.patient_reviews.moderate`. Sync the catalog as part of deployment. No grants were assigned by default.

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

On 2 January 2027, the owner wrote “Accept and close 205 on SQLite.” All 23 applicable checkpoints are closed. Checkpoint 21 is N/A because no export was requested.
