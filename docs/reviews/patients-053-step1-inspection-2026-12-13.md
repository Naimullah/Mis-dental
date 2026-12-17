# Table 053 patient_contacts — Step 1 inspection and Step 2 proposal (13 December 2026)

**Status:** Step 1 complete. **Step 2 approved:** owner reply "Approve as recommended" (13 December 2026), covering the columns and rules 1–14 below with the recommended options (E.164 with `+` only; existing patient permissions).

## Findings (Step 1)

- **New app:** no migration, model, route, service, page or test for `patient_contacts`. The only mention is the 052 approval note that left it for this table. Nothing is partly built.
- **Dependencies:** Clinics has owner sign-off (P05.01, 5 December 2026). Patients (049) has final owner acceptance on SQLite (7 December 2026). Both are met.
- **Closest precedent:** Table 052 `patient_communication_methods` (SQLite-only raw-SQL migration with guard triggers, service, signed audit, panel on the patient profile). 052 itself still has checkpoints 23 and 24 open; it is not a dependency of 053.
- **Legacy `D:\dental\dentalMIS`** (`2026_10_13_120859_create_patient_registration_tables.php`, `PatientContactMutationService`):

| Legacy column           | Legacy definition                                 | Sheet column                       | Difference                                                                 |
| ----------------------- | ------------------------------------------------- | ---------------------------------- | -------------------------------------------------------------------------- |
| id                      | bigint PK                                         | id                                 | same                                                                       |
| clinic_id, patient_id   | composite FK to patients (clinic_id, id)          | same                               | same tenant FK                                                             |
| contact_type            | VARCHAR(20), `personal`/`emergency`/`guardian`    | contact_type 40                    | `personal` now belongs to 052; `emergency` becomes the `is_emergency` flag |
| contact_name            | VARCHAR(150), nullable                            | VARCHAR(180), required             | longer, now required                                                       |
| relationship_to_patient | VARCHAR(50), nullable, free text                  | relationship VARCHAR(40), required | renamed, now required                                                      |
| phone                   | VARCHAR(40), nullable, free text                  | phone_e164 VARCHAR(16)             | normalised international format                                            |
| email                   | VARCHAR(254), nullable                            | email VARCHAR(254)                 | same                                                                       |
| address                 | TEXT, nullable                                    | —                                  | **not on the sheet; dropped**                                              |
| is_primary              | boolean, one primary per patient (others demoted) | is_primary                         | same rule                                                                  |
| —                       | —                                                 | is_emergency                       | new                                                                        |
| timestamps              | yes                                               | —                                  | added (see 1)                                                              |
| —                       | hard delete                                       | —                                  | soft delete per lifecycle (see 1)                                          |

Legacy also audits field names only (never values), runs each change in a transaction and limits access to authorised branches. Those carry over.

## Proposal for approval (Step 2)

### Columns

