# Table 132 `payroll_periods` | Step 1 inspection and approval request | 26 December 2026

R2.3 | S10 Finance, journals, payroll and commissions | Size M (working days 217–218) | **Closed 26 December 2026** (status at first inspection: not started).

## Inspection

- **New app:** no `payroll_periods` migration, model, factory, seeder, policy, request, service, controller, route, page, permission or test. The only related items are the `payroll_officer` role (dashboards and `clinic.users.view` only) and a later-table check for `payroll_payments` in `FinancialAccountService`.
- **Legacy (`D:\dental\dentalMIS`):** no payroll period table, migration or model was found, so there are **no legacy fields to list or map**. `database/seeders/RbacSeeder.php` defines `payroll.view`, `create`, `approve`, `pay` and `reverse` and a Payroll Officer role, with no table behind them. `database.sqlite` and `p03_dev.sqlite` have no matching table. No live legacy database was queried.
- **Documents:** the v5.1 data dictionary (S10.02) lists seven columns, all marked Proposed, with the rule "No fixed 20th-day assumption; period and pay date configured". The tracker lists table 132 as not started. `payrolls` (133) is the table that will use it, through `period_id`.
- **Development database (read-only, file hash unchanged):** no `payroll_periods` table. `clinics` and `clinic_legal_entities` hold 2 rows each; both legal entities are registered.

## Dependencies

| Table | Record found | Relevant key |
| --- | --- | --- |
| `clinics` | Owner sign-off, 5 December (`P05-module-review.md`, "P05.01 clinics owner sign-off") | `id` |
| `clinic_legal_entities` | **SQLite acceptance only**, 7 December ([note](table-027-sqlite-acceptance-2026-12-07.md)). PostgreSQL and final acceptance are open. | `UNIQUE (clinic_id, id)` |

`AccountingPeriodTest`, `ClinicLegalEntityTest` and `ClinicTest` passed on in-memory SQLite today: 20 tests, 348 assertions.

## Proposed schema

| Column | Type | Required | Proposed constraint |
| --- | --- | --- | --- |
| `id` | BIGINT identity | Yes | Primary key |
| `clinic_id` | BIGINT | Yes | FK to `clinics.id`; taken from the signed-in clinic, never from the form |
| `legal_entity_id` | BIGINT | Yes | `(clinic_id, legal_entity_id)` to `clinic_legal_entities (clinic_id, id)` |
| `start_date` | DATE | Yes | First day, included |
| `end_date` | DATE | Yes | Last day, included; `end_date >= start_date` |
| `payment_due_on` | DATE | Yes | `payment_due_on >= start_date` |
| `status` | VARCHAR(40) | Yes | `open`, `processing`, `closed`; CHECK and PHP enum; starts `open` |

Additive only:

- Nullable `deleted_at` (SoftDeletes). No `created_at` or `updated_at`; the signed audit log records who and when.
- `UNIQUE (clinic_id, id)`, so `payrolls` can use a composite tenant key.
- Index `(clinic_id, legal_entity_id)`, as the card says. Restrictive foreign keys.
- SQLite triggers: no hard delete, fixed `id` and `clinic_id`, allowed state moves only, fixed dates and entity outside `open`, no overlapping live periods.
- New migration in `database/migrations/finance/`, model, factory, enum and a local-only demo seeder. No existing migration is edited.

## Proposed states and allowed changes

| From | Named action | To |
| --- | --- | --- |
| (new) | Create | `open` |
| `open` | Start processing | `processing` |
| `processing` | Return to open | `open` |
| `processing` | Close | `closed` |
| `closed` | none | final |

Every other move is rejected and audited as a refusal.

| Status | Edit dates and entity | Archive |
| --- | --- | --- |
| `open` | Yes | Yes, if no payroll uses it |
| `processing` | No | No |
| `closed` | No | No |

- **Overlap:** two unarchived periods of one legal entity cannot share a day. Gaps are allowed. Different legal entities are independent.
- **Legal entity:** create, update and restore need a registered entity of the same clinic. An existing period can still be processed and closed after its entity is retired.
- **Configured dates:** the user enters all three dates for each period. Nothing is generated and no 20th-day or month-length rule exists.
- **Restore:** same clinic, registered entity and no overlap, checked again.
- **Until table 133 exists:** nothing creates payrolls, so processing and closing are status changes only. Table 133 must add the rules "return to open and archive are refused once payrolls exist" and "close needs every payroll finished".

## Access, screen and tests

- Permissions `clinic.payroll_periods.view`, `.create`, `.update`, default deny, sensitivity Critical as for accounting periods. `update` also covers the state actions, archive and restore. No role is granted them.
- Access goes through `ClinicManagementAccess`, so only an active clinic administrator of an active clinic can use the screen. **A Payroll Officer cannot.**
- Service with a transaction and a clinic lock, one signed audit event per change, form request validation, every query limited to the signed-in clinic.
- React list and form with search by legal entity name, status filter, date sorting, pagination, English, Dari and Pashto, right-to-left, validation, loading, empty and access-denied states. Dari and Pashto text will need native review.
- Tests from the card, plus overlap, date order, each state move, archive and restore, and the database triggers.
- Checkpoint 21 (Exports): N/A, none requested.

