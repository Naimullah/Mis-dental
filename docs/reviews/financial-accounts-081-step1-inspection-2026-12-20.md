# 081 financial_accounts | Step 1 inspection | 20 December 2026

Sheet: R1.7, T07 Finance masters and compensation configuration, size M (2 days, working days 131-132), **mutable** lifecycle (proposed `deleted_at` soft delete, subject to dependency, retention and protected-code checks; restore only after authorization and conflict validation). Needs: clinic_branches, clinic_legal_entities, clinics, currencies. Used later by: patient_payments, account_balances, payroll_payments, expense_payments, journal_entry_lines, financial_transfers and 3 more tables. Next table after this one: 82 payment_methods.

Status: Closed on 21 December 2026. 01 to 24 done (21 N/A).

## Findings

**New app.** No migration, model, route, service, page, factory, seeder, permission, policy or translation for `financial_accounts` (searched app, database, routes, resources, config, tests and lang; the only hits for "financial_account" are the 080 note's "next table" line). It is a first finance table: no finance permission, page or sidebar group exists yet. **Nothing is partly done**, so there is nothing to carry over.

**Legacy app (`D:\dental\dentalMIS`).** No financial account, bank account, cash account or finance table, model, migration or page (searched app, database, docs, lang and resources). Only `clinic_legal_entities` exists there (its field mapping is already recorded in the v5.1 review). Nothing to carry over.

**v5 documentation.** No entry for this table was found in the docs of the new app; I follow the sheet.

**Dependencies (are they signed off?):**

| Needed table | State | Useful for this table |
|---|---|---|
| `clinics` | accepted (SQLite owner acceptance) | `id` |
| `clinic_legal_entities` | built (platform tenant block) but the v5.1 review lists it as **partial; no final sign-off record found** | `UNIQUE (clinic_id, id)`; `registration_status` draft, registered or retired; encrypted tax identifier as a pattern |
| `clinic_branches` | built; the review lists **Step 2 approval, not final acceptance** | `UNIQUE (clinic_id, id)`; nullable `legal_entity_id` (composite FK to the entity), `status`; closed branches |
| `currencies` | closed (reference-data block) | key `code`; `minor_units`, `is_active` |

Patterns already in the app that I would reuse (not rebuild): branch-scoped permissions and routes as for [clinic rooms](../../routes/clinic-rooms.php) (archive and restore, never delete, composite tenant keys, code never reused, a service check instead of a trigger that reads `clinic_branches`); an `encrypted` model cast with a hidden column as for the tax registrations; signed audit with field names only.

## Proposed design

A finance master: the cash boxes, bank accounts and similar accounts of a legal entity (optionally of one branch) that later payments, balances, journals and transfers will point to. This table only describes the account; it holds **no balance, no movement and no secret in clear text**.

### Columns (the sheet's 13, marked [proposed], plus three additive ones)

| Column | Type | Rule |
|---|---|---|
| `id` | BIGINT identity, PK | |
| `clinic_id` | BIGINT, required | FK `clinics.id`; fixed after creation |
| `legal_entity_id` | BIGINT, required | composite FK `(clinic_id, legal_entity_id)` to `clinic_legal_entities`; fixed |
| `branch_id` | BIGINT, optional | composite FK `(clinic_id, branch_id)` to `clinic_branches`; empty means the whole legal entity; fixed |
| `code` | VARCHAR(40), required | unique within the clinic (case-insensitive), uppercase letters, digits, `_` and `-`; never reused, even when archived; fixed |
| `account_name` | VARCHAR(180), required | non-blank text |
| `account_type` | VARCHAR(40), required | proposed set: `cash`, `bank`, `mobile_wallet`, `card_settlement`, `other`; fixed after creation (so later payment rules can rely on it) |
| `currency_code` | CHAR(3), required | FK `currencies.code`; fixed after creation (later balances depend on it) |
| `account_identifier_encrypted` | TEXT, required | the account number, IBAN, wallet or drawer reference, **stored encrypted**; never shown, listed, audited, logged or exported in full |
| `is_default` | BOOLEAN, required | at most one active default per clinic, legal entity, currency and branch (or entity-wide) |
| `allow_negative` | BOOLEAN, required | whether later balances may go below zero (default false) |
| `is_active` | BOOLEAN, required | inactive accounts take no new use; archived implies inactive |
| `created_at` | TIMESTAMPTZ, required | UTC text like the other tables |
| `updated_at`, `deleted_at`, `created_by` (my additive) | | mutable lifecycle and who created it |

Keys and indexes as the sheet: primary key `id`; composite tenant foreign keys for the legal entity and the branch; `UNIQUE (clinic_id, code)` (case-insensitive); indexes on `clinic_id`, `legal_entity_id`, `branch_id`, `currency_code`; `UNIQUE (clinic_id, id)` for the later tables; and a partial unique index for the one default. Created on in-memory SQLite like 064 to 080 (SQLite only; PostgreSQL waiver at close).

**Gaps the sheet leaves open (these need your decisions):**
1. **Who sees an account that belongs to a legal entity and no branch?** The access model is branch-scoped. I would show it in every branch of that legal entity to staff holding the view permission, and let only holders of the matching permission change it (decision 4).
2. **The identifier is a secret.** The sheet says encrypt, never log or export. The screen needs something to show: I would show only a masked tail ("•••• 1234") to holders of a reveal permission, and nothing to everyone else; editing means typing a replacement, never reading the old one (decision 3).
3. **What is frozen?** Clinic, legal entity, branch, code, type and currency identify the account for all later finance tables, so they are fixed. Name, identifier, default, negative-balance and active flags can change (decision 2).
4. **Delete.** "Soft delete" for a finance master: I would archive (set `deleted_at`, force inactive, keep the code), restore only as inactive and only without a conflict; no delete route. Archive is refused while any later table uses the account; those tables do not exist yet, so I would use the rooms approach (check each later table by name when it exists and fail closed on an unknown shape) (decision 5).
5. **Branch and legal entity must agree.** A branch with its own legal entity may carry only accounts of that entity; a closed branch takes no new account. The service enforces both (as for rooms: a trigger reading `clinic_branches` would break later rebuilds of that table) (decision 2).

### Decisions I need from you

1. **Shape.** The sheet's 13 columns plus `updated_at`, `deleted_at`, `created_by`; no balance, no history table (the signed audit records each change, ids and field names only). *Recommended: yes.*
2. **Rules.** Fixed after creation: clinic, legal entity, branch, code, type, currency; changeable: name, identifier, default, negative-balance and active flags. The branch, when set, must be an open branch of the same clinic whose legal entity is the account's; the legal entity must be registered (not draft or retired) for a new account (**to confirm**: a draft entity also allowed?). Currency must be active. At most one active default per clinic, legal entity, currency and branch scope; making an account the default clears the previous one in the same transaction. Code and name text are clinical-free, plain business text. *Recommended: yes; and no draft entities.*
3. **Secret.** The identifier is encrypted with the application key (`encrypted` cast), hidden from serialization, never listed, searched, audited, logged, exported or put in a URL. The detail shows only a masked tail, and only to holders of a separate `reveal` permission. Search covers code and name only. Editing replaces the identifier; the old value is never returned. *Recommended: yes. Alternative: no reveal at all (nobody sees even the tail).*
4. **Permissions** (branch-scoped, default deny): `clinic.financial_accounts.view` (High), `.create`, `.update`, `.archive`, `.restore` (High), `.reveal` (Critical). An entity-wide account is visible and changeable from any branch of its legal entity by holders of the permission at that branch. No role is granted them; the dentist role gets nothing (finance is not clinical). *Recommended: yes. Alternative: entity-wide accounts only through a separate permission.*
5. **Lifecycle.** Archive (inactive first, keeps its code) and restore as inactive after a conflict check (code, default); no delete anywhere; archive refused when any later table uses the account (checked by table name when it exists, fail closed otherwise). *Recommended: yes.*
6. **Audit.** `financial_account.created|updated|archived|restored|revealed`, ids, status and field names only; **never the identifier, not even masked**; a reveal records who looked, not what; an audit failure rolls the write back. *Recommended: yes.*
7. **Screen.** A new page **Financial accounts** under the clinic menu: list with search (code, name), filters (type, currency, status, branch), sort and paging, a form (create, edit), archive and restore buttons, the masked tail with a Reveal button for holders, English, Dari and Pashto text, right to left, and validation, empty, loading and access-denied states. No export (sensitive). *Recommended: yes.*
8. **Later tables.** Balances, payments, journals, transfers and payment methods stay with their own tables; only `UNIQUE (clinic_id, id)` and a `(clinic_id, legal_entity_id, id)` key are left for them. *Recommended: yes.*
9. **Seed and close.** Demo-only seeder (local and testing only): per demo clinic one cash account in AFN (default) and one bank account in USD, with synthetic identifiers; folder `database/migrations/finance/` (new); PostgreSQL waiver at close, as for 064 to 080. *Recommended: yes.*

**Sheet tests (Step 6), to be written:** valid create and update succeeds and is audited; linking another clinic's legal entity, branch or currency is rejected; a duplicate code is rejected; another clinic cannot read or change rows; a user without that branch is denied. I add: the identifier never in audit, list, search or response without reveal; one default per scope; archive and restore rules; fixed fields; each permission opening only its action.

## Step 2 approval recorded on 20 December 2026

The owner replied **"Approve as recommended"**. All nine recommendations are approved as written: (1) the sheet's 13 columns plus updated_at, deleted_at and created_by, no balance, no history table; (2) fixed fields (clinic, legal entity, branch, code, type, currency) and changeable ones (name, identifier, default, negative-balance, active), branch and legal entity must agree, no draft or retired legal entities, active currency, one default per scope; (3) encrypted identifier, never listed, searched, audited, logged or exported, masked tail only for a reveal permission; (4) permissions clinic.financial_accounts.view, .create, .update, .archive, .restore (High) and .reveal (Critical), no role granted, entity-wide accounts visible from every branch of the entity; (5) archive and restore as inactive, no delete, archive refused when a later table uses the account (fail closed); (6) audit financial_account.created|updated|archived|restored|revealed, ids and field names only, never the identifier; (7) new Financial accounts page with search, filters, sort and paging, no export; (8) balances, payments and other later tables left to their own steps; (9) demo-only seeder, new database/migrations/finance folder, PostgreSQL waiver at close. Step 3 has not started and waits for "Start Step 3".

## Step 3 evidence | 21 December 2026

**Built** (additive; nothing existing was rebuilt):
- `database/migrations/finance/2026_12_21_100000_create_financial_accounts_table.php` (new folder). The 13 sheet columns plus `updated_at`, `deleted_at`, `created_by`; composite tenant keys to the legal entity and the branch; `UNIQUE (clinic_id, code)`, `(clinic_id, id)`, `(clinic_id, legal_entity_id, id)`; the four indexes; one active default per clinic, legal entity, currency and branch scope; triggers: fixed identity, archived rows only restorable as inactive, never deleted. The identifier column accepts only an encrypted payload. `down()` refuses with rows. SQLite only.
- `app/Models/Finance/FinancialAccount.php` (encrypted and hidden identifier, soft delete) and `database/factories/Finance/FinancialAccountFactory.php`.
- `database/seeders/Finance/DemoFinancialAccountSeeder.php` (local and testing only; a default AFN cash box and a USD bank account per demo clinic; audited without the identifier), registered in `DemoDataSeeder`.
- `tests/Feature/FinancialAccountSchemaTest.php`.

Rules that read other tables (branch and legal entity agree, entity registered, branch open, currency active, later tables using the account) are left to the Step 4 service; the database does not enforce them.

**Runs:**
- `FinancialAccountSchemaTest`: 8 tests, 154 assertions, pass.
- Full PHP suite: 1542 tests, 1442 passed, 29422 assertions. 96 old-path errors and 4 `AdministratorBaselineTest` failures (43 role permissions found, 42 expected), both known and outside this table.
- Copy of the development database: migrated through 081, permission sync and full demo seed clean; 4 demo accounts, 4 audit rows, identifiers stored encrypted, foreign key check empty; copy deleted; the real database is unchanged.
- Pint clean on my files. PHPStan: no finding on the model, factory, seeder or test; **one finding** on the migration (`DB::unprepared()` expects a literal string). The five 075 to 080 treatment migrations checked give the same finding, so the established pattern was left as it is; earlier notes recorded PHPStan 0, and I have not found what changed.

Proposed for acceptance: 03 Migration, 04 Model, 05 DB integrity.

## Step 3 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 3"**: 03 Migration, 04 Model and 05 DB integrity are accepted on the evidence above, with the PHPStan literal-string finding on record. Step 4 has not started and waits for "Start Step 4".

## Step 4 evidence | 21 December 2026

**Built** (additive):
- Permissions `clinic.financial_accounts.view|create|update|archive|restore` (High) and `.reveal` (Critical), branch-scoped, granted to no role.
- `FinancialAccountPolicy` (view plus the action's own permission), `FinancialAccountService`, `FinancialAccountRequest`, `FinancialAccountController`, `routes/financial-accounts.php` (list, create, update, archive, restore, reveal; no delete; `no-store`), registered in `bootstrap/app.php`; access-denied page for these routes; `account_identifier` is never flashed back.
- List: search on code and name only, filters (status, scope, type, currency), sorting, paging. The identifier is never selected, returned, searched or audited.
- Audit `financial_account.created|updated|archived|restored|revealed` in the same transaction; ids, flags and field names only (no identifier, no account name); an audit failure rolls the write back.

**How I applied the approved rules** (please check):
1. The legal entity and branch are taken from the branch in the address, never from the form. The form chooses "this branch" or "the whole legal entity". So a legal entity with no branch cannot get accounts yet.
2. A branch sees its own accounts and the branch-less accounts of its current legal entity.
3. Reveal is a separate audited POST that returns only the last four characters (only dots when the identifier is shorter than eight).
4. Restore needs a registered legal entity and an active currency; the account comes back inactive.
5. Archive is refused when a table named `patient_payments`, `account_balances`, `payroll_payments`, `expense_payments`, `journal_entry_lines` or `financial_transfers` uses the account, or exists without a `financial_account_id` column. The sheet's other three later tables are unnamed; each of them must add itself when built.

**Runs:**
- `FinancialAccountAccessTest` 10 tests and `FinancialAccountSchemaTest` 8 tests (445 assertions together), pass.
- Full PHP suite: 1552 tests, 1452 passed, 29749 assertions. The same 96 old-path errors and 4 `AdministratorBaselineTest` failures as before.
- Pint clean on the files checked. PHPStan on this step's files: one finding, `bootstrap/app.php:87` refers to `BlockCountryMutationsAndExports`, a class that does not exist (the folder has `BlockCountryExports`). I did not add or change that line.

The page component `clinic/financial-accounts/index` does not exist yet (Step 5); no menu links to it.

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP. 11 to 15 are built on the server and are left for Step 6, when the screen uses them.

## Step 4 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 4"**: 06 Validation, 07 Service, 08 Authorization, 09 Audit and 10 HTTP are accepted on the evidence above, including the five ways the rules were applied and the recorded PHPStan finding. Step 5 has not started and waits for "Start Step 5".

## Step 5 evidence | 21 December 2026

**Built** (additive):
- Page `resources/js/pages/clinic/financial-accounts/index.tsx`: list, search, filters (status, owner, type, currency), sorting, paging, create and edit form, archive (with confirmation) and restore, Reveal per row for holders, empty, loading, validation, refusal and no-registered-entity states, right to left. No export.
- The identifier is never filled into the form; editing replaces it or leaves it empty, and it is cleared when the form closes. Reveal calls the server only on a click and shows the masked end.
- Menu link "Financial accounts" for holders of the view permission (`financialAccountsView` in `HandleInertiaRequests`, `global.d.ts`, `app-sidebar.tsx`).
- `lang/fa-AF.json` and `lang/ps-AF.json`: 37 missing strings added to each, screen and server messages of this table. **Machine drafted; native review needed.**
- `tests/frontend/financial-accounts.test.tsx` (9 tests); one assertion added to `FinancialAccountAccessTest`.

**Runs:**
- The 9 page tests pass, including a check that every label and message of this screen has Dari and Pashto text.
- Full Vitest: 80 files, 382 tests pass. `tsc --noEmit` clean. `npm run build` wrote a manifest containing the page.
- Full PHP suite: 1553 tests, 1453 passed, 29766 assertions; the same 96 old-path errors and 4 `AdministratorBaselineTest` failures.
- Pint and PHPStan clean on `HandleInertiaRequests` and the access test.

Not verified: the screen in a real browser, the right-to-left layout by eye, and the Dari and Pashto wording.

Proposed for acceptance: 16 React UI, 20 Localization. 11 to 15, 17 to 19 and 21 to 23 are for Step 6.

## Step 5 acceptance recorded on 21 December 2026

The owner replied **"Accept Step 5"**: 16 React UI and 20 Localization are accepted on the evidence above, with the screen not checked in a real browser and the Dari and Pashto text awaiting native review. Step 6 has not started and waits for "Start Step 6".

## Step 6 evidence | 21 December 2026

**Sheet tests mapped to passing tests** (`Access` = `FinancialAccountAccessTest`, `Schema` = `FinancialAccountSchemaTest`):
| Sheet test | Passing test |
|---|---|
| Valid create and update succeeds and is audited | Access `..._create_and_update_succeed_are_audited_and_never_expose_the_identifier` |
| Linking another clinic's record is rejected | Access `..._bad_input_foreign_records_and_duplicate_codes_are_rejected` (legal entity, branch, clinic, creator ids are refused; currency must be active) and Schema `..._parents_are_restrictive_and_tenant_safe` |
| Duplicate code is rejected | Access `..._bad_input_...` (also in another letter case) and Schema `..._field_bounds_and_code_uniqueness_within_the_clinic` |
| Another clinic cannot read or change rows | Access `..._another_clinic_and_a_user_without_the_branch_are_denied` |
| A user without that branch is denied | the same test; `..._entity_and_branch_rules` (a sibling branch cannot see or change a branch account) |

**Added beyond the sheet:** identifier encrypted, hidden, never in list, page, audit or flashed input; reveal masked and audited; one default per scope; each permission opens only its action; archive and restore rules; audit failure rolls back; search, filters, sorting and paging; demo seeder; 9 screen tests.

**Runs (this step, no code changed since Step 5):** Schema 8 tests (154 assertions), Access 10 (293), page Vitest file 9; all pass. Last full PHP suite: 1553 tests, 1453 passed, 29766 assertions; 96 old-path errors and 4 `AdministratorBaselineTest` failures, none in this table. Full Vitest 80 files, 382 tests; `tsc` clean; build ok.

**Checkpoint proposals, by evidence:**
- **11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination:** server list with search on code and name, filters (status, owner, type, currency), four sort columns with direction, 10 to 100 rows a page; used by the screen; tested in Access `..._search_filters_sorting_and_pagination` and the page tests.
- **17 Create, 18 Update:** built in service, HTTP and screen, audited and tested.
- **19 Delete / restore:** done as archive and restore (approved decision 5): inactive first, code kept, restored inactive, no hard delete (the database refuses it).
- **21 Exports: N/A (needs your "Confirm N/A").** Reason: the sheet lists no export, the column is sensitive ("never log or export"), and approved decision 7 has none.
- **22 Automated tests:** the list above.
- **23 Acceptance tests:** all five sheet tests pass.
- **24 Close:** Step 7.

Not verified: the screen in a real browser; right-to-left layout by eye; Dari and Pashto wording; PostgreSQL (waiver at close). Open: the PHPStan literal-string finding on the migration and the missing `BlockCountryMutationsAndExports` class referenced in `bootstrap/app.php` (not changed by this table).

## Step 6 acceptance recorded on 21 December 2026

The owner replied **"Confirm N/A and accept"**: 21 Exports is N/A for the reason written above, and 11 to 15, 17 to 19, 22 and 23 are accepted on the evidence above. Open and carried to close: PostgreSQL waiver, native review of Dari and Pashto, no real-browser check, the PHPStan finding on the migration and the missing middleware class. Step 7 (close, 24) has not started and waits for "Approve and close".

## Close recorded on 21 December 2026

The owner replied **"Approve and close"**. Table 081 `financial_accounts` is closed: checkpoints 01 to 24 are done (21 N/A). **PostgreSQL waiver:** the migration and triggers are SQLite only and refuse other databases; a PostgreSQL port was not built or run, recorded as the owner's decision (as for 064 to 080).

**Carried forward, not closed by this table:**
- The real development database still lacks migrations 062 to 081, the permission sync, the role sync and the demo seeders (backup and the owner's word first). No role holds any `clinic.financial_accounts.*` permission yet.
- A legal entity with no branch cannot get accounts yet. Later tables beyond the six checked by name must add themselves to the archive check when built.
- PHPStan reports a literal-string finding on this migration (the same pattern as the treatment migrations).
- `bootstrap/app.php` refers to the missing class `BlockCountryMutationsAndExports`.
- Native review of Dari and Pashto text; no real-browser check of the 075 to 081 screens.
- Final sign-off of `clinic_legal_entities`, `clinic_branches`, `teeth` and `clinic_services` is not on record.
- The 96 old-path test errors and the 4 `AdministratorBaselineTest` failures; tables 060 and 062 stay open on PostgreSQL.

Table 82 `payment_methods` is not opened and waits for "Open 82".

## Questions for the owner (step 2)

1. Approve the sheet's 13 columns plus `updated_at`, `deleted_at`, `created_by`? (1)
2. Approve the fixed and changeable fields and the entity, branch and currency rules, and confirm draft legal entities are **not** allowed? (2)
3. Approve the encrypted identifier with a masked tail only for a `reveal` permission? (3)
4. Approve the six permissions and entity-wide account visibility? (4)
5. Approve archive and restore (no delete) with the fail-closed dependency check? (5)
6. Approve the audit events with no identifier at all? (6)
7. Approve the new Financial accounts page and no export? (7)
8. Approve leaving balances, payments and the other later tables to their own steps? (8)
9. Approve the demo-only seeder, the new `finance` folder and the PostgreSQL waiver at close? (9)

Reply "Approve as recommended" or give changes. Nothing is built until you approve.

## Acceptance tracker

Mark each applicable checkpoint only after evidence and owner acceptance. N/A requires a reason.

[x] 01 Inspect | [x] 02 Approve schema | [x] 03 Migration | [x] 04 Model
[x] 05 DB integrity | [x] 06 Validation | [x] 07 Service | [x] 08 Authorization
[x] 09 Audit | [x] 10 HTTP | [x] 11 Listing | [x] 12 Search
[x] 13 Sorting | [x] 14 Filtering | [x] 15 Pagination | [x] 16 React UI
[x] 17 Create | [x] 18 Update | [x] 19 Delete / restore | [x] 20 Localization
[x] 21 Exports (N/A) | [x] 22 Automated tests | [x] 23 Acceptance tests | [x] 24 Close
