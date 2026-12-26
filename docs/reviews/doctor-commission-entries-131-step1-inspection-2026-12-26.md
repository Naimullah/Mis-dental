# Table 131 `doctor_commission_entries` | Step 1 inspection | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Protected | **Closed 26 December 2026** (status at first inspection: partly built, not approved, not accepted).

## What exists (uncommitted, written about 07:59 to 08:04 on 26 December, author unknown to this inspection)

- Migration with the 13 sheet columns, composite clinic foreign keys, money checks, status check, one live entry per payment allocation, and triggers (no delete, matching source, fixed values, allowed moves, open accounting period). It also adds indexes and triggers to `payment_allocations` and `doctor_compensation_contracts`.
- Status enum, model, factory, policy, form request, calculator, source queries, service, controller, routes, page, sidebar link, opt-in demo seeder, 5 PHP tests.
- Six permissions (view, create, update, approve, pay, reverse). The sheet names view, create and update; approve, pay and reverse each need update as well.
- A block in `PaymentAllocationService` against correcting an allocation that has a live commission.

## Rules as built

- States: accrued to approved or reversed; approved to paid or reversed; paid to reversed. Reversal needs a reason. Pay, and reversal of a paid entry, need a typed reference. Nothing links to payroll.
- Rate and basis come from an approved contract. `gross_collected`: the allocated amount. `net_collected`: the same share without tax. `service_fee`: the share of the signed procedure's fee. Earned amount rounds half up to the currency's minor units.
- An invoice with a procedure line and more than one line is refused, because no commission split is defined.

## Checks run

| Check | Result |
| --- | --- |
| `DoctorCommissionEntryTest` | 5 passed, 127 assertions |
| TypeScript | passed |
| Pint, commission files | 2 fail: `CommissionSources.php`, `DoctorCommissionEntryTest.php` |
| PHPStan, commission files | 3 errors: migration 2, demo seeder 1 |
| Translations on the page | 18 of 26 keys missing in Dari and in Pashto |

Style failures in `HandleInertiaRequests.php` and `bootstrap/app.php`, and 11 analysis errors in `PaymentAllocationService.php`, are also in the committed versions.

Not checked: full suite, build, browser, right to left, PostgreSQL.

## Missing

Dari and Pashto text, a frontend test, the fixes above, a browser check, and acceptance evidence.

## Dependencies

| Table | Record found |
| --- | --- |
| `clinics`, `currencies` | SQLite sign-off recorded |
| `clinic_branches` | SQLite acceptance, 7 December |
| `payment_allocations` | 087 closed 22 December |
| `session_procedures` | 079 closed |
| `dentists` | no final sign-off found |
| `doctor_compensation_contracts` | no sign-off found |

## Development database

`doctor_compensation_contracts`, `accounting_periods` and the commission table are absent, so the 131 migration cannot be applied yet. `payment_allocations` exists with 0 rows although its migration shows as pending; this needs a look before any apply. No legacy commission table was found in `D:\dental\dentalMIS`.

## For the owner to decide

1. The 13 columns and the states above.
2. The six permissions, the manual pay step and the refusal of multi-line invoices.
3. Going ahead although `dentists` and `doctor_compensation_contracts` have no sign-off.

## Approval and completion | 26 December 2026

The owner replied **"Approve and finish"** to the proposal above: the columns, states, six permissions, manual pay step, refusal of multi-line invoices and going ahead without the two missing sign-offs.

- Added 37 Dari and 37 Pashto texts (machine drafted, need native review).
- Fixed the 2 style failures and 3 analysis errors in the commission files.
- Right to left: entry numbers, invoice and receipt numbers and the status label no longer reorder or break.
- Added `tests/frontend/doctor-commission-entries.test.tsx` (6 tests).

| Check | Result |
| --- | --- |
| `DoctorCommissionEntryTest` | 5 passed |
| Pint and PHPStan, commission files | passed |
| TypeScript, build | passed |
| Full frontend suite | 584 passed, 1 failed (`master-data-pages`, identity document types "Translations" button; files unchanged by this work) |
| Browser, throwaway database with sample data | accrue, approve, mark paid and reverse worked in Dari; Pashto layout checked; no console errors |

The development database has not been changed.

## Development database investigation and rehearsal | 26 December 2026

