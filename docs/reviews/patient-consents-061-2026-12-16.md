# 061 patient_consents | U02 | 16 December 2026

## Inspection and approval

No prior patient consent migration, model, route, service, seeder or React page was found. The legacy source and six SQLite files under D:\dental\dentalMIS had no matching table. PostgreSQL refused the connection, so legacy fields remain unverified. No data was imported.

The [clinics](../../P05-module-review.md#L345), [patients](Dental-MIS-v5.1-CRUD-inspection.md#L1889) and [users](../../P03-module-review.md#L1187) records document SQLite acceptance. The [Table 060 review](consent-060-step1-inspection-2026-12-16.md) confirmed schema acceptance through checkpoint 05 at inspection. Final Table 060 closure was unconfirmed. The portal enablement flag does not identify a patient. No verified portal account-to-patient mapping was found.

The owner replied “approve continue” on 16 December 2026 to the proposal for ten core fields, three signer fields, protected history and a demo seeder. This authorizes proceeding on the accepted Table 060 schema. Portal access remains default-deny pending verified identity mapping.

## Step 3 evidence

- The [SQLite migration](../../database/migrations/2026_12_16_070000_create_patient_consents_table.php) creates the thirteen approved columns plus created_at and updated_at. UTC timestamps use second precision. Composite foreign keys enforce clinic ownership of both patient and template version. Indexes cover clinic and patient, clinic and version, and capturing user. The clinic and ID pair is unique for future references.
- Drafts can be edited, given or voided. Given rows can only be withdrawn or voided while preserving signer fields, lawful basis, evidence reference, time and version. Withdrawn and voided rows are terminal. Deletion, replacement and rollback of a populated table are blocked. The immutable version retains the wording reference, SHA-256 and locale.
- The [model](../../app/Models/Patients/PatientConsent.php) hides evidence keys from serialization, guards mass assignment and provides a clinic scope. The [factory](../../database/factories/Patients/PatientConsentFactory.php) accepts a patient, version and user via forCapture.
- The opt-in [seeder](../../database/seeders/Patients/DemoPatientConsentSeeder.php) runs only in local or testing mode. It requires DEMO-KABUL, Demo Patient One and Two, the active demo dentist membership and five English V1 placeholder versions with matching private files and hashes. The guardian treatment example uses ORTHODONTIC_TREATMENT. Two drafts, two given examples and one withdrawal are synthetic. No evidence or signatures are generated. Existing patient and version pairs are skipped. The batch and signed console audit entries commit together.
- The [schema tests](../../tests/Feature/PatientConsentSchemaTest.php) passed 8 tests and 107 assertions using in-memory SQLite and fake storage. Coverage includes migration replay, tenant references, immutable signed wording and locale, withdrawal and voiding, hidden evidence keys, seed repetition, production refusal and rollback on changed content or audit failure. Adding consent template schema, version schema and template access tests passed 32 tests and 602 assertions in total. Both runs exited 0. Focused Pint and PHPStan passed.
- No development migration, persistent seeding or portal grant was performed. The owner accepted checkpoints 03 through 05 on 16 December 2026 with “Approve Step 3 and proceed to Step 4.”

## Step 4 evidence | 16 December 2026

- The [portal routes](../../routes/patient-consents.php) provide history, wording, draft creation and editing, giving, withdrawal and voiding under /portal/clinics/{clinic}/patients/{patient}/consents. No delete, restore or evidence endpoint exists.
- The [policy](../../app/Policies/Patients/PatientConsentPolicy.php) checks active accounts and clinics, the portal setting, the patient within the clinic and explicit portal.patient_consents grants. View is required for every operation. Create, update and void have separate grants. Writes require an active patient. The [identity interface](../../app/Services/Patients/PatientPortalIdentity.php) has no live provider because verified account-to-patient and guardian mapping is unavailable. All live requests remain denied. Clinic roles and submitted IDs cannot substitute for this mapping. Only tests supply a provider.
- The [request](../../app/Http/Requests/Patients/PatientConsentRequest.php) and [service](../../app/Services/Patients/PatientConsentService.php) reject submitted identity, status, timestamp, basis and evidence overrides. Portal drafts use the consent basis. Only the original capturing account can edit or give a draft. The provider verifies relationship and guardian authority, including at signing. A signer name alone does not establish identity.
- Giving requires explicit acceptance and a confirmation bound to the reviewed draft and version. The service rechecks the active template, UTC effective period, canonical private path and SHA-256. It rejects the Table 060 demo placeholder. Historical wording still uses the original version after deactivation. A missing or altered file blocks retrieval. This workflow records consent and does not create a digital signature or evidence file.
- Each change has a signed clinic audit in the write transaction. Voiding requires a separate grant and a signed reason code, duplicate or entered_in_error. No free-text reason, signer name, wording or evidence key enters the audit. Consent queries omit the evidence column. Portal validation redirects omit old input.
- [Access tests](../../tests/Feature/PatientConsentAccessTest.php) and schema tests passed 16 tests with 236 assertions on isolated SQLite with fake storage. Tests include live default denial, simulated verified accounts, guardian revocation, cross-clinic and same-clinic patient isolation, stale review, altered wording, evidence privacy, signed void reasons and rollback. The expanded run including related template, permission catalog and administrator baseline tests passed 56 tests with 1,050 assertions. Both exited 0. Focused Pint and PHPStan passed.
- The owner accepted checkpoints 06 through 10 on 16 December 2026 with "Approve Step 4 and proceed to Step 5." No development data changes or permission grants. Step 5 can use test identities for browser checks. Live portal access still needs a verified provider and catalog sync.

## Step 5 evidence | 16 December 2026

- The [patient portal page](../../resources/js/pages/portal/patient-consents/index.tsx) uses /portal/clinics/{clinic}/patients/{patient}/consents with a separate [denied page](../../resources/js/pages/portal/forbidden.tsx). It provides code search, status filtering, newest or oldest order, pagination, a draft editor, wording review, explicit consent, withdrawal and reasoned voiding. It also shows loading, validation and empty states. No deletion or restoration is offered.
- The browser response limits choices to current versions of active templates in the authorized clinic. Historical wording loads separately on request. Its language and direction follow the preserved version. A missing confirmation prevents signing. No portal identity provider or live permissions were added.
- Focused consent tests passed 18 tests with 309 assertions. The expanded run passed 58 tests with 1,123 assertions. Focused PHPStan, Pint, React lint, portal TypeScript and tracked whitespace checks passed. Project-wide TypeScript exited 2 because resources/js/pages/clinic/patients/show.tsx imports a missing patient-medical-conditions component on lines 20 and 25. That separate clinic page was left unchanged.
- Temporary Edge fixtures checked the list, draft and review dialogs at 504 and 1170 CSS pixels in English, Dari and Pashto. English sample wording stayed left-to-right in RTL interfaces. A separate React and Laravel test-kernel run passed one test with seven assertions covering draft creation, explicit consent, withdrawal and historical review with three audit events. It supplied a synthetic verified identity and Inertia headers. Production login, full app navigation and browser voiding were outside the fixture.
- The owner accepted Step 5 on 16 December 2026 with “Approve Step 5 and proceed to Step 6.” Checkpoints 11–18 and 20 are accepted. Development data was unchanged.

## Step 6 evidence | 16 December 2026

- The [access tests](../../tests/Feature/PatientConsentAccessTest.php) verify signed audit entries for draft creation, editing, giving and withdrawal, plus a signed void reason and rollback on audit failure. The added two-clinic test verifies that a foreign version cannot be linked. Access to the foreign clinic returns 403. Wording, editing, withdrawal and voiding by foreign ID under the authorized clinic return 404. The other patient's record remains unchanged.
- The version rollover test signs V1, advances the test clock until V2 is effective and verifies the original V1 text, language, version ID and signing time. New drafts reject expired V1 and accept V2.
- The two patient consent files passed 20 tests with 346 assertions. The expanded run including related template, permission catalog and administrator baseline tests passed 60 tests with 1,160 assertions. Both runs exited 0. Focused Pint passed. Project-wide TypeScript still reports the two missing imports on the separate clinic patient page described in Step 5.
- A temporary Edge fixture with an isolated verified test identity, fake storage and the Laravel test kernel passed one test with eight assertions. It created and edited a draft, reviewed and gave consent, required a void reason, then voided and reopened the record. Four audit events and the duplicate reason were recorded. No further mutation controls were shown. This did not test production authentication. Live access remains denied without an identity provider.
- On 16 December 2026 the owner accepted Step 6, including checkpoints 22 and 23, and approved checkpoints 19 and 21 as N/A. Protected records retain history through withdrawal or voiding. Draft deletion was never approved. Exports are outside the requested scope. Development data was unchanged.

## Step 7 review | 16 December 2026

- Reviewed the Table 061 files and shared integration changes covering tenant keys, retention triggers, synthetic seed data, portal authorization, signing and version checks, audit, evidence handling, routes, translations and React controls. No blocking issue was found within the approved SQLite and simulated portal scope.
- The two patient consent files passed 20 tests with 346 assertions. The expanded run including related template, permission catalog and administrator baseline checks passed 60 tests with 1,160 assertions including the focused tests. Both runs exited 0.
- Focused PHP Pint, PHPStan, portal lint and tracked integration whitespace checks passed. Project-wide TypeScript exited 0. The earlier missing-component imports were absent from the separate clinic patient page at final review. No edits to that page were made in this review.
- Live portal access remains denied without a verified provider. Browser checks used simulated identities. The Table 060 tracker still lacks final sign-off. The approved dependency scope covers its accepted schema. No development migration, persistent seeding or portal grant was performed.

## Closed | 16 December 2026

The owner approved Step 7 and closed Table 061 with “Approve Step 7 and close Table 061.” Checkpoint 24 is complete.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search

[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [N/A] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close
