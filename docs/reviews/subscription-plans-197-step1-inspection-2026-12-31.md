# 197 subscription_plans | Inspection and approval request | 31 December 2026

R4.1 · P04 SaaS plans, subscription events and payments · Working days 365–366

**Owner-approved contract.** Inspection approved by the owner on 31 December 2026. **Accepted and closed on SQLite, 31 December 2026**, on the owner's instruction `close 197`. No persistent database migration or data change was made.

## Findings

- The [applied migration](../../database/migrations/subscriptions/2026_11_30_120000_create_subscription_plans_table.php) creates `subscription_plans` with `id`, `code`, `name`, `status` and `created_at`. It uses a SQLite identity, unique code, status check, lifecycle triggers, and indexes by status.
- The [model](../../app/Models/Subscriptions/SubscriptionPlan.php), [controller](../../app/Http/Controllers/Platform/Subscriptions/SubscriptionPlanController.php), [service](../../app/Services/SubscriptionPlans.php), [query](../../app/Services/SubscriptionPlanQuery.php), [routes](../../routes/subscription-plans.php), [request](../../app/Http/Requests/SaveSubscriptionPlanRequest.php), [status request](../../app/Http/Requests/ChangeSubscriptionPlanStatusRequest.php), [enum](../../app/Enums/SubscriptionPlanStatus.php), [React page](../../resources/js/pages/platform/subscription-plans/index.tsx), [frontend suite](../../tests/frontend/subscription-plans.test.tsx) and [feature suite](../../tests/Feature/SubscriptionPlanTest.php) already exist.
- Existing database limits are smaller than the proposed contract: code is `VARCHAR(32)` instead of `VARCHAR(40)`, name is `VARCHAR(160)` instead of `VARCHAR(180)`, and status is `VARCHAR(12)` instead of `VARCHAR(40)`. Application validation also limits code to 32 characters and name to 160 characters.
- Existing lifecycle behavior starts at `draft`, allows `draft -> active`, `active -> retired`, prevents `retired -> active`, prevents renaming a retired plan, and blocks hard deletion.
- Existing separate permissions are `platform.subscription_plans.view`, `platform.subscription_plans.edit` and `platform.subscription_plans.status`. The owner bypass remains in addition to role gates. No clinic self-elevation is accepted.
- The [demo seeder](../../database/seeders/Subscriptions/SubscriptionSeeder.php) creates draft plans, activates them, and supplies related demo prices and subscriptions.
- No matching legacy `subscription_plans` table or named subscription-plan implementation was found in accessible application, route, frontend or SQL sources under `D:\dental\dentalMIS`. Searches included D:\dental\dentalMIS; node modules and unrelated RxJS subscription code were excluded.

## Proposed additive contract

| Field | Existing | Proposed decision |
|---|---|---|
| id | BIGINT identity, required PK | Keep required BIGINT identity PK; preserve existing IDs. |
| code | VARCHAR(32), required, unique | Widen to required VARCHAR(40), unique, immutable after create. Reject incompatible upgrade data instead of truncating or guessing. |
| name | VARCHAR(160), required | Widen to required VARCHAR(180), retain plain-text validation and normalization. |
| status | VARCHAR(12), required, CHECK | Widen to required VARCHAR(40), retain the PHP enum and CHECK. |
| created_at | TIMESTAMPTZ/DATETIME, required | Keep required creation timestamp; preserve existing values and UTC handling. |

## Lifecycle decisions for approval

| State / change | Recommendation |
|---|---|
| New plan | Created only as `draft`. |
| `draft -> active` | Allowed and named `subscription_plan.activated`. |
| `active -> retired` | Allowed and named `subscription_plan.retired`. |
| `retired -> active` | Reject. |
| `active -> draft` | Reject. |
| Rename draft or active plan | Allowed while active/draft; blocked for retired plans. |
| Rename retired plan | Reject. |
| Hard delete | Reject. |
| Restore | Not applicable until the owner approves a separate soft-delete contract. Existing lifecycle and dependent-table protection should remain. |

## Additive changes after approval

1. Use a forward migration only for the approved widening and lifecycle reconciliation. The migration must run on in-memory SQLite and reject incompatible or duplicate data atomically.
2. Update the model, enum, form request, service, database guards and tests together. Preserve existing IDs, code uniqueness, state checks, dependent plans, prices, entitlements, translations and clinic subscriptions.
3. Keep default-deny view, edit and status permissions separate. Confirm role assignments for Platform/System Admin before applying.
4. Update React limits and tests for code 40 and name 180 while retaining English, Dari, Pashto, RTL, validation, loading, empty and denied states.
5. Rehearse create, update, duplicate code, invalid state move, dependent data, audit rollback and seed replay. No persistent database migration or data change is included in this inspection.

## Baseline

Before widening, [SubscriptionPlanTest](../../tests/Feature/SubscriptionPlanTest.php) passed 3 tests with 66 assertions on the development test setup. [subscription-plans frontend suite](../../tests/frontend/subscription-plans.test.tsx) is present for the current catalog UI.

## Implementation evidence

- Added forward migration [2027_01_02_000000_widen_subscription_plans_contract.php](../../database/migrations/subscriptions/2027_01_02_000000_widen_subscription_plans_contract.php) for SQLite and PostgreSQL. SQLite preflights incompatible lengths and duplicate codes, rebuilds the table without losing rows, and preserves dependent subscription triggers.
- Widened create validation to code 40 and name 180 in [SaveSubscriptionPlanRequest.php](../../app/Http/Requests/SaveSubscriptionPlanRequest.php).
- Widened React create limits to code 40 and name 180 in [subscription plan page](../../resources/js/pages/platform/subscription-plans/index.tsx).
- Added feature coverage for the 40-character code and 180-character name limits.
- Focused PHP suite passed: 14 tests with 281 assertions across subscription plans, plan prices, entitlements and translations.
- Frontend suite passed: 5 tests across subscription plans and plan prices.
- TypeScript check passed.
- No persistent database migration or seed was run.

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
- [ ] 19 Delete / restore
- [x] 20 Localization
- [ ] 21 Exports
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

N/A: 19 because hard deletion is prohibited and the existing lifecycle already retires plans; 21 because exports were not requested.

Evidence / blockers: closed for the approved SQLite contract; see the closing checks below.

Owner/date: Owner / 2026-12-31.

## Closing checks, 31 December 2026

- Subscription plan, price and entitlement tests: PHP 16 of 16 (300 assertions), frontend 9 of 9.
- Migration rehearsed on throwaway SQLite files, rolled back and applied again with rows present: plans, entitlements, and on a seeded file 3 plans, 6 prices and 9 translations were all kept, with no foreign key errors. No `clinic_subscriptions` rows were present in the rehearsal.
- The rebuild recreates dependent guards. 20 of the 22 match the original apart from letter case and error messages. The clinic subscription insert guard is equivalent; the update guard no longer repeats the overlap check. Under this schema an update can only shorten or cancel a term, so it cannot create an overlap. Table 200 work that adds statuses must restore the check.
- Left as is: Pint reports style fixes on the new migration.
- Not verified: PostgreSQL, browser and right-to-left check.
- The development database does not have the migration. The changes were committed afterwards together with table 199, on the owner's word.