Read-only on `database/database.sqlite`; its SHA-256 was the same before and after the rehearsal.

- `payment_allocations` is half-applied: the table (0 rows), its indexes and 3 of 7 triggers exist, with no migration record. Missing: `allocations_payment`, `allocations_invoice`, `allocations_validate_INSERT`, `allocations_validate_UPDATE`. So over-allocation, reversing an allocated payment and voiding an allocated invoice are not blocked by the database. It first appears in a backup taken between the 110 and 111 backups of 23 December; the cause was not found.
- Running the 087 migration as it stands fails: `table payment_allocations already exists`.

Rehearsed on a copy (`DB_DATABASE` set to the copy): drop the empty `payment_allocations`, then apply these paths in order, all under `database/migrations/finance/`:

1. `2026_12_21_160000_create_payment_allocations_table.php` (table 087)
2. `2026_12_23_160000_create_doctor_compensation_contracts_table.php`
3. `2026_12_23_190000_create_accounting_periods_table.php`
4. `2026_12_26_080000_create_doctor_commission_entries_table.php` (table 131)

Result: all four ran; 7 allocation triggers present; the three new tables are empty; integrity `ok`; 0 foreign key errors.

`permissions:sync` (preview) would add the six `clinic.doctor_commission_entries.*` permissions (view, create, update, approve, pay, reverse), update none, and keep the unlisted `clinic.reports.*`. It grants no roles.

Not part of table 131, left as found: other migrations are still pending, and `invoice_items` (0 rows) also exists although its migration shows as pending.

## Full PHP suite | 26 December 2026

`php artisan test --compact`: 1922 tests, 1825 passed, 4 skipped, 6 failed, 87 errors.

- **1 error was caused by table 131.** `ClinicRoomAccessTest::test_archiving_checks_later_tables_and_fails_closed_on_unknown_shapes` drops `invoice_items` and the session tables, then renames a column; SQLite refused because the `commission_source` trigger still read them. Fixed by dropping that trigger in the test's setup (test file only; the migration is unchanged). The file then passed 13 of 13 and Pint passed. The full suite was not run again after this change.
- **86 errors, not from 131:** tests `require` migration files directly under `database/migrations/`, where they no longer are.
- **6 failures, not from 131:** `AdministratorBaselineTest` 4 (43 role permissions, 42 expected), `CurrencyHttpTest` 1, `UserRoleTest` 1.

On a clean copy of the last commit, without table 131, `AdministratorBaselineTest`, `CurrencyHttpTest`, `UserRoleTest`, `CountrySchemaTest`, `CurrencyValidationTest` and `BranchTest` gave the same 6 failures and the same kind of path error. The other path errors were not rerun there.

Waiting for the owner to accept the build. The development database has not been changed by this work.

## Build acceptance | 26 December 2026

The owner replied **"Accept build"** after the full suite result above. This accepts the build only. It does not approve a backup or a development database write, and table 131 is not closed.

## Development database write | 26 December 2026

The owner replied **"Back up and apply"**.

- Backup: `database/backups/database-before-131-doctor-commission-entries-20261226-065835.sqlite`, 160 tables, integrity `ok`, 0 foreign key errors, SHA-256 `06d1a55ad3ae76e5b8ee6c9e9900c1efd0ebe66d4ec0cff7533ccb95daae10a2`.
- Dropped the empty `payment_allocations` table (0 rows, checked inside the same transaction), then ran the four rehearsed migration paths. All four ran.
- `permissions:sync --apply` added the six `clinic.doctor_commission_entries.*` permissions; a second preview shows nothing left to add or update.
- After: integrity `ok`, 0 foreign key errors, 163 tables, 7 allocation triggers, 8 commission triggers, the three new tables empty.
- Row counts changed only in `migrations` (+4), `permissions` (+6), `audit_logs` (+6), `audit_log_changes` (+18), besides the new tables. `role_permissions` is unchanged: no role was granted anything.

Table 131 is not closed. No browser check was made against the development database. Other pending migrations, and `invoice_items` existing with its migration pending, were left as found.

## Closed | 26 December 2026

The owner replied **"Close table 131"**. Table 131 `doctor_commission_entries` is closed.

Left open, not part of this close: Dari and Pashto text needs native review; no browser check against the development database; PostgreSQL not checked; no role holds the six permissions.
