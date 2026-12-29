# Table 151 `laboratory_invoices` | Inspection and approval request | 29 December 2026

R2.4 · S07 Dental laboratory lifecycle · Size M · 2 days · **Protected**

**Status: closed.**

Owner, in chat, 29 December 2026: "Accept build", then "Close table 151". Next table on the sheet: 152 `laboratory_case_teeth`.

## Inspection

### New app

| Item | Found |
| --- | --- |
| Migration, model, factory, seeder | none |
| Policy, request, service, controller, route, page | none |
| `laboratory_invoices` in the development database | not present |
| Already refers to it | `DentalLaboratories::CONSUMERS` (table 146) refuses to archive a laboratory that an invoice uses; it expects the column `laboratory_id`, as the sheet does |
| Another session building it | none seen in the session list; none is running |

Nothing is partly built.

### Legacy (`D:\dental\dentalMIS`)

No laboratory invoice table was found. A wider text search found only translation, documentation and page files mentioning laboratories. The legacy app is set to PostgreSQL; that database was not opened.

The two legacy report exports in `D:\dental` have a cost and a paid amount on each laboratory order, with no invoice number, invoice date or currency column. Nothing to map or migrate.

### Needed tables

All three exist in the development database (read-only check, `quick_check` ok). No needed table is missing.

| Table | Rows | Written sign-off (SQLite) |
| --- | --- | --- |
| `clinics` | 2 | 5 December |
| `currencies` | 155 | 7 December |
| `dental_laboratories` | 0 | closed 27 December |

None of these covers PostgreSQL. A browser check needs a copy with test rows.

## Proposed columns

The eight `[proposed]` columns of the sheet, plus three.

| Column | Proposed rule |
| --- | --- |
| `id`, `clinic_id` | fixed |
| `laboratory_id` | required; a laboratory of the same clinic, not archived (an inactive one can still send a late bill) |
| `invoice_no` | the laboratory's own number as typed, 1 to 40 characters |
| `issued_on` | required; not in the future |
| `currency_code` | an active currency when chosen |
| `total_amount` | above 0; no more decimals than the currency allows (refused, not rounded) |
| `status` | `draft`, `approved`, `partly_paid`, `paid`, `void` |
| `created_by`, `created_at` (added) | who entered it and when |
| `approved_by` (added) | set only by Approve, as expenses do |

The v5 catalog differs on lengths and precision; the sheet is followed.

**Change to the sheet's unique rule:** unique `(clinic_id, laboratory_id, invoice_no)` among invoices that are not void, instead of `invoice_no` within the clinic. Each laboratory numbers its own bills, so two can both send "001"; and after voiding a wrong entry the same number must be enterable again.

## Proposed states and buttons

| Button | From | To |
| --- | --- | --- |
| Create invoice | (new) | draft |
| Edit | draft | draft |
| Approve | draft | approved |
| Void (reason required) | draft, approved | void |

- `partly_paid` and `paid` are set only by laboratory payments, a later table. Until it exists the database refuses them.
- An approved invoice cannot be edited: void it and enter a new one. A void invoice is final. Nothing is deleted or archived, drafts included, so there is no `deleted_at`.
- The void reason is kept in the audit record, as for expenses.
- The person who entered an invoice may approve it, as for expenses.

## Proposed access

Clinic-wide permissions, default deny, no role granted: `clinic.laboratory_invoices.view`, `.create`, `.update`, and, beyond the sheet's three, `.approve` and `.void`, so entering a bill and approving it can be given to different people.

## Money

- Approving records the amount as owed to the laboratory. It posts no journal entry and never touches patient invoices.
- **Double cost:** a laboratory bill could also be typed as an expense (a laboratory may be linked to a supplier). The system cannot reliably detect that. The proposed rule is that laboratory bills are entered here only.
- Matching the total to case lines belongs to `laboratory_invoice_items`, a later table. Until then the total is typed from the paper bill and checked against nothing. That table should make Approve require the lines to add up to the total; invoices approved earlier will have no lines.

