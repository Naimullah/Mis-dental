# Table 145 `exchange_rates` | Reinspection and approval request | 29 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size S · 1 day · **Mutable**

The owner closed the original SQLite build on 27 December. See the [reinspection](#reinspection--29-december-2026) for the current review.

## Original inspection | 27 December 2026

- **New app:** no migration, model, route, service or page. No other code reads exchange rates; table 144 stores its own rate on each transfer.
- **Legacy (`D:\dental\dentalMIS`):** no exchange rate table found by search; nothing to map.
- **Dependency:** `currencies` exists, keyed by `code`, and is recorded as closed.
- **Pattern to follow:** table 093 public holidays (a platform master-data table and page).

## The main decision: who owns a rate

The sheet's columns have **no `clinic_id`**, so one rate list serves every clinic. Clinic accounts cannot hold `platform.*` permissions, so clinic staff would not see it, although the sheet says "Used by: Staff & Clinical".

- **A (recommended): platform list, as the columns stand.** Platform accounts manage it under Master data. Nothing in a clinic needs to read it yet.
- **B: a list per clinic.** Adds `clinic_id` and clinic permissions; each clinic enters its own rates.

## Proposed columns

The six on the sheet, plus `deleted_at` (the lifecycle note proposes it). Index on `(base_currency_code, quote_currency_code)`.

## Proposed rules

1. The rate means: 1 unit of the base currency = `exchange_rate` units of the quote currency. It is above 0, with up to 10 decimals.
2. Base and quote differ and are both active currencies when chosen.
3. One live rate per base, quote, date and source (source compared without letter case). Different sources may give different rates for the same day.
4. `rate_date` cannot be in the future. `source_name` is required, up to 180 characters.
5. A rate can be corrected; the audit log keeps the old values. Transfers already saved keep their own rate.
6. Archive and restore, no delete. Restore is refused if an equal live rate exists or a currency is inactive.
7. Nothing is inferred: no inverse rate, no rate from locale or country, and the transfer form is not filled from this list.

## Proposed access

`platform.exchange_rates.view`, `.create`, `.update`, `.archive`, `.restore`; default deny, no role granted. The sheet names view, create and update; archive and restore come with `deleted_at`.

## Screen and tests

- One page: list, form, search by source or currency code, filters for base, quote, date range and archived, sorting, pagination. English, Dari, Pashto, right to left. No exports.
- Tests: audited create and update, duplicate and same-currency refusal, rate and date limits, archive and restore, permission denial, clinic account denial, database guards. Browser check on a copy.
- PostgreSQL gets constraints only unless a disposable database is provided.

## A note on shared code

Platform permissions are registered in `app/Providers/AppServiceProvider.php`, which already holds an uncommitted change from other work (two legal entity tax registration permissions). A commit of table 145 would take only its own lines.

## For the owner to decide

1. A (platform list, recommended) or B (per clinic).
2. Approve the six columns plus `deleted_at`, and rules 1 to 7.

Approval does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 27 December 2026: "Approve as recommended" (option A, the six columns plus `deleted_at`, rules 1 to 7).

## Implementation

Table, model, factory, opt-in demo seeder, policy, request, service, controller, five routes, page, navigation and Dari/Pashto labels. Five `platform.exchange_rates.*` permissions are defined; none is synced or granted.

Choices made during the build:

- "Not in the future" uses the date where the day starts first (UTC+14), so no local "today" is refused.
- A currency retired later may stay on a rate that already uses it; it cannot be newly chosen, and it blocks restore.

## Checks

- `tests/Feature/ExchangeRateTest.php`: 9 passed. `tests/frontend/exchange-rates.test.tsx`: 7 passed.
- Full screen suite: 662 passed, 1 failed (`master-data-pages`, identity document type translations; failed before this table too).
- Full server suite: 2059 tests, 2055 passed, 4 skipped, 0 failed.
- Pint, PHPStan, lint, tsc and production build passed.
- Browser, on a copy of the development database: create, duplicate refusal, edit, archive, restore, Dari right to left; no console errors. The development database was not changed.
- Not run: PostgreSQL. Dari and Pashto need native review.

## Acceptance

Owner, in chat, 27 December 2026: "Accept build".

## Closure

Owner, in chat, 27 December 2026: "Close table 145". Next table: 146 `dental_laboratories`.

Still open, each needing the owner's word: apply the migration to the development database, sync the five permissions, grant them to a role, commit and push.

## Commit

`4b075d7` on `fix/privileged-account-email`, pushed on the owner's word.

## Development database

Owner, in chat, 27 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-145-exchange-rates-20261227-131335.sqlite`, integrity ok.
- Applied only `2026_12_27_100000_create_exchange_rates_table`: migrations 182 to 183, tables 176 to 177, 2 triggers, no rows. Integrity ok, no foreign key violations. 15 other migrations stay pending.

Owner, in chat, 27 December 2026: "Sync them". Backup `database/backups/database-before-rate-permission-sync-20261227-131356.sqlite`, integrity ok. Five `platform.exchange_rates.*` permissions added through the app's catalog service (426 to 431). Grants unchanged at 759; no role holds them.

Owner, in chat, 27 December 2026: "Grant to platform admin". Backup `database/backups/database-before-rate-role-grant-20261227-131427.sqlite`, integrity ok. `platform_admin` granted the five permissions through the app's matrix service (grants 759 to 764), no revocations.

## Reinspection | 29 December 2026

The original SQLite build and its deployment records are in commits `4b075d7` and `76a6b39`. The current request calls for an inspection and written approval of any changes.

### Findings

- The [migration](../../database/migrations/reference-data/2026_12_27_100000_create_exchange_rates_table.php), [model](../../app/Models/ExchangeRates/ExchangeRate.php), [factory](../../database/factories/ExchangeRates/ExchangeRateFactory.php) and [opt-in demo seeder](../../database/seeders/Reference/ExchangeRateSeeder.php) exist.
- The [routes](../../routes/exchange-rates.php), [controller](../../app/Http/Controllers/Platform/ExchangeRates/ExchangeRateController.php), [policy](../../app/Policies/ExchangeRatePolicy.php), [form request](../../app/Http/Requests/ExchangeRateRequest.php), [transactional service](../../app/Services/ExchangeRates/ExchangeRates.php) and [React page](../../resources/js/pages/platform/master-data/exchange-rates/index.tsx) implement listing, search, filters, sorting, pagination, audited create and edit, archive and restore.
- Legacy source and read-only checks of `D:\dental\dentalMIS\database\database.sqlite` and `p03_dev.sqlite` found no matching exchange-rate table. There are no legacy fields to list. The legacy currency design in `docs/database/master-tables/M02-currencies.md` also excludes rates.
- The [currencies owner decision](currencies-locales-sqlite-acceptance-2026-12-07.md) records SQLite acceptance on 7 December. PostgreSQL verification was deferred.
- Development SQLite contains the table and zero rates. The five active platform permissions for view, create, update, archive and restore are granted to `platform_admin`. The current platform-only policy denies clinic users. No other table has a foreign key to exchange_rates. Financial transfers retain independent rate snapshots.

### Schema for confirmation

The migration and development table already match the six proposed definitions plus the previously approved lifecycle column.

| Column | Type | Required | Rule |
| --- | --- | --- | --- |
| id | BIGINT identity | Yes | Primary key, SQLite integer autoincrement |
| base_currency_code | CHAR(3) | Yes | FK to currencies.code |
| quote_currency_code | CHAR(3) | Yes | FK to currencies.code, distinct from base |
| exchange_rate | NUMERIC(20,10) | Yes | Positive, quote units per one base unit |
| rate_date | DATE | Yes | Explicit effective date |
| source_name | VARCHAR(180) | Yes | Nonblank source |
| deleted_at | TIMESTAMP | No | SoftDeletes for archive and restore |

The currency pair is indexed. A partial unique index on the ordered pair, date and lowercased source permits at most one matching live row. Rates are never inferred from locale. Restoration checks permission, active currencies and live conflicts.

### Owner approval on 29 December 2026

1. The owner selected “Add permission-gated read-only access for clinic staff and clinicians”. Rates remain global. The platform retains all write access.
2. The owner selected “Approve the schema, safeguards and tests”. Retain the six columns above and deleted_at. Check held rate IDs, protected currency codes and dependent records on archive. Keep authorized restore with active-currency and conflict checks. Both protection lists start empty.

### Baseline verification

The [backend suite](../../tests/Feature/ExchangeRateTest.php) passed 9 tests with 167 assertions using in-memory SQLite, including audited creation and updates. All 7 [React tests](../../tests/frontend/exchange-rates.test.tsx) passed.

Headless Edge passed edit, empty and access-denied checks in English, Dari and Pashto with synthetic data and intercepted requests. At 375 and 1280 pixels the form fit the viewport. The currency pair stayed in the entered order and the rate input stayed LTR in both RTL locales.

### Revised implementation and verification

The existing migration, factory, model and opt-in seeder were retained. No new migration is needed. The clinic menu and `GET /clinic/{clinic}/exchange-rates` require `clinic.exchange_rates.view` on an effective branch membership in that clinic. The server always restricts the clinic list to live rates, including when a request specifies all or archived. Search, sorting, filters and pagination remain available. Platform permissions still govern every write.

The [archive configuration](../../config/exchange_rates.php) takes integer rate IDs in `held_ids` and uppercase currency codes in `protected_codes`. The service checks either currency and declared foreign key references inside the archive transaction. Refusals are audited. A financial transfer's independent rate snapshot creates no dependency.

The build defined the permission in the catalog. The subsequent local synchronization and grants are recorded below.

| Evidence | Result |
| --- | --- |
| In-memory SQLite migrations and ExchangeRateTest | 12 tests passed with 332 assertions. Includes audited create and edit, constraints, archive safeguards, restore conflicts, filtering, sorting and pagination. |
| Access and permission regression | 28 tests passed with 652 assertions including the 12 above, PermissionCatalogTest and AdministratorBaselineTest. Receptionist and dentist fixtures checked denial before a grant, authorized live access, expired membership, another clinic, archive query overrides and platform write denial. |
| React | 33 tests passed across the exchange-rate and sidebar suites. The 9 exchange-rate tests include clinic search, sorting, loading during pagination, empty, validation and RTL states. The sidebar test confirms clinic viewers get only the clinic link. |
| Browser checks | Headless Edge passed editor, clinic list, empty and denied states in English, Dari and Pashto with synthetic props and intercepted requests. At 375 and 1280 pixels the editor and clinic list fit the viewport. Dates and rates maintained LTR presentation in the RTL layouts. |
| Static checks | Pint and PHPStan passed for the exchange-rate PHP changes. TypeScript passed without emitting files. Reviewed the scoped diff and checked whitespace. |

PostgreSQL was not exercised. This review covers SQLite. The browser checks used fixtures and the HTTP tests used an isolated database.

### Micro-checkpoints for the 29 December review

The owner accepted the revised SQLite build and closed table 145 on 29 December 2026. The evidence above covers all 23 applicable checkpoints.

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
- [x] 19 Archive and restore
- [x] 20 Localization
- 21 Exports is N/A because the approved scope excludes exports.
- [x] 22 Automated tests
- [x] 23 Acceptance tests
- [x] 24 Close

**Owner sign-off recorded on 29 December 2026**

“Accept build and close table 145.”

**Status** Closed for the approved SQLite scope.

### Clinic permission synchronization and role grants | 29 December 2026

The owner requested completion of the permission and role setup after sign-off. The shared [local role matrix](../../config/role-permission-matrix.php) grants `clinic.exchange_rates.view` to `clinic_admin` through its existing wildcard and explicitly to `clinic_sub_admin`, `receptionist`, `dentist` and `finance_cashier`. The clinic permission allows viewing live rates only.

- Verified the development SQLite backup `database/backups/database-before-145-clinic-access-20261229-115228.sqlite` and rehearsed the change on a temporary copy.
- Applied the single catalog entry and five grants in one transaction through the application catalog and role matrix services. Permissions increased from 451 to 452 and grants from 784 to 789. Every prior grant was preserved, including all five platform rate permissions for `platform_admin`. No user assignments changed.
- Reconnected and verified six signed audit records, three signed field changes, a clean SQLite integrity check, zero foreign key violations and no outstanding exchange-rate changes in the repeat preview. The global list remains empty.
- Six existing clinic accounts passed the read policy, including one account with multiple roles. HR-only and payroll-only accounts remained denied. No clinic account gained platform access.
- The exchange-rate, permission catalog, administrator baseline and demo role seeder suites passed 33 tests with 738 assertions on in-memory SQLite. Pint and PHPStan passed for the matrix and regression test.
