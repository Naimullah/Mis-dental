# 202 subscription_events | Inspection and approval request | 2 January 2027

R4.1 · P04 SaaS plans, subscription events and payments · Working days 374–375

**Status:** Approved (`Approve 202 and fix 200`) and implemented on 2 January 2027. **Accepted and closed on SQLite, 2 January 2027.** The findings below describe the state before this work.

## Findings

Table 202 is already built.

| Part | Where |
|---|---|
| Migration (append-only triggers, SQLite and PostgreSQL) | [2026_11_30_150000](../../database/migrations/subscriptions/2026_11_30_150000_create_subscription_events_table.php) |
| Writer, inside the subscription transaction, with audit | [ClinicSubscriptions](../../app/Services/ClinicSubscriptions.php) |
| Read-only list, filters, pagination | [controller](../../app/Http/Controllers/Platform/Subscriptions/SubscriptionEventController.php), [query](../../app/Services/SubscriptionEventQuery.php) |
| Screen | [events page](../../resources/js/pages/platform/tenants/clinics/subscriptions/events.tsx) |
| Permission | `platform.subscription_events.view`; no create, update or delete route |
| Tests | [PHP](../../tests/Feature/SubscriptionEventTest.php), [frontend](../../tests/frontend/subscription-history.test.tsx) |

- Missing: an Eloquent model, a factory and a loading state on the screen.
- The reason text is not written to the audit record.
- Legacy: no `subscription_event` match in `D:\dental\dentalMIS` PHP, SQL, JavaScript or TypeScript files.
- Parents: `users` is accepted ([P03.03](../../P03-module-review.md)). `clinic_subscriptions` is recorded closed ([200 record](clinic-subscriptions-200-step1-inspection-2026-12-31.md)); its work is uncommitted.
- Tests on the working folder: PHP `SubscriptionEventTest` and `ClinicSubscriptionTest` 7 of 7, frontend 2 of 2. They do not catch the first problem below.

## Problems left by the table 200 work

1. **The history page crashes.** Table 200 now stores `active` (and allows `trial`, `grace`, `read_only`, `expired`). The page only labels `confirmed` and `cancelled`. Rendering one event with status `active` throws `TypeError: Cannot read properties of undefined (reading 'replace')`. This was reproduced in a scratch copy.
2. **The PostgreSQL upgrade would fail.** Read from the [table 200 migration](../../database/migrations/subscriptions/2027_01_02_000200_widen_clinic_subscription_contract.php), not run: it updates `subscription_events` while the append-only trigger, which fires even when no row matches, is still in place.
3. **The database accepts overlapping trial terms.** Rehearsed on a throwaway SQLite file: after the upgrade, a `trial` term overlapping an `active` one is accepted; an overlapping `active` one is refused. The service still refuses both.
4. **History is rewritten.** The same rehearsal kept the rows but changed recorded `confirmed` values to `active` in `subscription_events`. This table is protected history.

The table 200 migration has not been run on the development database by me; I did not check whether anyone else ran it.

## Sheet, catalog and existing schema (after the table 200 migration)

| Column | Task sheet (proposed) | Catalog | Existing | Recommendation |
|---|---|---|---|---|
| id | BIGINT, required | BIGINT PK | identity PK | Keep. |
| clinic_subscription_id | BIGINT, required | required | required, FK, restrict | Keep. |
| event_type | VARCHAR(40), required | VARCHAR(40), required | VARCHAR(20), four checked values | Keep. |
| old_status | VARCHAR(40), required | VARCHAR(24), optional | VARCHAR(40), empty only for `assigned` | Keep optional: a first assignment has no old status. |
| new_status | VARCHAR(40), required | VARCHAR(24), optional | VARCHAR(40), required | Keep. |
| actor_user_id | BIGINT, required | optional | required, FK | Keep required. No system event exists. |
| reason | TEXT, optional | VARCHAR(250), optional | VARCHAR(500), optional, required for transition and cancel | Keep. |
| occurred_at | TIMESTAMPTZ, required | required | required, UTC | Keep. |
| indexes | subscription, actor | — | (subscription, occurred_at, id), actor | Keep. |

## Decisions for approval

1. Keep the schema as recommended. No new 202 migration.
2. Keep events append-only and created only by the subscription service. "Policy for create" stays internal: no create route or permission.
3. Fix the history page: label all six statuses (English, Dari, Pashto), show an unknown value as text, and add a test that uses `active`.
4. Add the missing model, factory and loading state, with tests.
5. Reason stays visible only to users with both subscription view and event view permission, as now.
6. Problems 2 to 4 belong to table 200, which is closed. Fix them only if you say so: drop and restore the trigger around the PostgreSQL update, extend the overlap guard to all live statuses, and decide whether old `confirmed` values may be relabelled.

Delete, restore, update, create form and exports are N/A: the table is append-only and no export was asked for.

**Please reply `Approve 202`, or give changes. Say `and fix 200` to include item 6.**

## Implementation, 2 January 2027

202:

- The history page labels all six statuses plus the old `confirmed`, shows an unknown value as stored, and has a loading state. `Trial`, `Grace` and `Read only` were added in Dari and Pashto.
- Added [SubscriptionEvent](../../app/Models/Subscriptions/SubscriptionEvent.php) (refuses update and delete, hides `reason` when serialised) and its [factory](../../database/factories/Subscriptions/SubscriptionEventFactory.php).

Table 200 fixes, in its [migration](../../database/migrations/subscriptions/2027_01_02_000200_widen_clinic_subscription_contract.php). The development database had not run it, so it was corrected in place.

- Overlap guard: inserts and updates now refuse an overlap for `trial`, `active`, `grace` and `read_only`.
- History: recorded `confirmed` values are kept. Current subscription rows still change from `confirmed` to `active`.
- PostgreSQL: the old guard function would have refused every new `active` row, the new check was added before the rows were converted, and history was updated under the append-only trigger. The function is now replaced, rows are converted first and history is not updated.
- Rollback is now refused on PostgreSQL as well as SQLite.

## Checks

- Subscription, entitlement and permission-catalog PHP tests, and the full frontend suite: PHP 39 of 39 (738 assertions); frontend 922 of 923, the failure being the known identity document types test.
- Upgrade rehearsed on a throwaway SQLite file with one subscription and one event: history stayed `confirmed`, the term became `active`, and overlapping terms of all four live statuses were refused.
- TypeScript passes; Pint and PHPStan pass on the new and changed PHP files.
- Not verified: **PostgreSQL was not run**, browser and right-to-left view, native review of the new Dari and Pashto words, full PHP suite.
- The development database has 2 subscriptions and 2 events and none of the 2027 migrations. Back it up before migrating.
- The work is uncommitted.

## Acceptance and close, 2 January 2027

The owner wrote `Accept and close 202`. Rechecked first: `SubscriptionEventTest` and `ClinicSubscriptionTest` 9 of 9, `subscription-history.test.tsx` 3 of 3.

- N/A: create form, update, delete, restore and exports; the table is append-only and written by the subscription service.
- Carried forward: PostgreSQL not run; browser and right-to-left view not checked; native review of the new Dari and Pashto words; full PHP suite not run; the development database needs a backup before migrating. Committed afterwards together with table 200, on the owner's word; the demo seeder was changed in that commit to write `active` instead of `confirmed`, which the new check rejects.

Table 202 `subscription_events` is closed. Next: 203 `subscription_plan_translations`.