The 10 sheet columns as proposed, plus `created_at`, `updated_at` and `deleted_at` (the sheet's lifecycle requires soft delete):

| Column       | Definition                                                                          |
| ------------ | ----------------------------------------------------------------------------------- |
| id           | INTEGER PK autoincrement (BIGINT identity on SQLite)                                |
| clinic_id    | required, FK clinics.id, restrict                                                   |
| patient_id   | required; composite FK (clinic_id, patient_id) → patients (clinic_id, id), restrict |
| contact_name | VARCHAR(180), required, not blank                                                   |
| relationship | VARCHAR(40), required, code from list in rule 2                                     |
| contact_type | VARCHAR(40), required, code from list in rule 1                                     |
| phone_e164   | VARCHAR(16), optional, `+` and 8–15 digits                                          |
| email        | VARCHAR(254), optional, lower case                                                  |
| is_emergency | BOOLEAN, required, default false                                                    |
| is_primary   | BOOLEAN, required, default false                                                    |

Indexes: `(clinic_id, patient_id)`; partial unique `(clinic_id, patient_id) WHERE is_primary = 1 AND deleted_at IS NULL`.

### Rules

1. **contact_type** (CHECK): `relative`, `guardian`, `caregiver`, `other`. Legacy `personal` is dropped (the patient's own numbers live in 052); legacy `emergency` maps to `is_emergency`.
2. **relationship** (CHECK, so it can be shown in Dari and Pashto): `parent`, `spouse`, `child`, `sibling`, `grandparent`, `grandchild`, `other_relative`, `legal_guardian`, `friend`, `other`.
3. **At least one of phone or email** is required. A contact with no way to reach them is rejected.
4. **Phone** is stored in E.164: input may use Eastern Arabic or ASCII digits, spaces, dashes and brackets, and must start with `+` and a country code. Local numbers such as `0700 123 456` are rejected with a message asking for `+93…`. _(Alternative: convert a leading `0` using the clinic's country code. Not recommended until the clinic country dial code is a signed-off field.)_
5. **Email** trimmed and lower-cased, validated the same way as 052.
6. **One live primary contact per patient**: choosing a new primary demotes the previous one in the same transaction, and both changes are audited (legacy behaviour). Any number of contacts may be emergency contacts.
7. **No duplicate live contact** with the same name (normalised) and the same phone or email for one patient.
8. **Soft delete and restore.** A removed primary loses primary status. Restore is refused if it would create a duplicate (rule 7).
9. **Read-only for `deceased` and `merged` patients**, enforced by trigger as in 052.
10. **Permissions:** reuse the existing patient permissions, as approved for 052. Viewing needs the sensitive-patient-data permission; create, update, remove and restore need patient update; authorised branches only; default deny. _(Alternative: new `view/manage patient contacts` permissions. Only needed if some staff should see contacts but not other sensitive data.)_
11. **Sensitive data:** contact name, phone and email never go to logs or audit details. Audit records the action, contact id, type and changed field names. Every query is limited to the signed-in clinic and authorised branch.
12. **Screen:** a "Contacts" panel on the patient profile, next to the 052 panel. List with search (name, phone, email), filters (type, emergency, removed), sorting (name, date added), 10 per page; add and edit form; English, Dari and Pashto; RTL; validation, empty, loading and access-denied states. No exports.
13. **Database:** SQLite-only migration like 052; PostgreSQL deferred, not waived. Factory for tests only; **no seeder** (no real or sample patient data in the database).
14. **Legacy data:** no import of legacy `patient_contacts` rows; the `address` column is not carried over.

## Not covered

Applying the migration to the development database, any seeder, PostgreSQL, deployment, legacy data import, table 054.

## Step 3 — schema, model and factory (13 December 2026)

**Added:** migration `2026_12_13_000000_create_patient_contacts_table` (SQLite only), enums `PatientContactType` and `PatientContactRelationship`, model `PatientContact` (soft deletes; name, phone and email hidden by default), `PatientContactFactory` (synthetic values only), `PatientContactSchemaTest`. No seeder. No existing file changed.

**Enforced in the database:** restrictive FKs including the `(clinic_id, patient_id)` tenant key; CHECKs for type, relationship, name, E.164 phone (`+`, 8–15 digits, no leading 0), lower-case email, boolean flags, at least one of phone or email, and no removed primary; one live primary per patient (unique index and triggers); no live duplicate (same trimmed, case-folded name plus same phone or email); owner columns immutable; no hard delete; read-only for `deceased` and `merged` patients.

**Verification (in-memory SQLite):** `PatientContactSchemaTest` 7 tests, 104 assertions passed. Full backend suite 1088 tests, 17,250 assertions passed. Pint passed on the new files. PHPStan reports no errors in the new files; the project-wide run reports 813 errors elsewhere, none from this work, and needs `--memory-limit=2G` (default 128M crashes).

**Notes:** the trigger compares names with SQLite `lower()`, which folds ASCII only. Full Unicode folding (Dari, Pashto) belongs to the service (Step 7). The migration is NOT applied to the development database.

**Checkpoints:** 03 Migration, 04 Model and 05 DB integrity verified on SQLite, pending owner acceptance. Next: 06 Validation, 07 Service, 08 Authorization, 09 Audit. Stop point: awaiting acceptance before building them.

## Steps 06–09 — validation, service, authorization and audit (13 December 2026)

Owner reply: **"Accept, build service"** (accepts checkpoints 03–05).

**Added:** `PatientContactValue` (single definition of name, phone and email normalisation), `PatientContactRequest`, `PatientContactService`, `PatientContactServiceTest`. No existing file changed. No route, controller or screen yet.

**Behaviour:** create, update, remove and restore inside one transaction with the signed audit record, so a failed audit rolls the change back. Phone numbers must be international (`+` and country code; Eastern Arabic digits accepted); local numbers are refused. Names are compared with full Unicode case folding (the database trigger only folds ASCII). Choosing a new primary demotes the old one with its own audit record. A removed contact gives up primary status. Restoring is refused if it would duplicate a live contact. A partial update cannot leave a contact without a phone or email. Closed (`deceased`, `merged`) patients are read-only. Viewing needs the sensitive-patient-data permission; changes need patient update; both in the patient's branch. The service re-checks authorisation and does not trust the form request. Audit records carry the action, contact id, patient id, type, operating branch and changed field names only; a test confirms no name, number or email appears in them.

**Verification (in-memory SQLite):** `PatientContactServiceTest` 6 tests, 135 assertions passed. Full backend suite 1094 tests, 17,385 assertions passed. Pint passed. PHPStan passed with no errors on the new files (project-wide run still needs `--memory-limit=2G`). No browser run: no screen yet.

**Checkpoints:** 06 Validation, 07 Service, 08 Authorization, 09 Audit verified on SQLite, pending owner acceptance. Next: 10 HTTP, 11–15 listing, search, sort, filter, pagination, 16–19 React screen, 20 localization. Not applicable: 21 Exports. Migration still NOT applied to the development database.

## Steps 10–20 — HTTP, listing and React screen (13 December 2026)

Owner reply: **"Accept, build screen"** (accepts checkpoints 06–09).

**Added:** `PatientContactController`, `PatientContactList`, four routes under `patients/{patient}/contacts` (`clinic.patients.patient-contacts.*`), `resources/js/components/patients/patient-contacts.tsx`, `PatientContactHttpTest`, `patient-contacts.test.tsx`. **Changed:** `routes/patients.php`, `PatientController` (the profile page passes the contacts list to sensitive-data readers), `patients/show.tsx`, `PatientContactValue` (search helper), `lang/fa-AF.json`, `lang/ps-AF.json` (26 new keys each).

**Behaviour:** a "Contacts and emergency contacts" panel under the 052 panel on the patient profile. Add, edit, remove and restore; search on name, phone and email; filter by type, emergency only and removed; sort by name or date added; the primary contact always leads; 10 per page. Search runs over the patient's authorised rows in PHP so Unicode case folding works for Dari and Pashto and `%` and `_` are literal. Each change commits together with its access journal event (`patient_demographics_updated`) and signed audit record. No exports. Query parameters use the `pc_` prefix so they do not clash with the 052 panel.

**Found and fixed during testing:** a search term containing letters and digits (for example `Person_01`) was being treated as a phone fragment and returned every contact with `01` in the number. Phone matching now applies only to number-like terms; regression test added.

**Verification (in-memory SQLite):** full backend suite 1098 tests, 17,600 assertions passed. Frontend suite 211 tests in 60 files passed. TypeScript, Pint, `vp check` (lint and format) passed; PHPStan passed on the new files. **Browser** (disposable scratch SQLite with synthetic data, built frontend): add with a validation error then a valid Eastern Arabic number (stored as `+93700123456`); primary and emergency flags; edit (email lower-cased); remove (loses primary); show removed; restore; English; Dari right-to-left on desktop; Pashto right-to-left at 375 px with no horizontal overflow; no console errors from the current build. Not exercised in the browser: pagination, sorting, access-denied screens and duplicate refusal (covered by automated tests).

**Notes:**

- Submitting the 052 panel's search resets this panel's filters and the reverse (each form replaces the address query), the same as any two panels on one page.
- New Dari and Pashto wording needs native review. Reused existing keys include "Primary contact" and "Add contact".
- Existing wording to review (not changed): the Dari "Primary" key is translated "شیری".
- The migration is still NOT applied to the development database, so the profile page of the development instance will fail for sensitive-data readers until it is migrated.

**Checkpoints:** 10–18, 20 and 22 verified on SQLite, pending owner acceptance; 19 verified (soft delete and restore); 21 not applicable (no export). Remaining: 23 Acceptance tests, 24 Close.

## Step 23 — acceptance tests (14 December 2026)

Owner reply: **"Accept, run acceptance"** (accepts checkpoints 10–20 and 22).

**Method:** authenticated browser run against a disposable scratch SQLite file with synthetic data, served by PHP's built-in server so the scratch database setting was inherited. Before logging in, the scratch sessions and the real database's session and audit counts were compared; the real database (8 sessions, 215 audit rows, no `patient_contacts` table) was unchanged afterwards. Four synthetic accounts in two clinics: full access, reader (view and sensitive data only), registry-only (patient update without sensitive data) and another clinic's staff. Built frontend, English and no emulation unless stated.

| Scenario                                                     | Result                                                                                                                                      |
| ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------- |
| Add with a local-format phone                                | Refused with a message beside the phone field, form kept open                                                                               |
| Add with Eastern Arabic digits, emergency and primary        | Saved as `+93700123456`, flags shown                                                                                                        |
| Edit (add email)                                             | Saved, email lower-cased                                                                                                                    |
| Remove, show removed, restore                                | Removed contact leaves the list and loses primary; only Restore is offered when showing removed; restore returns it as a normal contact     |
| Pagination (13 contacts)                                     | Page 1 shows 10 with Next only; page 2 shows 3 with Previous only                                                                           |
| Sort descending                                              | Order reverses; control keeps its value after the reload                                                                                    |
| Search by phone (`+93700200005`)                             | Exactly one contact                                                                                                                         |
| Duplicate (same name in other case and spacing, same number) | Refused: "This patient already has that contact."                                                                                           |
| Reader                                                       | Panel and list visible; no Add, Edit or Remove; direct POST refused (403)                                                                   |
| Registry-only                                                | No contacts panel and no contact data in the page; direct POST refused (403)                                                                |
| Another clinic's staff                                       | View, create and delete against this clinic refused (403); a foreign patient under their own branch is 404; no contact data in the response |
| Dari, right-to-left (desktop)                                | Layout mirrored, numbers and emails left to right, no horizontal overflow                                                                   |
| Pashto, right-to-left at 375 px                              | No horizontal overflow, nothing outside the viewport                                                                                        |

Not exercised: loading state (instant on a local server), exports (not applicable).

**Checkpoint 23 Acceptance tests: verified on SQLite, pending owner acceptance.** Only **24 Close** remains. Not covered by acceptance: applying the migration to the development database, PostgreSQL (deferred, not waived), native review of the Dari and Pashto wording.

**Incident (13 December 2026):** an earlier scratch server started with `php artisan serve` used the real development database. Two failed test logins wrote two `auth.login` failure rows (no actor, 11:36:18 and 11:36:56 UTC) to its append-only audit log. Nothing else was written there. The rows were not removed.

## Step 24 — close (14 December 2026)

Owner reply: **"Accept, close 053"** (accepts checkpoint 23).

**Status: COMPLETE — OWNER ACCEPTED on SQLite.** Applicable checkpoints 22/22 verified and accepted; 21 (exports) not applicable.

| Measure                           | Result                            |
| --------------------------------- | --------------------------------- |
| Verified and accepted checkpoints | 01–20, 22, 23, 24                 |
| Not applicable                    | 21 Exports (approved scope: none) |
| Acceptance database               | Disposable SQLite                 |
| PostgreSQL                        | Deferred, not waived              |

**Final verification:** backend suite 1098 tests, 17,600 assertions; frontend suite 211 tests; TypeScript, Pint and lint clean; authenticated browser acceptance as recorded above.

**Not covered by this closure (each needs separate approval):** applying the migration to the development database (backup first), PostgreSQL, deployment, native review of the Dari and Pashto wording, committing the work, and the two failed-login audit rows recorded in the incident note. Nothing is committed.

**Stop point:** table 054 `medical_conditions` stays unopened until instructed.
