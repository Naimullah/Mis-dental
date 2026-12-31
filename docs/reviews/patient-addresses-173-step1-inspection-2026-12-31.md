# 173 patient_addresses | Step 1 inspection | 31 December 2026

Sheet: R3.1, S01 Patient registry, history and identity, size M (2 days, working days 318-319). Needs: administrative_areas, clinics, countries, patients. Used later by no other table. Lifecycle **MUTABLE**. Next table: 174 patient_identity_documents.

Status: **Step 1 done. Table 173 is already partly built. Nothing was changed. Waiting for the owner's written approval.**

## Findings

### What already exists

The table was built on 21-22 December as part of the S01 patient work ([repair report](s01-patient-repairs-2026-12-22.md)). That report says owner acceptance was still open, and I found no later acceptance.

| Part | State |
|---|---|
| Migration | `database/migrations/patients/2026_12_21_170000_add_patient_history_and_registry.php` creates the 14 sheet columns. It has run on the development database (0 rows). |
| Database guards | No delete, no overwrite, no edit of an address (only ending it), one current address per type, area must match the country, archived areas refused and areas in use kept |
| Keys and indexes | Composite foreign keys `(clinic_id, patient_id)` and `(country_code, administrative_area_id)`; indexes `(clinic_id, patient_id, address_type)` for current rows and `(clinic_id, patient_id, valid_from)` |
| Service | `PatientRegistry` (shared with identity documents and duplicate reviews): transaction, clinic and branch limits, signed audit without address text |
| HTTP | `POST .../patients/{patient}/addresses` and `PATCH .../addresses/{record}/end`, validated inside `PatientRegistryController` |
| Permissions | `clinic.patient_addresses.view` and `.manage`, high sensitivity; also needs patient view and sensitive-data view. In the development database `clinic_admin` and `clinic_sub_admin` hold both. |
| Screen | "Address history" section on the patient profile: add, end, full history, empty, busy and error states, right to left. The strings checked have Dari and Pashto entries. |
| Tests | `PatientRegistryTest`: 11 pass (263 assertions, the whole file, not only addresses). `patient-registry.test.tsx`: 3 pass. Run today, in memory. The PostgreSQL test was not run. |

### What is missing or differs from the sheet

1. **Categories differ.** The sheet says Current / Permanent / Mailing, with present and current as one. The database check, validation and screen use `home`, `work`, `other`.
2. **No model, factory, seed data, policy or Form Request class.**
3. **Indexes.** None starts with `country_code` or `administrative_area_id`. `clinic_id` leads both existing indexes, and `patient_id` is covered together with it.
4. **Screen.** No search, pagination, sorting or filtering. The sidebar "Address history" entry opens the patient list, then the profile.
5. **`address_type` is marked sensitive** but is not in the `dontFlash` list in `bootstrap/app.php`. The other address text fields are.
6. **Audit action names** are `patient_address.address` and `patient_address.endaddress`, plus `patient_address.ended` when a new address replaces one.
7. **Tests.** No test creates an address for another clinic's patient through one's own branch, or writes a cross-clinic row straight to the database.

One limit to know: the country comes from the chosen area, and only areas in the seed data can be chosen (34 areas, the Afghan provinces). An address in a country without areas cannot be recorded.

### Legacy app (`D:\dental\dentalMIS`)

**There is no `patient_addresses` table**, model, route or page, in the migrations or in either SQLite file. The only patient address is one free-text field, `patient_contacts.address` (`TEXT`, optional), on the contact record:

| `patient_contacts` field | `id`, `clinic_id`, `patient_id`, `contact_type` (personal, emergency, guardian), `contact_name`, `relationship_to_patient`, `phone`, `email`, `address`, `is_primary`, `created_at`, `updated_at` |
|---|---|

The legacy `patients` table has no address field. The only legacy SQLite copy of `patient_contacts` (`p03_dev.sqlite`) is empty, so no rows were found to carry over. Any other database the legacy app may connect to was not checked.

The older v5 catalog (`D:\dental\Dental_MIS_v5_All_20_Modules_Tables_Columns_Relationships_CRUD.md`) lists the same 14 names with looser rules (area, city and street optional, dates instead of times). The v5.1 sheet is followed here.

### Dependencies

Development database opened read-only; its SHA-256 was the same before and after.

| Needed | In the database | Written sign-off |
|---|---|---|
| `administrative_areas` | yes (34 rows) | yes, table 090 closed 22 December (SQLite) |
| `clinics` | yes (2 rows) | yes, 5 December (`P05-module-review.md`) |
| `countries` | yes (249 rows) | SQLite acceptance recorded 23/23 (`Dental-MIS-v5.1-CRUD-countries.md`, under your conditional authorization); PostgreSQL open |
| `patients` | yes (6 rows) | yes, SQLite, table 049, 7 December |

No listed session is building table 173 (by titles and states).

