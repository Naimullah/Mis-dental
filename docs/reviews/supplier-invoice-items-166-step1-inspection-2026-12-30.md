# Table 166 `supplier_invoice_items` | Inspection, approval and build | 30 December 2026

R2.4 · S08 Purchasing, goods receipt and stock operations · Size M · 2 days · **Protected**

**Status: accepted and closed on 30 December 2026.**

Owner, in chat, 30 December 2026: pasted the sheet, then "Approve as recommended", then "Accept and close 166". Next table on the sheet: 167 `laboratory_payments`.

## Inspection

| Item | Found |
| --- | --- |
| Migration, model, service, route, page | none before this build |
| Legacy (`D:\dental\dentalMIS`) | a text search found no supplier invoice table |
| Needed tables | `clinics`, `inventory_items`, `goods_receipt_items`, `supplier_invoices` are signed off |
| Receipt posting | built under table 164, not accepted or applied to the development database |

## Approved decisions

1. The sheet's eight columns. `item_id` is copied from the receipt line.
2. A line bills a receipt line of the invoice's supplier, in the purchase order's currency, on a receipt that is not reversed.
3. Draft receipts can be added; approval requires every receipt to be posted.
4. Invoices that are not void never bill more than was received. One line per receipt line on each invoice.
5. The unit price starts from the order price and can be changed, up to 4 decimals. The line amount is rounded half up to the currency.
6. Approval needs at least one line, and lines that add up to the total. No tax, freight or discount lines. An approved invoice can be voided.
7. Lines change only on a draft invoice, with an audit record. The supplier and currency are locked while lines exist.
8. A receipt line on a non-void invoice is not edited or removed; once billed it is never removed.
9. Clinic-wide permissions `clinic.supplier_invoice_items.view`, `.create`, `.update`; no role granted.
10. A lines page per invoice, with search and pagination in English, Dari and Pashto.

## Built

- Migration `database/migrations/inventory/2026_12_30_140000_create_supplier_invoice_items_table.php`: the table, its guards, and a new change guard on `supplier_invoices` that opens approval.
- Model, factory, opt-in seeder, policy, request, service, controller, routes in `routes/supplier-invoices.php`.
- Page `resources/js/pages/clinic/supplier-invoices/items.tsx`; the invoice page now has "Invoice lines" and a working Approve button.
- Changed: `SupplierInvoices` (approval, locked supplier and currency), `GoodsReceiptItems` (table 159, billed lines).
- Tests `tests/Feature/SupplierInvoiceItemTest.php`, `tests/frontend/supplier-invoice-items.test.tsx`; the invoice screen test updated.

## Checks

- Server tests passed: 11 for this table, 8 for supplier invoices, 7 for receipt lines.
- All screen tests: 794 of 795 passed; the one failure (identity document types translation) was there before this table.
- Screen tests for both invoice pages passed (11).
- Pint, PHPStan, TypeScript and the production build passed.
- Browser check on a copy of the database: billing 11 of 10 refused; line of 6 saved; approval refused while the receipt was a draft; approved after the receipt was marked posted on the copy; Dari right to left; no console errors.
- The tests and the browser check mark a receipt posted directly. Approval has not been exercised through table 164's posting.
- PostgreSQL branch written, not run.

## For table 164

Reversing a posted receipt is not blocked when an approved supplier invoice bills it. That rule belongs to receipt reversal.

## Not done

At the close, the development database migration, permission sync, role grant, commit and push each still needed the owner's word; they follow below.

## Development database

Owner, 30 December 2026: "Back up and apply". Backup `database/backups/database-before-166-supplier-invoice-items-20261230-083902.sqlite` (integrity ok). Only the table 166 migration was applied (200 to 201 migrations); integrity ok, no foreign key problems, 0 rows.

Owner, 30 December 2026: "Sync them". Backup `database/backups/database-before-supplier-invoice-item-permission-sync-20261230-083934.sqlite` (integrity ok). The 3 permissions were added (501 to 504); role grants stayed at 838.

Owner, 30 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-supplier-invoice-item-role-grant-20261230-084000.sqlite` (integrity ok). The 3 permissions were granted to `clinic_admin` only (838 to 841 grants), nothing revoked.

Owner, 30 December 2026: "Commit and push 166". The commit carries this table's files, its changes to tables 159 and 165, and its own lines in shared files.
