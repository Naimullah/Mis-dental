# 201 subscription_payments | SQLite acceptance and closure | 2 January 2027

R4.1 · P04 SaaS plans, subscription events and payments · Working days 372–373

**Accepted and closed on in-memory SQLite on 2 January 2027.** The owner approved the recommendations in writing with “Approve 201 as recommended.”

## Findings before implementation

- No dedicated subscription payment migration, model, route, controller, policy, form request, service, factory, seeder, React page or tests were found in the application. No existing subscription payment provider adapter or webhook verifier was identified.
- [Subscription routes](../../routes/clinics.php), [term service](../../app/Services/ClinicSubscriptions.php), [term management](../../resources/js/pages/platform/tenants/clinics/subscriptions/index.tsx) and [event history](../../resources/js/pages/platform/tenants/clinics/subscriptions/events.tsx) already exist. The [event schema](../../database/migrations/subscriptions/2026_11_30_150000_create_subscription_events_table.php) records term changes. It lacks payment references, amounts, currency and replay protection. A confirmed subscription term does not prove receipt of funds.
- Read-only development SQLite inspection found 208 application tables and views, two subscription terms, no subscription_payments table and 155 currencies. Minor units are 0 for 27 currencies, 2 for 122 and 3 for 6. The [price request](../../app/Http/Requests/SaveSubscriptionPlanPriceRequest.php) rejects excess precision.
- No equivalent legacy table or fields were found in accessible source, SQL or documentation under D:\dental\dentalMIS. Legacy clinic documentation reports subscriptions unavailable. Read-only schema searches covered database/database.sqlite (10 application tables and views), p03_dev.sqlite and four adjacent backups (46 each). No external database was inspected.

## Dependencies

- [Currencies](currencies-locales-sqlite-acceptance-2026-12-07.md) received written SQLite acceptance on 7 December 2026. PostgreSQL verification remains deferred.
- [Clinic subscriptions](clinic-subscriptions-200-step1-inspection-2026-12-31.md) received written SQLite acceptance on 31 December 2026.

## Seven approved fields and review addition

| Field | Recommendation |
|---|---|
| id | Required BIGINT identity PK. |
| clinic_subscription_id | Required BIGINT, restrictive FK to clinic_subscriptions.id. Derive clinic from the authorized term. |
| payment_reference | Required VARCHAR(40), immutable, unique platform-wide. Use a provider-qualified reference when multiple sources are supported. |
| amount | Required positive NUMERIC(19,4). Use exact decimal arithmetic. Verify SQLite round trips and reject unrepresentable values. |
| currency_code | Required CHAR(3), restrictive FK to currencies.code. Require an active currency for new records. |
| paid_at | Nullable UTC timestamp. Pending and failed attempts have no settlement time. Confirmation sets the verified timestamp and reversal preserves it. |
| status | Required VARCHAR(40), default pending. Enforce the four values with a database CHECK and PHP enum. |
| idempotency_key | Required VARCHAR(80), immutable and globally unique. Store only the 64-character SHA-256 digest. |

Index clinic_subscription_id and currency_code. Keep all identifiers, amounts and currency immutable. Replaying a key with identical normalized inputs returns the original payment without a second write or audit. Reject reuse with different inputs and a second key for the same payment reference. Protect payment evidence from hard and soft deletion.

## Approved named actions

| Action | From | To | Required evidence |
|---|---|---|---|
| Register attempt | New | pending | Authorized term, reference, amount, currency and idempotency key |
| Confirm | pending | confirmed | Verified successful payment and payment timestamp |
| Record failure | pending | failed | Verified failure |
| Reverse | confirmed | reversed | Verified reversal of that payment |

Failed and reversed are terminal. Reject all other transitions. Treat a repeated verified event as an idempotent replay only if it matches the previously recorded event. A fresh attempt needs a new key and reference. No direct status edit, paid flag, automatic renewal or entitlement change.

## Approved scope

1. Add a forward migration, model, factory and disposable demo seed. Verify constraints, immutable history, duplicate protection and concurrent retry behavior on in-memory SQLite.
2. Add default-deny platform permissions for view, create and update, a policy, validated requests, row locking, transactions and signed audits. Match trusted evidence to the subscription, reference, amount, currency and event type. Never trust a browser-supplied success flag. Exclude secrets, raw provider payloads and idempotency keys from logs and exports.
3. No provider was specified or located. Use a server-side verification interface and deterministic test fixtures only in tests. Deny evidence-dependent actions in deployed environments until a trusted verifier is configured. Do not send live payments or issue refunds.
4. Calculate proposed amounts using decimal half-up rounding to currencies.minor_units. Reject a mismatch with the verified amount. Do not silently round provider evidence. Test zero-, two- and three-decimal currencies, midpoint cases and limits.
5. Add a payment workflow under the selected clinic subscription with named actions, English, Dari and Pashto, RTL, validation, loading, empty and denied states. Test authorized writes, audits, rollback, replay, invalid moves and isolation. Review the diff before final owner acceptance. Stop before table 202.

## Baseline

ClinicSubscriptionTest, SubscriptionPlanPriceTest and SubscriptionEventTest passed 13 tests with 241 assertions on in-memory SQLite. The clinic subscriptions, subscription history and subscription plan prices frontend suites passed 8 tests. These results cover existing features only.

## Implementation evidence on 2 January 2027

- The [SQLite migration](../../database/migrations/subscriptions/2027_01_02_000300_create_subscription_payments_table.php) enforces states, foreign keys, uniqueness, currency precision and history protections. The [service](../../app/Services/SubscriptionPayments.php) checks decimal round trips before and after insertion. No persistent database migration or live payment was performed.
- The [workflow](../../resources/js/pages/platform/tenants/clinics/subscriptions/payments.tsx) supports registration, search, sorting, filtering, pagination and named verification actions. Confirmation, failure and reversal require a trusted [verifier](../../app/Services/Subscriptions/PaymentVerifier.php). Tests use synthetic evidence. No live provider adapter is installed.
- The [payment tests](../../tests/Feature/SubscriptionPaymentTest.php) and subscription, pricing, event and permission regression suites passed 38 tests with 729 assertions on in-memory SQLite. Coverage includes the factory and demo seed, view-only access, invalid transitions, evidence mismatch, interleaved confirmation, retry conflicts, rounding, protected records and audit rollback. The overlap test interleaves calls in one process. Separate database writers were not load-tested.
- Four frontend suites passed 11 tests. Browser checks with simulated Inertia responses passed at 360 and 1280 pixels in English, Dari and Pashto, including RTL, busy, error, empty and disabled verification states. TypeScript, targeted PHPStan, PHP syntax checks and the scoped diff review passed.
- The owner accepted the SQLite results on 2 January 2027. PostgreSQL and live provider integration were outside this verification. Table 202 was left unchanged.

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
- N/A 19 Delete / restore. Payment evidence is retained.
- [x] 20 Localization
- N/A 21 Exports. No export was requested.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

The owner wrote “Accept and close 201 on SQLite” on 2 January 2027. All 22 applicable checkpoints are closed. Checkpoints 19 and 21 are N/A for the reasons above.
