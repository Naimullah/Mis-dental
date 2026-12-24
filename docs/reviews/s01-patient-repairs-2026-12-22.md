# S01 patient registration and medical history | 22 December 2026

The [inspection](s01-patient-module-inspection-2026-12-21.md) describes the earlier working tree. This report covers the nine follow-up actions in the owner's request. The owner authorized an isolated local S01 PostgreSQL cluster and staff-assisted codes sent through the recorded contact channel. These tests did not use existing patient databases or send external messages.

## Scope and decisions

1. **Medical conditions.** [Condition history](../../app/Services/Patients/PatientMedicalConditionService.php) retains original onset, prior and current resolution dates, actor, recording time and status on each change. When notes change the previous notes are retained encrypted. The patient profile shows the dates, status changes and a note-change indicator. Historical note text is excluded from that response. Reopening corrects the existing episode. A later episode requires an onset after the previous resolution. A subsequent episode prevents reopening an earlier episode over it. Only one active episode is allowed. Earlier overwritten values cannot be reconstructed.
2. **Allergies.** Ordered [review and edit events](../../app/Services/Patients/PatientAllergyService.php) distinguish edits in the same second. An edit preserves the review timestamp and the profile shows “Details need review” until reviewed again. A dated legacy review without event evidence also requires review. This avoids claiming that a historical review covers current details.
3. **Sensitivity.** The [109-column classification](s01-data-classification-2026-12-22.tsv) covers the original sheet. The handling decisions below apply to linked data and new fields too.
4. **Duplicates.** Authorized registrations check normalized first and last names within their registration branch. Matching names create pending review pairs. Reviewers can filter the patient list for pending candidates, open another pair by patient number, inspect both accessible profiles and record duplicate, distinct or inconclusive. The database prevents self-pairs, repeated open pairs in either order and overwriting a decision. A decision never merges or deletes records. The name comparison still scans branch records. Benchmark it at rollout volume.
5. **Addresses.** A new home, work or other address ends the previous active address of that type. Staff may end an address without replacement. Historical addresses remain visible. The selected area determines the country. The supplied mandatory locality, area and street requirements are unchanged.
6. **Identity documents.** [Registry writes](../../app/Services/Patients/PatientRegistry.php) encrypt numbers and apply a keyed lookup scoped to clinic and document type. Trimmed uppercase numbers are compared. The profile returns a mask with at most the last four characters. Staff inspect an original and re-enter its number to confirm it. This records the staff member and time. It does not check an issuing authority. Only a verified, unexpired document can be made primary. No expiry job, document replacement or deletion is included.
7. **Contact verification.** The service sends a six-digit code to the stored normalized phone, WhatsApp or email destination. Only the digest is stored. Validity is ten minutes, with a one-minute resend interval and five attempts per code. A new code replaces the old one. Success consumes the code. Changed contact values, removal and failed delivery invalidate pending codes. Verification concerns the channel only. It does not authenticate a patient or grant portal access.
8. **PostgreSQL.** The [S01 SQL](../../database/sql/s01) and [additive registry migration](../../database/migrations/patients/2026_12_21_170000_add_patient_history_and_registry.php) support the scoped patient workflows. PostgreSQL-specific migrations include patient branch grants and access events. S01 acceptance used actual scoped migrations with synthetic parent, permission and audit tables. This does not certify the other application modules or a full PostgreSQL deployment.
9. **Acceptance.** Results below are technical evidence. Owner acceptance remains open. Tables 086, 087 and 088 are outside this work.

## Sensitive data and access

| Classification | Sheet columns | Handling |
| --- | ---: | --- |
| Reference | 8 | Catalog and label data without patient links. Keep clinical review before activating labels. |
| Restricted link | 40 | Restrict clinic, patient and actor identifiers and timestamps to the authorized workflow. Treat linked metadata as patient information. |
| Demographic | 11 | Explicit profile projections. Keep personal details out of default model serialization. |
| Clinical | 17 | Restrict condition, blood group, allergy and medication details. Clinical text and severity values are excluded from new general audit changes. |
| Contact | 22 | Restrict names, destinations, normalized copies, relationship and address history. Avoid copying values to logs or audit details. |
| Identity | 8 | Restrict the entire record including encrypted numbers, lookup digests, verifier and verification date. Keep numbers out of profile payloads and audit changes. |
| Review | 3 | Restrict decision, time and notes to authorized reviewers with access to both patients. |

Patient history, clinical events and old note ciphertext inherit the associated clinical restrictions. OTP digests and validity counters are internal. No new role grants were made. Existing allergy access remains governed by its dedicated permission. Other registry data requires branch access, patient view and sensitive-data permission. Each new function additionally requires its explicit grant.

| Grant under `clinic.` | Purpose |
| --- | --- |
| `patient_duplicate_reviews.manage` | Read, open and decide visible pairs |
| `patient_addresses.view`, `patient_addresses.manage` | Read history, then add or end addresses |
| `patient_identity_documents.view`, `patient_identity_documents.manage` | View masked records, then record, verify and choose a primary |
| `patient_communication_methods.verify` | Send and confirm codes with patient update permission |

## Deployment prerequisites

- Rehearse the additive migration on a backup. Apply migrations and synchronize the permission catalog before enabling writes. Assign only approved branch roles. The working tree includes earlier uncommitted migrations and dependent code.
- Retain the Laravel application encryption key and provision a separate stable, high-entropy `PATIENT_DOCUMENT_LOOKUP_KEY` of at least 32 characters. Changing it requires a coordinated reindex of existing document digests. The feature fails closed without it.
- Configure `PATIENT_VERIFICATION_URL` and `PATIENT_VERIFICATION_TOKEN` through the deployment secret store. The trusted HTTPS endpoint accepts a bearer-authenticated JSON POST with `channel` (phone, whatsapp or email), `destination` and `code`. It must deliver through that channel and return 2xx only for accepted delivery. Suppress request-body logging. Test each real channel with approved recipients before rollout.
- The [original patient scope](patients-049-step2-approval-2026-12-07.md) deferred the patient calendar and numbering-system preferences. Exact condition onset and medication start dates remain required. Clinical catalog approval and native translation review remain separate owner decisions.

## Technical acceptance evidence

- Fresh SQLite migration matched 11 of 11 sheet tables, 107 of 109 named fields and all supplied nullability requirements for matched fields. The two optional preferences account for the difference. Foreign-key check returned zero errors.
- Combined test selection passed **193 PHP tests and 5,002 assertions** with no skips. This included [registry acceptance](../../tests/Feature/PatientRegistryTest.php), patient access and numbering, permissions, clinical features and [one PostgreSQL integration test](../../tests/Feature/PatientRegistryPostgresTest.php). The test exercised 16 migrations and 30 assertions on temporary PostgreSQL 16.16. It rolled back its own schema. The loopback server was stopped and its temporary directory removed.
- The simulated audit failure initially produced a validation response. Error handling was narrowed to registry constraint conflicts. The final test confirms a failed audit leaves the previous address current and inserts no replacement.
- Eight frontend suites passed **33 tests**, including [the registry component tests](../../tests/frontend/patient-registry.test.tsx). TypeScript no-emit passed. Headless Edge checked 390 and 1280 pixel widths in English, Dari and Pashto with the real components, CSS and translations, a simulated Inertia transport and blocked network. Checks covered direction, horizontal overflow, previous resolution, saving an address and submitting and clearing a code.
- Delivery was simulated using Laravel HTTP fakes. No live provider, production data migration, deployment, full application PostgreSQL replay or owner acceptance was performed.
