# 055 medical_condition_translations | R1.4 S01 | 16 December 2026

## Step 1 inspection (read-only, nothing changed)

- **New app:** no migration, model, factory, seeder, route, controller, request, service, policy, React screen, language entry, permission code or test exists for `medical_condition_translations`. The only references are a dependency guard in [MedicalConditionCatalog](../../app/Services/MedicalConditions/MedicalConditionCatalog.php#L61), which checks the table if it exists before archiving a condition, and a simulated table in [MedicalConditionAccessTest](../../tests/Feature/MedicalConditionAccessTest.php#L127).
- **Legacy source:** `D:\dental\dentalMIS\database\migrations\2026_10_13_115528_create_medical_conditions_and_translations_tables.php`. Fields: `id` (identity PK), `medical_condition_id` (FK to `medical_conditions`, restrict on delete), `locale` (VARCHAR 10), `name` (VARCHAR 160), `description` (TEXT, nullable), `created_at`, `updated_at` (nullable). Unique on (`medical_condition_id`, `locale`); index on (`locale`, `name`). The legacy [seeder](D:/dental/dentalMIS/database/seeders/MedicalConditionSeeder.php) holds English, Dari and Pashto labels for DIABETES, HYPERTENSION, ASTHMA and HEART_DISEASE, and a legacy test checks the table.
- **Dependency sign-off:**
  - `locales`: signed off. The table exists with 3 active rows (en, fa-AF, ps-AF).
  - `medical_conditions` (054): signed off. The owner closed Table 054 on 16 December 2026 with "Approve Step 7 and close Table 054". Its migration is still Pending on the development database, so the parent table does not exist there until migrated.

## Differences from the table sheet

| Item | Legacy | Sheet for 055 |
|---|---|---|
| Key | `id` + unique (condition, locale) | Composite PK (`condition_id`, `locale_code`) |
| Condition column | `medical_condition_id` | `condition_id` |
| Locale column | `locale` VARCHAR(10), no FK | `locale_code` VARCHAR(20), FK `locales.code` |
| Name column | `name` | `display_name` |
| Timestamps | `created_at`, `updated_at` | none listed |
| Lifecycle | none | MUTABLE, proposed `deleted_at` |

## Proposed additive changes (for owner decision)

1. Follow the sheet's columns and composite primary key. Add `deleted_at` for soft delete, restorable only when no live row conflicts.
2. Use the project's translation-table pattern: restrictive FKs, a database check that `display_name` is trimmed and 1–160 characters, a trigger that blocks moving a row to another condition or language, and no hard delete.
3. Permissions default to deny. Proposed new codes: `platform.medical_condition_translations.view`, `.create` and `.update`, with the parent's platform view permission also required. No role grants are made.
4. Service with a transaction and a signed audit record for each change. Names and descriptions are not written to the audit details.
5. The screen is a field set inside the parent condition form, in English, Dari and Pashto, with validation, empty, loading and access-denied states, checked in right-to-left layout. Missing translations fall back to the default language.
6. Clinical wording: no real translations are published. The legacy Dari and Pashto labels may only be staged inactive until a clinical reviewer approves exact pairs, as for 054.

## Step 2 owner approval recorded on 16 December 2026

The owner replied **"approve"** to the proposed additive changes above after 054 was closed.

## Step 3 evidence | 16 December 2026

- [Migration](../../database/migrations/2026_12_16_000100_create_medical_condition_translations_table.php): `WITHOUT ROWID` table with composite key (`condition_id`, `locale_code`), restrictive foreign keys to `medical_conditions` and `locales`, checks on `display_name` (trimmed, 1–160, no NUL) and `description` (1–5000 when present), `deleted_at`, a locale index, and triggers blocking identity change, hard delete and replace. The down step refuses a populated table.
- [Model](../../app/Models/MedicalConditions/MedicalConditionTranslation.php) uses SoftDeletes with the composite key and a parent relation. The [factory](../../database/factories/MedicalConditions/MedicalConditionTranslationFactory.php) creates synthetic English rows.
- The opt-in [seeder](../../database/seeders/MedicalConditions/MedicalConditionTranslationSeeder.php) stages the legacy English, Dari and Pashto labels only for conditions that are still inactive. It preserves existing rows, records a signed console audit per insert without label text, and rolls back the batch if audit storage fails. Nothing is published and the development database is unchanged.
- [Schema tests](../../tests/Feature/MedicalConditionTranslationSchemaTest.php) passed on isolated in-memory SQLite, 6 tests and 81 assertions: migration replay, composite key, invalid values, unknown locale or condition, duplicates and replace, identity retention, soft delete and restore, seeding rules and failed-audit rollback. Pint passed.
- Remaining work starts with Step 4 (permissions, request, service, audit). The migration is Pending on the development database.

## Step 3 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 3"** to "Accept 055 Step 3 and proceed to Step 4?", accepting checkpoints 03 to 05.

## Step 4 evidence | 16 December 2026

- **Permissions (default deny):** `platform.medical_condition_translations.view` (low), `.create` and `.update` (high), added to the permission catalog. No role grants were made; the catalog needs a sync before use. Every ability also requires the parent `platform.medical_conditions.view`. See the [policy](../../app/Policies/MedicalConditions/MedicalConditionTranslationPolicy.php).
- **Routes:** [GET and PUT](../../routes/medical-conditions.php) under /platform/master-data/medical-conditions/{condition}/translations. GET lists live labels as JSON; PUT /{locale} creates or updates the one row for that condition and language. There is no delete route because the approved scope is view, create and update only.
- **Validation:** the [request](../../app/Http/Requests/MedicalConditions/MedicalConditionTranslationRequest.php) trims and normalizes text, requires `display_name` (max 160), allows optional `description` (max 5000), rejects control and NUL characters, and rejects body-supplied keys. The language must exist and be active.
- **Service:** [MedicalConditionTranslations](../../app/Services/MedicalConditions/MedicalConditionTranslations.php) runs in one locked transaction, requires create or update depending on whether the row exists, skips unchanged saves, and refuses changes while the parent condition is active (clinical wording changes only after withdrawal). Each change writes a signed audit event with the parent id and no label text. `label()` returns the requested language, then the default language, then the condition's own name.
- **Tests:** [access tests](../../tests/Feature/MedicalConditionTranslationAccessTest.php) 6 tests covering default deny, parent view requirement, create-only versus update-only, audit without text, validation, inactive language, active-parent refusal, fallback and failed-audit rollback. All medical condition tests passed 25 tests with 388 assertions, and the full suite passed 1135 tests with 18192 assertions.
- **Not changed:** development database and role grants. The React screen, translations of UI text, browser checks and final acceptance remain pending for Steps 5 to 7.

## Step 5 evidence | 16 December 2026

- **Screen:** the Edit dialog on [the condition screen](../../resources/js/pages/medical-conditions/index.tsx) now includes a [Translations field set](../../resources/js/components/medical-conditions/translation-fields.tsx) with one block per active language (English, Dari, Pashto): display name and description. Each language saves on its own through the Step 4 route, then reloads. Dari and Pashto fields are right-to-left with the language set. The branch screen and the create dialog show no translation fields.
- **States:** loading, load failure with Try again, per-field validation, empty fields, access denied (no view permission), read-only without create or update permission (save hidden for that language), and locked with a reason while the condition is active.
- **Shared props:** [the controller](../../app/Http/Controllers/Platform/MedicalConditions/MedicalConditionController.php) passes `translationAbilities` and the active `locales`; both are empty or false on the branch screen.
- **Strings:** new English keys with Dari and Pashto entries in lang/fa-AF.json and lang/ps-AF.json. The Dari and Pashto wording is machine-drafted and needs a native reviewer.
- **Checks:** 5 new frontend tests, all 61 frontend files (218 tests) pass, tsc clean, build succeeds. Medical condition PHP tests passed 26 tests with 416 assertions.
- **Not done:** no browser check yet, so right-to-left layout is verified by attribute tests only, not visually. Search, sort and filter on translations, exports and final acceptance remain for later steps.

## Step 5 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 5"**. Checkpoints 16 React UI, 17 Create, 18 Update and 20 Localization are accepted. Checkpoints 11 to 15 (listing, search, sorting, filtering, pagination) and 19 Delete / restore have no screen or route for translations: the labels are fields inside the parent form and the approved scope is view, create and update. They are proposed N/A and wait for the owner to confirm.

## Step 6 evidence | 16 December 2026

- **Valid create and update succeed and are audited:** `test_create_update_are_audited_without_label_text_and_unchanged_saves_are_silent` (signed events, no label text, unchanged saves silent).
- **Duplicate language is rejected:** the database refuses a second row for the same condition and language, including INSERT OR REPLACE (`test_invalid_values_unknown_references_and_duplicates_are_rejected`). The service updates the one existing row instead of creating a second.
- **Missing translation falls back:** `test_label_falls_back_to_default_language_then_condition_name` (requested language, then English, then the condition name).
- **Also covered:** default deny, parent view requirement, create-only versus update-only grants, validation, inactive language, active-parent refusal, failed-audit rollback, seeding, and 5 screen tests.
- **Results:** translation PHP tests, medical condition PHP tests (26 tests, 416 assertions), full PHP suite (1135 tests before Step 5) and frontend suite (218 tests) pass.
- **Not done:** no browser check of right-to-left layout.

## Step 7 close recorded on 16 December 2026

The owner replied **"Approve and close"** to "Approve Step 7 and close Table 055?". Checkpoints 22 Automated tests, 23 Acceptance tests and 24 Close are accepted. Evidence: translation, medical condition, frontend and full PHP suites pass as recorded above. Caveat recorded with the acceptance: the right-to-left layout of the Dari and Pashto fields was checked by attribute tests only, with no visual browser check. The development database still needs the 054 and 055 migrations and a permission catalog sync, and no role has the new translation permissions. Table 056 patient_medical_conditions is unopened.

## N/A confirmation recorded on 16 December 2026

The owner replied **"Confirm N/A"**. Checkpoints 11 Listing, 12 Search, 13 Sorting, 14 Filtering and 15 Pagination are N/A because translations are fields inside the parent form with no list of their own. Checkpoint 19 Delete / restore is N/A because the approved scope is view, create and update only. Checkpoint 21 Exports is N/A because exports are outside the scope. Reasons are those stated in the Step 5 acceptance above.

## Step 4 owner acceptance recorded on 16 December 2026

The owner replied **"Accept Step 4"** to "Accept 055 Step 4 and proceed to Step 5?", accepting checkpoints 06 to 10.

## Acceptance tracker

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model

[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization

[x] 09 Audit | [x] 10 HTTP | [N/A] 11 Listing | [N/A] 12 Search

[N/A] 13 Sorting | [N/A] 14 Filtering | [N/A] 15 Pagination | [x] 16 React UI

[x] 17 Create | [x] 18 Update | [N/A] 19 Delete / restore | [x] 20 Localization

[N/A] 21 Exports | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close

Owner accepted 01 through 10, 16, 17, 18 and 20 on 16 December 2026. N/A confirmed by owner: 11 to 15, 19 and 21. Owner accepted 22, 23 and 24 and closed Table 055 on 16 December 2026 with "Approve and close". Table 056 remains unopened. Next table after this one: 056 patient_medical_conditions (not opened).
