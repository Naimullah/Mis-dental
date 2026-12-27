# Table 145 `exchange_rates` | Inspection and approval request | 27 December 2026

R2.3 · S10 Finance, journals, payroll and commissions · Size S · 1 day · **Mutable**

**Status: closed.**

## Inspection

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
