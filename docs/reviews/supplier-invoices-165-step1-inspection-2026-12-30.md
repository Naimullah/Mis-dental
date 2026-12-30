# Table 165 `supplier_invoices` | Inspection, approval and build | 30 December 2026

R2.4 · S08 Purchasing, goods receipt and stock operations · Size M · 2 days · **Protected**

**Status: accepted and closed on 30 December 2026.**

Owner, in chat, 30 December 2026: pasted the sheet, then "Approve as recommended", then "Accept and close 165". Next table on the sheet: 166 `supplier_invoice_items`.

## Inspection

| Item | Found |
| --- | --- |
| Migration, model, service, route, page | none before this build |
| Already referred to it | `Suppliers` refuses to delete a supplier that has invoices |
| Legacy (`D:\dental\dentalMIS`) | a text search found no supplier invoice or payment table |
| Needed tables | `clinics`, `currencies`, `suppliers` are signed off and on the development database |

## Approved decisions

1. The sheet's nine columns with `supplier_id` required, plus `created_by` and `approved_by`.
2. The number is unique per clinic and supplier among invoices that are not void (the sheet says per clinic).
3. A draft can be edited. Draft or approved can be voided with a reason. `partly_paid` and `paid` wait for supplier payments. Nothing is deleted.
4. Approve stays off until table 166 `supplier_invoice_items`.
5. The total is above zero with no more decimals than the currency allows. The date is not in the future. The supplier is not archived.
6. Supplier bills are entered here only, not also as expenses. Nothing posts a journal entry.
7. Clinic-wide permissions `clinic.supplier_invoices.view`, `.create`, `.update`, `.approve`, `.void`; no role granted.
8. One clinic page with search, filters and pagination in English, Dari and Pashto; no exports.

## Built

- Migration `database/migrations/inventory/2026_12_30_100000_create_supplier_invoices_table.php`, with database guards.
- Enum, model, factory, opt-in seeder, policy, request, service, controller, `routes/supplier-invoices.php`.
- Page `resources/js/pages/clinic/supplier-invoices/index.tsx`, sidebar link, translations.
- Tests `tests/Feature/SupplierInvoiceTest.php`, `tests/frontend/supplier-invoices.test.tsx`.

The files follow table 151 `laboratory_invoices`.

## What table 166 must change

- The database guard allows only draft to draft or void. Table 166 needs a migration that opens draft to approved, and the service's `approve` must then check the lines.
- An approved invoice can be voided in the sheet's rules; the guard has no approved row today, so that rule is added with approval.

## Checks

- 17 server tests passed (`SupplierInvoiceTest` and `SupplierTest`).
- All screen tests: 789 of 790 passed; the one failure (identity document types translation) was there before this table.
- 22 server tests passed across supplier invoices, laboratory invoices and the permission catalog.
- Pint and PHPStan passed on the new PHP files; TypeScript and the production build passed.
- Browser check on a copy of the database: an amount with too many decimals refused, a draft saved, Approve disabled with its reason, void with a reason, Dari right to left, no console errors.
- PostgreSQL branch written, not run.

## Not done

At the close, the development database migration, permission sync, role grant, commit and push each still needed the owner's word; they follow below.

## Development database

Owner, 30 December 2026: "Back up and apply". Backup `database/backups/database-before-165-supplier-invoices-20261230-081723.sqlite` (integrity ok). Only the table 165 migration was applied (199 to 200 migrations); integrity ok, no foreign key problems, 0 rows.

Owner, 30 December 2026: "Sync them". Backup `database/backups/database-before-supplier-invoice-permission-sync-20261230-081807.sqlite` (integrity ok). The 5 permissions were added, ids 497 to 501 (496 to 501); role grants stayed at 833.

Owner, 30 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-supplier-invoice-role-grant-20261230-081839.sqlite` (integrity ok). The 5 permissions were granted to `clinic_admin` only (833 to 838 grants), nothing revoked.

Owner, 30 December 2026: "Commit and push 165". The commit carries only this table's files and its own lines in shared files.
