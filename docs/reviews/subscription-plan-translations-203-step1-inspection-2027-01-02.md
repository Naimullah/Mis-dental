# 203 subscription_plan_translations | Inspection and approval request | 2 January 2027

R4.1 · P04 SaaS plans, subscription events and payments · Working day 376

**Status:** Approved and implemented on 2 January 2027. **Accepted and closed on SQLite, 2 January 2027.** The findings below describe the state before that work.

## Findings

Table 203 is already built.

| Part | Where |
|---|---|
| Migration (retired-plan freeze, SQLite and PostgreSQL) | [2026_11_30_160000](../../database/migrations/subscriptions/2026_11_30_160000_create_subscription_plan_translations_table.php), plus `deleted_at` from [2026_12_08_000000](../../database/migrations/core/2026_12_08_000000_add_soft_delete_to_removable_records.php) |
| Service with transaction and audit | [SubscriptionPlanTranslations](../../app/Services/SubscriptionPlanTranslations.php) |
| HTTP, validation, permissions | [controller](../../app/Http/Controllers/Platform/Subscriptions/SubscriptionPlanTranslationController.php), `platform.subscription_plan_translations.view` and `.manage` |
| Screen (own page: list, form, search, filter, sort, pagination) | [translations page](../../resources/js/pages/platform/subscription-plans/translations.tsx) |
| Seed | [SubscriptionSeeder](../../database/seeders/Subscriptions/SubscriptionSeeder.php) |
| Tests | [PHP](../../tests/Feature/SubscriptionPlanTranslationTest.php), [frontend](../../tests/frontend/subscription-history.test.tsx) |

- Parents are met: `subscription_plans` is closed ([197 record](subscription-plans-197-step1-inspection-2026-12-31.md)); `locales` was accepted for SQLite ([note](currencies-locales-sqlite-acceptance-2026-12-07.md)).
- Tests: PHP `SubscriptionPlanTranslationTest` 2 of 2 (52 assertions); the frontend file 3 of 3.
- The page's 25 strings all exist in Dari and Pashto. Right-to-left layout was not checked in a browser.
- Development database, read only: 9 translations for 3 plans, both permissions present, `en`, `fa-AF` and `ps-AF` enabled.
- Missing: an Eloquent model, a factory and a loading state.
- **Translated names are not shown anywhere.** `displayName()`, which does the fallback, is called only by its test.
- Legacy: no matching table found in `D:\dental\dentalMIS` PHP, SQL, JavaScript or TypeScript files.
- The catalog file has no entry for this table.

## Task sheet and existing schema

| Column or rule | Task sheet | Existing | Recommendation |
|---|---|---|---|
| plan_id | BIGINT, required, PK, FK | same, restrict | Keep. |
| locale_code | VARCHAR(20), required, PK, FK | same | Keep. |
| display_name | VARCHAR(180), required | same, non-blank | Keep. |
| public_description | TEXT, optional | same, at most 4000 characters | Keep. |
| deleted_at | proposed | present; saving the language again restores the row | Keep. |
| fallback | to the default language | to the plan's own name | Keep the plan name: it is the required base value. |
| screen | fields inside the parent form | separate page linked from the plan list | Keep the separate page. |

## Decisions for approval

1. No migration. Keep the schema and the soft delete as they are.
2. Keep two permissions, view and manage (manage covers create, update and remove).
3. Keep the separate translations page and the plan-name fallback.
4. Add the missing model, factory and loading state, with tests.
5. Leave `displayName()` unused for now: no screen shows a plan name to clinics yet. Say if the subscription screens should show the translated name in the signed-in language.

Exports are N/A: none was asked for.

**Please reply `Approve 203`, or give changes.**

## Owner approval and implementation, 2 January 2027

The owner replied `Approve 203`. Translated names are still not shown on other screens (decision 5).

- Added [SubscriptionPlanTranslation](../../app/Models/Subscriptions/SubscriptionPlanTranslation.php) with its two-column key and soft delete, and its [factory](../../database/factories/Subscriptions/SubscriptionPlanTranslationFactory.php). The service is unchanged.
- Added a loading state for filtering and pagination on the translations page, with a [frontend test](../../tests/frontend/subscription-plan-translations.test.tsx).
- No migration, permission, route or data change.

Checks, on the working folder that also holds uncommitted 198 and 201 work:

- `SubscriptionPlanTranslationTest` 3 of 3; subscription and entitlement PHP tests 34 of 34; subscription frontend tests 15 of 15.
- TypeScript, Prettier, Pint and PHPStan pass on the changed files.
- Not done: browser check, right-to-left view, PostgreSQL, full suites.


## Acceptance and close, 2 January 2027

The owner wrote `Accept and close 203`. Rechecked first: `SubscriptionPlanTranslationTest` 3 of 3; the translations and history frontend files 4 of 4.

- N/A: exports; none was asked for.
- Carried forward: browser and right-to-left view not checked; PostgreSQL and the full suites not run; translated names are not shown on other screens. Committed afterwards on the owner's word.

Table 203 `subscription_plan_translations` is closed. Next: 204 `tutorial_step_translations`.
