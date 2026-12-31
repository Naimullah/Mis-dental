# 199 plan_entitlements | Inspection and approval request | 31 December 2026

R4.1 · P04 SaaS plans, subscription events and payments · Working day 369

**Status:** Accepted and closed on SQLite, 31 December 2026. The findings below describe the table before the approved work.

## Findings

Table 199 is already built.

| Part | Where |
|---|---|
| Migration (SQLite and PostgreSQL, guard triggers) | [2026_11_30_130000](../../database/migrations/subscriptions/2026_11_30_130000_create_plan_entitlements_table.php) |
| Model | [PlanEntitlement](../../app/Models/Subscriptions/PlanEntitlement.php) |
| Validation, service, list query | [request](../../app/Http/Requests/SavePlanEntitlementRequest.php), [service](../../app/Services/PlanEntitlements.php), [query](../../app/Services/PlanEntitlementQuery.php) |
| HTTP and permissions | [controller](../../app/Http/Controllers/Platform/Subscriptions/PlanEntitlementController.php), `platform.plan_entitlements.view` and `.manage` |
| Screen (list, form, search, filter, sort, pagination) | [entitlements page](../../resources/js/pages/platform/subscription-plans/entitlements/index.tsx) |
| Tests | [PHP](../../tests/Feature/PlanEntitlementTest.php), [frontend](../../tests/frontend/plan-entitlements.test.tsx) |

- Run on 31 December 2026 against the working folder, which also holds uncommitted 197/198 work: PHP 3 of 3 (46 assertions), frontend 2 of 2.
- The page's 25 literal strings all exist in Dari and Pashto. Right-to-left layout was not checked in a browser.
- Development database, read only: 3 plans, 0 entitlements, both permissions present.
- **No feature codes are approved.** [config/plan_features.php](../../config/plan_features.php) is empty, so the screen shows no form, every save is refused and nothing is seeded.
- **No quota is enforced anywhere.** No code outside the entitlement files reads a feature code or limit.
- Missing: a model factory and a loading state on the screen.
- Legacy: no matching table found in `D:\dental\dentalMIS` PHP, SQL, JavaScript or TypeScript files. The one text match is an unrelated comment.
- **Prerequisite not met:** the [197 record](subscription-plans-197-step1-inspection-2026-12-31.md) says final acceptance and close of `subscription_plans` are still pending, and its changes are uncommitted.

## Sheet, catalog and existing schema

| Column | Task sheet (proposed) | Catalog | Existing | Recommendation |
|---|---|---|---|---|
| id | BIGINT identity, required | BIGINT PK | identity PK | Keep. |
| plan_id | BIGINT, optional | BIGINT, required | required, FK, restrict | Keep required. An entitlement without a plan means nothing. |
| feature_code | VARCHAR(40), required | VARCHAR(80), required | VARCHAR(64), required, non-blank | Keep 64. |
| enabled | BOOLEAN, required | BOOLEAN, required | required | Keep. |
| limit_value | BIGINT, required | BIGINT, optional | optional, 0 to 2147483647, only when enabled | Keep optional. Empty means unlimited, or that the feature has no quota. |
| index | plan_id | — | unique (plan_id, feature_code) | Keep. It already serves lookups by plan. |

## Decisions for approval

1. Keep the existing schema, following the recommendation column above. No migration.
2. No `deleted_at`. A feature is switched off with `enabled`, and rows change only while the plan is a draft. Delete, restore and exports are N/A.
3. Keep two permissions, view and manage (manage covers create and update).
4. Add only the missing factory, the loading state and their tests.
5. Feature codes and quotas stay empty until you name them. Without names, the table can be closed as built but cannot be used. Enforcing a limit also needs the clinic's current plan from `clinic_subscriptions` (table 200).
6. Do not accept and close 199 before 197 is closed.

**Please reply `Approve 199`, or give changes. If you want quotas now, name the features to limit.**

## Owner approval and implementation, 31 December 2026

The owner replied `Approve 199`. No feature names were given, so the feature list stays empty.

- Added [PlanEntitlementFactory](../../database/factories/Subscriptions/PlanEntitlementFactory.php) with `HasFactory` on the model.
- Added a loading state for filtering and pagination on the entitlements page.
- No migration, permission, route or data change. The development database was not written.

Checks, on the working folder that also holds uncommitted 197/198 work:

- `PlanEntitlementTest` 4 of 4; `plan-entitlements.test.tsx` 3 of 3.
- TypeScript, Pint and Prettier pass on the changed files.
- PHPStan reports one notice on the model: the existing `plan()` relation has no generic types. It predates this work.
- Not done: browser check, right-to-left view, PostgreSQL, full suites.

## Acceptance and close, 31 December 2026

The owner wrote `Accept and close 199`, after table 197 was closed. Rechecked first: `PlanEntitlementTest` 4 of 4 and `plan-entitlements.test.tsx` 3 of 3.

- N/A: delete, restore and exports (decision 2).
- Not verified: browser and right-to-left view, PostgreSQL, full suites.
- Carried forward: no feature codes are approved, so no entitlement can be saved and no quota is enforced. Committed afterwards together with table 197, on the owner's word.

Table 199 `plan_entitlements` is closed. Next: 200 `clinic_subscriptions`.
