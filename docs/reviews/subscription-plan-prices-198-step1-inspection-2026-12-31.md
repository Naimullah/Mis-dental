# 198 subscription_plan_prices | Inspection and approval request | 31 December 2026

R4.1 · P04 SaaS plans, subscription events and payments · Working days 367–368

**Owner-approved contract.** Implementation was approved on 31 December 2026. PostgreSQL acceptance remains open.

## Findings

- The [applied migration](../../database/migrations/subscriptions/2026_11_30_130000_create_subscription_plan_prices_table.php) creates `subscription_plan_prices` with `id`, `plan_id`, `country_code`, `currency_code`, `billing_period_months`, `amount`, `effective_from` and `effective_to`.
- The [soft-delete migration](../../database/migrations/core/2026_12_08_000000_add_soft_delete_to_removable_records.php) adds `deleted_at`, and the [model](../../app/Models/Subscriptions/SubscriptionPlanPrice.php) uses `SoftDeletes`.
- The [controller](../../app/Http/Controllers/Platform/Subscriptions/SubscriptionPlanPriceController.php), [service](../../app/Services/SubscriptionPlanPrices.php), [query](../../app/Services/SubscriptionPlanPriceQuery.php), [form request](../../app/Http/Requests/SaveSubscriptionPlanPriceRequest.php), [routes](../../routes/subscription-plans.php), [React page](../../resources/js/pages/platform/subscription-plans/prices.tsx), [frontend suite](../../tests/frontend/subscription-plan-prices.test.tsx) and [feature suite](../../tests/Feature/SubscriptionPlanPriceTest.php) already exist.
- Database guards reject overlapping periods, invalid periods, negative amounts, reversed dates, changes or deletion of started prices, moving a price to another plan, and deletion of the parent plan.
- Existing state rules allow create and future-period correction while a plan is active/draft, end an active or started price, and prohibit most writes for retired plans. Unstarted future rows may be removed with SoftDeletes.
- Existing permissions are `platform.subscription_plan_prices.view` and `platform.subscription_plan_prices.manage`. The platform administrator is granted both in the administrator bootstrap record.
- The demo seeder creates monthly and yearly AFN price rows for BASIC, STANDARD and PREMIUM.
- No matching legacy `subscription_plan_prices` or named plan-price implementation was found in accessible application, route, frontend or SQL sources under `D:\dental\dentalMIS`. Searches included D:\dental\dentalMIS; node modules were excluded.

## Eight-column contract

| Column | Existing | Recommendation |
|---|---|---|
| id | BIGINT identity, required PK | Keep required identity PK and existing IDs. |
| plan_id | BIGINT required FK | Keep required for tenant ownership; do not allow nullable orphan prices. |
| country_code | CHAR(2) required FK | Keep, require active country in requests and preserve FK. |
| currency_code | CHAR(3) required FK | Keep, require active currency and currency decimal precision. |
| billing_period_months | BIGINT/SMALLINT required | Keep approved values 1, 3, 6 and 12. |
| amount | NUMERIC(19,4) required | Keep exact numeric storage and currency decimal rounding. |
| effective_from | DATE required | Keep required UTC date; new values cannot start in the past. |
| effective_to | DATE nullable | Keep nullable; end date must be later than start and today or later. |

## Lifecycle decisions for approval

| Action | Recommendation |
|---|---|
| Create | Allowed for draft/active plans only; period must not overlap and start cannot be past. |
| Correct | Allowed only before `effective_from`; identity and parent stay immutable. |
| End | Allowed once with today or later and after start. |
| Remove | Soft-delete only for an unstarted price; refuse started and retired-plan additions. |
| Restore | Allow only through authorized manage permission, only unstarted compatible periods, and reject overlaps. |
| Hard delete | Reject. |
| Parent delete | Reject because prices retain plan history. |

## PostgreSQL blocker

The current `.env` uses SQLite and no `psql` executable is available. PostgreSQL overlap and advisory-lock behavior may not be accepted until an approved disposable PostgreSQL database is available. SQLite evidence will not substitute for this acceptance.

## Additive changes after approval

1. Preserve the existing forward migration and add only an approved reconciliation migration for any contract delta. Rehearse existing rows before changing constraints.
2. Keep exact `NUMERIC(19,4)` storage and verify minor-unit rounding from the currency row.
3. Keep overlap guards and soft-delete semantics, including restore validation and parent/clinic isolation.
4. Update form, service, database guards and React tests together if owner changes the proposed fields or lifecycle.
5. Run in-memory SQLite tests and, only if a disposable PostgreSQL database is approved and available, run the overlap/advisory-lock acceptance.

## Baseline

Before restore work, [SubscriptionPlanPriceTest](../../tests/Feature/SubscriptionPlanPriceTest.php) passed 5 tests with 112 assertions on the test setup. [subscription-plan-prices frontend suite](../../tests/frontend/subscription-plan-prices.test.tsx) covered RTL, upcoming correction, started ending and access/retirement states.

## Implementation evidence

- Added authorized restore route and controller action for soft-deleted future prices.
- Added overlap-safe, active-plan, unstarted-only restore logic with an audit event.
- Added removed-price filtering and restore state to the React screen.
- Added restore feature coverage and frontend coverage.
- Focused PHP suite passed: 6 tests with 130 assertions.
- Frontend suite passed: 4 tests.
- No persistent database migration or data change was made.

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
- [ ] 21 Exports
- [x] 22 Automated tests
- [ ] 23 Acceptance tests
- [ ] 24 Close

Proposed N/A: 21 because exports were not requested.

Evidence / blockers: SQLite implementation and tests pass; disposable PostgreSQL acceptance remains pending.

Owner/date: Owner / 2026-12-31.