## Screen and tests

- One clinic page: list and form; search by invoice number; filters for laboratory, status, currency and dates; sorting; pagination; one button per action. English, Dari, Pashto, right to left; validation, empty, loading and access-denied states. No exports.
- Audit: event and field names, amounts and states as expenses record them, never other typed text.
- Tests: the sheet's six, plus unique number per laboratory and reuse after void, frozen approved rows, the separate approve and void permissions, and database guards. Browser check on a copy of the database.
- PostgreSQL gets constraints and guards, untested without a disposable database.

## For the owner to decide

Recommended answer to all: **yes**.

1. Approve the 8 columns with the rules above, plus `created_by`, `created_at` and `approved_by`.
2. Invoice number unique per laboratory among invoices that are not void.
3. Approve the states, buttons and editing rules.
4. Add the separate approve and void permissions.
5. The same person may enter and approve.
6. Laboratory bills are entered here, not as expenses.

Approval covers the build in this folder and on copies of the database. It does not cover a development database write, permission sync, role grant, commit or push.

## Approval

Owner, in chat, 29 December 2026: "Approve as recommended".

## Implementation

Migration (with database guards), status enum, model, factory, opt-in demo seeder, policy, request, service, controller, routes, a clinic page, sidebar entry and Dari/Pashto labels. Five `clinic.laboratory_invoices.*` permissions are defined; none is synced or granted.

Choices made during the build:

- "Not in the future" means not after today in any of the clinic's branches.
- The new Dari and Pashto labels use the words the app already has for an invoice. The status "Void" reuses an existing translation that reads as an action; a native reviewer should look at it.

## Checks

- `tests/Feature/LaboratoryInvoiceTest.php`: 8 tests passed. `tests/frontend/laboratory-invoices.test.tsx`: 6 passed.
- Full server suite (29 December): 2122 tests, 2117 passed, 5 skipped, none failed. An earlier run had 551 errors, all one undefined permission constant while another session was editing the exchange-rate files.
- Full screen suite: 698 passed, 1 failed (`master-data-pages`, identity document type translations; recorded as failing before table 147). Run before the translation wording was aligned; the invoice screen tests were run again after it.
- Pint, PHPStan (table 151 files), `tsc`, lint and the production build passed. PHPStan still reports "literal-string" notices on the migration, as for tables 148 and 149.
- Browser, on a copy of the development database, signed in by a temporary local script without a password: too many decimals refused, create, approve, void with a reason, and Dari right to left; no console errors. Not clicked: filters, pagination and Pashto (covered by tests).
- The development database was not written during the build; see below for the later apply.
- Not run: PostgreSQL. Dari and Pashto need native review.

## Still open, each needing the owner's word

Commit and push. Other sessions have uncommitted changes in some of the same shared files, so a commit must take only this table's lines.

## Development database

Owner, in chat, 29 December 2026: "Back up and apply".

- Backup: `database/backups/database-before-151-laboratory-invoices-20261229-115919.sqlite`, integrity ok.
- Applied only `2026_12_29_100000_create_laboratory_invoices_table`: migrations 189 to 190, tables 184 to 185, 5 triggers, no rows. Integrity ok, no foreign key violations. Permissions (452) and grants (789) unchanged by this step. 15 other migrations stay pending.

Owner, in chat, 29 December 2026: "Sync them". Backup `database/backups/database-before-laboratory-invoice-permission-sync-20261229-115954.sqlite`, integrity ok. The five `clinic.laboratory_invoices.*` permissions were added through the app's catalog service, limited to these five (ids 453 to 457; permissions 452 to 457). Grants unchanged at 789; no role holds them.

Owner, in chat, 29 December 2026: "Grant to clinic admin". Backup `database/backups/database-before-laboratory-invoice-role-grant-20261229-120051.sqlite`, integrity ok. `clinic_admin` granted the five permissions through the app's matrix service, limited to these five (grants 789 to 794), no revocations.
