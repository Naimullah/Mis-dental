# Table 168 · supplier_payments

R2.4 · S08 Purchasing, goods receipt & stock operations · Working days 301–304 · 30 December 2026

**Closed on 31 December 2026.** The owner wrote "Accept and close 168" after reviewing the reported results. Acceptance covers the SQLite build and the checks and limits recorded below. It does not cover a development database write, permission sync, role grant, commit or push.

## Inspection before the build

- The new application had no table, model, route, service or page for supplier payments.
- A text search of D:\dental\dentalMIS for supplier or vendor payments found nothing. No legacy fields are mapped and no backfill is proposed.
- clinics, currencies, financial_accounts, journal_entries and supplier_invoices are signed off.
- Table 167 laboratory_payments is the same workflow. At the time of the build it was closed but not committed.

## Approval

The owner wrote "Approve as recommended": the sheet's ten columns plus `idempotency_key`; states pending, posted, reversed; installments up to the unpaid amount; one journal at posting that debits an expense or inventory asset account and credits the paying asset account; no journal at invoice approval; five new permissions with no role grant. It did not cover a development database write, permission sync, role grant, commit or push.

## Built

- Migration `database/migrations/inventory/2026_12_30_200000_create_supplier_payments_table.php`: the table, its guards, and the supplier invoice guard extended with `partly_paid` and `paid`. A bill with posted payments cannot be voided.
- Enum, model, factory, opt-in demo seeder, policy, form request, controller, service and audit, adapted from table 167.
- Journal posting and reversal for supplier payments. A payment's journal can be reversed only through the payment. The laboratory payment rule is unchanged.
- Account balance rebuilds include posted supplier payments. An account with supplier payments cannot be archived.
- Routes under each invoice, a "Supplier payments" button on approved bills, the payments screen, and Dari and Pashto labels.
- Permissions `clinic.supplier_payments.view`, `.create`, `.update`, `.post`, `.reverse`.

## Checks

| Check | Result |
| --- | --- |
| Supplier payment, laboratory payment, supplier invoice and invoice line tests (in-memory SQLite) | 38 passed |
| Account balance, financial account, transfer, journal, journal line and permission catalog tests | 72 passed |
| All screen tests | 807 of 809 passed. The two failures are outside this table: identity document types (known) and `invoice-discounts.test.tsx` (table 170, being built in another session) |
| TypeScript, PHPStan on the new and changed PHP, Pint, production build | Passed |
| Browser on a copy of the development database | Added, posted and reversed a payment. Paid and outstanding went 400 / 600 and back to 0 / 1000. Dari reads right to left. No console errors |

The browser check found the back link labelled "Laboratory invoices"; it was fixed to "Supplier invoices".

## Limits

- The whole server test suite was not run for this table.
- PostgreSQL was not run.
- Tests mark goods receipts posted directly. On the development database a bill cannot be approved until table 164 (stock posting) is applied, so no bill can be paid there yet.
- Dari and Pashto wording has not had a native-speaker review.
- The development database was not changed.
- Commit after table 167: `JournalEntries.php`, `AccountBalanceService.php`, `FinancialAccountService.php`, `Permission.php`, `config/permissions.php` and the language files also hold uncommitted lines of other tables.