## Proposed changes (additive unless marked)

1. **New migration** for the two missing indexes: `(country_code, administrative_area_id)` and `(administrative_area_id)`.
2. **New migration for the categories** (decision 2). This one is **not purely additive**: SQLite cannot change a CHECK, so the table is rebuilt with the same columns, keys, indexes and guards. It stops if the table holds any row.
3. **New files:** `PatientAddress` model, factory, local/testing demo seeder, `PatientAddressPolicy`, `PatientAddressRequest`, `PatientAddressService` (the address code moves out of `PatientRegistry`), controller, list page, PHP and page tests.
4. **Changed files:** `PatientRegistry`, `PatientRegistryController`, `routes/patients.php`, `PatientNavigation`, `patient-registry.tsx`, `bootstrap/app.php`, `DemoDataSeeder.php`, `lang/fa-AF.json`, `lang/ps-AF.json`, and the existing tests that use `home`.

`bootstrap/app.php` and both language files hold other sessions' uncommitted work, so edits are added to the current files, never restored from git. No existing migration is edited.

## The 14 columns to confirm

The existing table is compared with the sheet. All are [proposed] on the sheet.

| Column | Sheet | Built | Note |
|---|---|---|---|
| `id` | BIGINT identity, required, PK | integer autoincrement | same on SQLite |
| `clinic_id` | BIGINT required, FK `clinics.id` | same | |
| `patient_id` | BIGINT required, FK `patients.id` | same, composite with `clinic_id` | |
| `address_type` (sensitive) | VARCHAR(40) required | same; values `home`, `work`, `other` | decision 2 |
| `country_code` | CHAR(2) required, FK `countries.iso2` | same; taken from the area | |
| `administrative_area_id` | BIGINT required, FK `administrative_areas.id` | same, composite with `country_code` | |
| `city_or_locality` | VARCHAR(160) required | same | |
| `neighborhood` | VARCHAR(160) optional | same | |
| `street_address` (sensitive) | TEXT required | same, at most 1,000 characters | |
| `landmark` | VARCHAR(160) optional | same | |
| `postal_code` | VARCHAR(40) optional | same | |
| `valid_from` | TIMESTAMPTZ required | DATETIME, UTC, set by the server | decision 3 |
| `valid_to` | TIMESTAMPTZ optional | DATETIME, UTC, set when ended or replaced | |
| `created_at` | TIMESTAMPTZ required | DATETIME, UTC | |

## Decisions for the owner

1. **Keep and finish what exists.** Keep the table and its 14 columns as confirmed above; add only what is missing. *Recommended: yes.*
2. **Categories.** Change `home`, `work`, `other` to `current`, `permanent`, `mailing`, one current address of each, by rebuilding the empty table. *Recommended: yes.* Alternative: keep the three built values and record an exception to the sheet.
3. **Dates.** `valid_from` and `valid_to` stay set by the server when an address is saved or ended. Staff cannot backdate. *Recommended: yes.*
4. **No `deleted_at`, no delete or restore.** The sheet proposes soft delete. The built rule keeps every address: a wrong one is replaced or ended and **stays visible in history, also when it was entered on the wrong patient**. *Recommended: keep this rule (checkpoint 19 N/A).* Alternative: add "entered in error" (`deleted_at`), hidden from the normal list, with authorised restore.
5. **Update means a new version.** A change ends the old row and adds a new one; no field is edited in place. *Recommended: yes.*
6. **Permissions.** The sheet names view, create and update. Keep `.view` and `.manage` (create and update), so no role grants change; add the policy on top. *Recommended: yes.* Alternative: split `.manage` into `.create` and `.update`, which means reassigning role grants.
7. **Screen.** A new branch-level **Patient addresses** list (only patients the branch may see): search by patient number or city, filters (type, current or ended, area), sorting and paging. Street text is not searched. Add and end stay on the patient profile. The sidebar "Address history" opens the list. English, Dari, Pashto, right to left; validation, empty, loading and access-denied states. No export (checkpoint 21 N/A). *Recommended: yes.*
8. **Audit names.** `patient_address.created` and `patient_address.ended`, with ids only, never address type or text. *Recommended: yes.*
9. **Countries without areas.** Leave the area required, as the sheet says; more areas can be added through table 090. *Recommended: yes.*
10. **Seed, close.** A local/testing demo seeder adds one current address for demo patients that have none. SQLite only, PostgreSQL waived. The development database is not migrated until you ask, after a backup. *Recommended: yes.*

## Checkpoints today

Nothing is marked accepted; you mark these.

| State | Checkpoints |
|---|---|
| Evidence ready for you | 01 Inspect |
| Waiting for you | 02 Approve schema |
| Partly built | 03 Migration, 05 DB integrity, 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 16 React UI, 17 Create, 18 Update, 20 Localization, 22 Automated tests |
| Not built | 04 Model, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination, 23 Acceptance tests, 24 Close |
| Proposed N/A | 19 Delete/restore (decision 4), 21 Exports (decision 7) |