## For the owner to decide

1. **Columns:** confirm the seven definitions, plus `deleted_at` and `UNIQUE (clinic_id, id)`.
2. **States:** approve the moves above. In particular, `closed` is final, with no reopen (accounting periods can be reopened; payroll would not be).
3. **Overlap:** refuse overlapping periods for one legal entity? This would also refuse a separate off-cycle or bonus run on the same dates.
4. **Pay date:** require only `payment_due_on >= start_date`, so payment may fall before the period ends?
5. **Access:** clinic administrator only for now? Letting the Payroll Officer in is a separate access change.
6. **Dependency:** proceed although `clinic_legal_entities` is accepted for SQLite only?

**Recommended:** yes to 1 to 6. This approval would not cover any development database write, role grant or commit.

## Checkpoints

01 Inspect: evidence above, awaiting acceptance. 02 Approve schema: awaiting written approval. 03–20 and 22–24: not started. 21: N/A proposed.

## Approval and implementation | 26 December 2026

The owner replied **"Approve as recommended"**: yes to the six decisions above. This did not approve a development database write, a role grant or a commit.

Built: migration, status enum, model, factory, opt-in demo seeder, policy, form request, service, controller, routes, three permissions, React page, sidebar link, Dari and Pashto text, 10 PHP tests and 6 page tests.

- The database guards are SQLite triggers, as proposed. PostgreSQL gets the table constraints only; its guards are not written.
- A refused state change is audited after the transaction, so the record is kept.
- The page asks for confirmation before closing. The status "Open" is shown as "Open period", because the existing "Open" translation is the verb.

| Check | Result |
| --- | --- |
| `PayrollPeriodTest` | 10 passed, 196 assertions |
| `payroll-periods.test.tsx` | 6 passed |
| Full frontend suite (before the last label change) | 590 passed, 1 failed (`master-data-pages`, identity document types "Translations" button, as recorded for table 131) |
| PHPStan, table 132 and edited PHP files | passed |
| Pint, table 132 files | passed. `bootstrap/app.php` and `HandleInertiaRequests.php` fail, as their committed versions do |
| Full PHP suite (`php artisan test --compact`) | 1932 tests: 1928 passed, 4 skipped, 0 failed. Run on this working tree, which also holds another task's uncommitted changes |
| TypeScript, build | passed |
| Browser, throwaway copy of the development database, Dari | create, start processing, refused overlap and close worked; right to left; no console errors |

Not checked: PostgreSQL, Pashto in a browser, native review of Dari and Pashto text. The development database has not been changed.

## Found outside table 132, not changed

In `app/Services/Finance/AccountingPeriods.php` (table 117), a refused move writes its audit record inside the transaction that the refusal then rolls back, so no record is kept. Confirmed with a temporary test: closing an open period left only the "created" event.

## Build acceptance | 26 December 2026

The owner replied **"Accept build"** after the full suite result. This accepts the build only. It does not approve a commit, a backup or development database write, or a role grant, and table 132 is not closed.

## Development database write | 26 December 2026

The owner replied **"Back up and apply"**.

- Backup: `database/backups/database-before-132-payroll-periods-20261226-084518.sqlite`, 163 tables, integrity `ok`, 0 foreign key errors, SHA-256 `56f2985578b39f59e085bb32a812918f57917bf15df0e3203bc7477063562471`.
- Ran only `database/migrations/finance/2026_12_26_120000_create_payroll_periods_table.php`.
- `permissions:sync --apply` added the three `clinic.payroll_periods.*` permissions; a second preview shows nothing left to add or update.
- After: integrity `ok`, 0 foreign key errors, 164 tables, 8 payroll period triggers, `payroll_periods` empty.
- Row counts changed only in `migrations` (+1), `permissions` (+3), `audit_logs` (+3) and `audit_log_changes` (+9). `role_permissions` is unchanged: no role was granted anything.

Table 132 is not closed. No browser check was made against the development database.

## Closed | 26 December 2026

The owner replied **"Close table 132"**. Table 132 `payroll_periods` is closed. This supersedes the "Checkpoints" paragraph and the "not closed" lines above: 01–20 and 22–24 are accepted, 21 (Exports) is N/A.

Left open, not part of this close: Dari and Pashto text needs native review; Pashto not checked in a browser; no browser check against the development database; PostgreSQL not checked and its guards not written; no role holds the three permissions. Table 133 must add the payroll rules listed under "Proposed states and allowed changes". Next on the sheet: 133 `payrolls`.
