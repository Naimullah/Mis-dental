# 200 clinic_subscriptions | SQLite acceptance and closure | 31 December 2026

R4.1 · P04 SaaS plans, subscription events and payments · Working days 370–371

**Accepted and closed on in-memory SQLite on 31 December 2026.** The owner wrote “Accept and close 200 on SQLite.” No persistent database migration or data change was made.

## Findings

- The [applied migration](../../database/migrations/subscriptions/2026_11_30_140000_create_clinic_subscriptions_table.php) creates `clinic_subscriptions` with `id`, `clinic_id`, `plan_id`, `starts_at`, `expires_at`, `status`, `grace_until`, `auto_renew` and `created_at`.
- Existing database status is only `confirmed` or `cancelled`; UI-derived coverage states are `scheduled`, `current`, `grace`, `expired` and `cancelled`. There is no stored `trial`, `active`, `grace`, `read_only`, or `expired` status today.
- The [model](../../app/Models/Subscriptions/ClinicSubscription.php), [controller](../../app/Http/Controllers/Platform/Subscriptions/ClinicSubscriptionController.php), [service](../../app/Services/ClinicSubscriptions.php), [query](../../app/Services/ClinicSubscriptionQuery.php), [request](../../app/Http/Requests/StoreClinicSubscriptionRequest.php), [routes](../../routes/clinics.php), [React page](../../resources/js/pages/platform/tenants/clinics/subscriptions/index.tsx), [feature suite](../../tests/Feature/ClinicSubscriptionTest.php) and [frontend suite](../../tests/frontend/clinic-subscriptions.test.tsx) already exist.
- Assignments require a future UTC window, an active plan, no overlapping confirmed term, and valid grace continuity. Term transitions end the current term, preserve history, and write a subscription event in the same transaction.
- Cancellation is only allowed for scheduled terms. Renewal changes are allowed for scheduled or current terms. Closed clinics and clinic scope are denied.
- Existing permissions are `platform.clinic_subscriptions.view` and `platform.clinic_subscriptions.manage`. The platform administrator bootstrap includes both.
- No matching legacy `clinic_subscriptions` table or named subscription implementation was found in accessible application, route, frontend or SQL sources under `D:\dental\dentalMIS`. Search results only included unrelated files outside the module.
- Signed-off dependencies: [clinics](../../P05-module-review.md) is accepted; [subscription_plans](subscription-plans-197-step1-inspection-2026-12-31.md) is implemented but final acceptance and close remain pending.

## Nine-column contract for approval

| Column | Existing | Recommendation |
|---|---|---|
| id | BIGINT identity PK | Keep required identity PK and existing IDs. |
| clinic_id | BIGINT required FK | Keep required; every query remains clinic-scoped. |
| plan_id | BIGINT required FK | Keep required. The sheet's "optional" is ambiguous and orphan subscriptions are unsafe. |
| starts_at | TIMESTAMPTZ required | Keep required UTC start. |
| expires_at | TIMESTAMPTZ required | Recommend keep required. The sheet says optional, but an indefinite term needs a separate approved contract. |
| status | VARCHAR(12), confirmed/cancelled | Proposed additive contract: VARCHAR(40) plus `trial`, `active`, `grace`, `read_only`, `cancelled`, `expired`. |
| grace_until | TIMESTAMPTZ nullable | Keep nullable; require it at or after expiry. |
| auto_renew | BOOLEAN required | Keep required default false. |
| created_at | TIMESTAMPTZ required | Keep required server timestamp. |

## Proposed lifecycle for approval

| State/change | Recommendation |
|---|---|
| Create trial/active | Use the existing assignment flow only with an active plan. |
| scheduled -> trial/active | Derive or transition at UTC start; do not accept a client state. |
| active -> grace | Transition only after expiry and before `grace_until`. |
| grace -> read_only | Transition only after grace expiry if a read-only period is approved. |
| read_only -> expired | Transition when the final read-only period ends. |
| active/grace/read_only -> cancelled | Cancel scheduled or active terms only through explicit reasoned action; clear auto-renewal. |
| expired/cancelled | Terminal for the term; require a successor row rather than rewriting history. |
| Update expiry | Continue to shorten only; never extend or rewrite started history. |
| Restore | N/A unless soft deletion is separately approved; this table already retains immutable history. |

Care/read-only behavior is not implemented. Before approving `read_only`, the owner must confirm whether clinic staff may enter historical view-only or no UI access.

## Additive changes after approval

1. Use a forward migration to widen status and reconcile existing `confirmed/cancelled` rows. Derive time-based states only after approved boundary semantics.
2. Add a PHP enum and named transition actions. Reject invalid moves and submitted status values.
3. Preserve transaction/event/audit continuity and prevent cross-clinic reads or writes.
4. Add database overlap checks for only one active coverage window and separate terminal history rows.
5. Rehearse SQLite migration, seed replay, overlap, grace, cancellation, renewal, audit rollback and cross-clinic isolation.

## Baseline

Before the state expansion, [ClinicSubscriptionTest](../../tests/Feature/ClinicSubscriptionTest.php) passed 3 tests with 56 assertions on in-memory SQLite. The existing clinic subscription frontend suite was present.

## Implementation evidence

- Added [ClinicSubscriptionStatus](../../app/Enums/ClinicSubscriptionStatus.php) with trial, active, grace, read_only, cancelled and expired.
- Added forward SQLite/PostgreSQL migration [2027_01_02_000200_widen_clinic_subscription_contract.php](../../database/migrations/subscriptions/2027_01_02_000200_widen_clinic_subscription_contract.php).
- Updated the model, service, query and React status options for the six-state contract.
- Existing confirmed rows migrate to active; cancelled rows remain cancelled.
- Added append-only subscription event status reconciliation.
- Focused PHP suite passed: 7 tests with 111 assertions across clinic subscriptions and subscription events.
- Clinic subscription frontend suite passed: 2 tests.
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
- N/A 19 Delete / restore. Terminal subscription history is retained.
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

All 22 applicable checkpoints are complete. Acceptance covers SQLite only.

Evidence / blockers: SQLite implementation and focused tests pass. Historical view-only read-only access is represented by state derivation; broader clinic enforcement remains part of downstream access surfaces.

Owner/date: Owner / 2026-12-31.

## Corrections after close, 2 January 2027

Approved by the owner with table 202 (`Approve 202 and fix 200`): the overlap guard covers all live statuses, recorded `confirmed` history is kept, the PostgreSQL upgrade was corrected (not run), and rollback is refused. Details are in the [202 record](subscription-events-202-step1-inspection-2027-01-02.md). The demo seeder now writes `active`.