## Planned tests

Create and replace succeed and are audited; end; another clinic's patient, area mismatch and archived area rejected, in the service and the database; another clinic and branch cannot read or change rows; the three categories and one current per type; no delete or overwrite; list search, filters, sorting and paging; sensitive values absent from audit and flashed input; rollback when audit storage fails; page tests for states and right to left. In-memory SQLite only.

## Not done in this step

No code, migration, test file or database write. Only this note was added. Right to left was not checked in a browser today. Nothing committed.

## Reply

"Approve as recommended", or list changes by number. Nothing is built until you approve.

## Step 2 approval recorded on 31 December 2026

The owner replied **"Approve as recommended"**. All ten recommendations are approved as written. The development database stays unchanged until the owner asks, after a backup.

## Build and test evidence | 31 December 2026

**Built as approved**
- Migrations (`database/migrations/patients/`): `2026_12_31_210000_change_patient_address_categories.php` (rebuilds the empty table from its stored definition; refuses if any row exists) and `2026_12_31_210100_index_patient_address_areas.php`.
- New: `PatientAddress`, factory, `DemoPatientAddressSeeder`, `PatientAddressPolicy`, `PatientAddressService`, `PatientAddressRequest`, `PatientAddressController`, page `resources/js/pages/clinic/patient-addresses/index.tsx`, `tests/Feature/PatientAddressTest.php`, `tests/frontend/patient-addresses.test.tsx`.
- Changed: `PatientRegistry` and `PatientRegistryController` (address code moved out), `PatientNavigation`, `routes/patients.php`, `patient-registry.tsx` (new categories; an address that is not ended now reads "In use", so it is not confused with the Current category), `bootstrap/app.php` (`address_type` not flashed; access-denied page for the list), `DemoDataSeeder.php`, `lang/fa-AF.json`, `lang/ps-AF.json`, `PatientRegistryTest.php`, `PatientRegistryPostgresTest.php`.
- Save and end URLs are unchanged. The list is `clinics/{clinic}/branches/{branch}/patient-addresses`. No permission or role grant changed.

**Results**
- Full PHP suite: 2,336 tests, 2,330 passed, 6 skipped, 0 failed. `PatientAddressTest`: 9 pass.
- Frontend suite: 837 tests, 836 passed, 1 failed: `master-data-pages.test.tsx` (identity document types translations), the same failure recorded for tables 170, 171 and 172.
- `tsc --noEmit` clean; PHPStan clean on the new classes; Pint passed on the new PHP files. `DemoDataSeeder.php` fails Pint's import order, as the committed version already does.
- Copy of the development database: the two migrations ran, integrity ok, foreign key check empty, all guards and indexes present; copy deleted. The real database has the same SHA-256 before and after.

**Checkpoints:** evidence ready for your acceptance on 03-18, 20, 22 and 23; 19 and 21 N/A (decisions 4 and 7); 24 waits for your sign-off.

**Open**
1. The development database is not migrated; this needs a backup and your word. **Until then the profile form and the new list offer Current / Permanent / Mailing, and saving on the development database is refused** by the old CHECK.
2. The screen and right-to-left layout are not checked in a real browser; assets were not rebuilt.
3. The PostgreSQL test was updated but not run.
4. New Dari and Pashto strings are machine-drafted and need native review.
5. Opening the list does not write a patient access journal event, also for patients visible through a cross-branch grant. Opening a profile still does. The patient list behaves the same way.
6. Nothing is committed.

**Close:** waits for your sign-off. Table 174 has not been started.

## Development database migrated on 31 December 2026

The owner chose **"Back up and migrate"**.

- Backup: `database/backups/database-before-patient-address-migrations-20261231-082859.sqlite` (ignored by git); integrity ok, foreign key check empty, the same row count in all 208 tables.
- Ran only `2026_12_31_210000_change_patient_address_categories` and `2026_12_31_210100_index_patient_address_areas`.
- After: integrity ok, foreign key check empty, only the `migrations` table changed in row count (225 to 227); the new categories, all guards and the indexes are in place.
- Still pending, not part of this table: `2026_12_31_180000_create_appointment_holds_table`, `2026_12_31_200000_create_patient_refunds_table`.
- This closes open item 1 above. No demo addresses were seeded.

## Close recorded on 31 December 2026

The owner replied **"Sign off and close"** to the question "Do you sign off and close table 173?". **Table 173 `patient_addresses` is closed** on the evidence above, including checkpoints 01-18, 20, 22-24, with 19 and 21 N/A. The open items 2 to 6 above remain open. Table 174 has not been started.

## Commit | 31 December 2026

The owner asked to commit only the table 173 changes. This closes open item 6. In `bootstrap/app.php` and both language files, only the table 173 lines were committed.
