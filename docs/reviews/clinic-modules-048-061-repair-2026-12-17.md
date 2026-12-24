# Clinic modules 048–061 | Repair record | 17 December 2026

This updates the [inspection](clinic-modules-048-061-2026-12-17.md). The owner requested repairs, preserving existing grants, extending dentist clinical access and backing up local SQLite before applying the scoped migration and reference data.

## Changes and evidence

1. Fixed the profile permission lookup and reused the authorized branch permissions for clinical controls. Fixed migration replay paths and bound the disposable owner in the contact seeder test. The initial 231-test selection passed after these repairs.
2. Restored the 056 migration with the original ledger name and SQLite schema, indexes and triggers. Existing installations retain the original table. The catalog guard now checks condition_id. The patient profile supports recording, updating, resolving, reopening and marking an entry as erroneous. These operations require branch access and sensitive-data permission. The service records changes in a transaction without copying clinical notes into audit details.
3. Added the three missing 056 permission definitions. The dentist matrix includes clinical catalog viewing, condition, allergy and medication management, and read access to consent templates and versions. Existing receptionist and sub-admin grants remain as requested.
4. Backed up SQLite with the SQLite backup API to `storage/app/private/backups/before-048-061-20261217-055145.sqlite`. The integrity check passed. Rehearsed the scoped changes on a temporary copy before applying them. The rehearsal database was removed. Compared the local database against the backup. Exactly one migration was added (patient_consents), nine grants were added, none removed, and branch roles were unchanged. All 14 tables exist. Integrity and foreign-key checks passed.
5. Seeded four inactive medical condition candidates, twelve translations, sixteen inactive demo consent templates across Kabul and Herat, and 48 synthetic versions with verified content hashes. No patient consents were generated. No portal grants were assigned to staff.
6. Frontend suites passed 44 tests across 10 files. The production frontend build passed. Headless Edge against a disposable SQLite database verified the profile and a condition write in English, Dari and Pashto, including RTL layout. Requests for a foreign patient returned 404 in each language.

7. Final scoped PHP run passed 256 tests and 6,248 assertions including the new condition workflow, consent identity, user seeding and administrator tests. One translation-screen check had failed on an earlier run and passed both in isolation and in the final suite. No cause was confirmed. The TypeScript check reported no diagnostics for the affected patient and consent components.

## Portal identity boundary

The optional `PATIENT_PORTAL_IDENTITY_FILE` points to an operator-maintained JSON array of independently verified bindings. Keep the file outside the web root and upload storage, accessible only to the trusted operator and application. The app only reads the file. Do not use a patient-entered identifier or a staff role as identity evidence.

Each entry requires integer user_id, clinic_id and patient_id, integer Unix seconds verified_at and expires_at, boolean revoked and guardian, a relationship string and a permissions array. Self-service uses self with guardian false. Guardians require the independently verified relationship. The provider accepts only the four portal.patient_consents permission codes. It rejects ambiguous, expired, missing and revoked bindings and requires a verified email. Permission and signing checks read current bindings. A live directory was not supplied or enabled. Portal settings and the consent policy still apply.

## Remaining owner decisions

- Clinical review and approval of labels precede activation. The medical catalog deliberately keeps unreviewed candidates inactive.
- Replace synthetic consent wording with approved versions before enabling real consent capture. No patient identity or legal authority can be inferred from these demo templates.
- Provide the verified directory through a trusted process for live portal use. The automated test uses a disposable binding.
- PostgreSQL and production deployment were outside the local SQLite authorization. Historical owner checkpoints, including the open 060 record, have not been marked accepted by this repair.
