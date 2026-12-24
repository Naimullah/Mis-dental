# 092 identity_document_types | Step 1 inspection and Step 2 proposal | 22 December 2026

Sheet: R2.1, P01 Global countries, currencies, locale & jurisdiction catalog, size S. Needs: countries. Used later by: identity_document_type_translations, patient_identity_documents. Lifecycle MUTABLE (sheet proposes `deleted_at` + SoftDeletes, subject to dependency, retention and protected-code checks). Next table in the sheet: 093 public_holidays.

Status: Step 1 done (read-only, nothing changed except this note). Waiting for the owner's written approval of Step 2. No migration, model or code has been written.

## Step 2 owner approval recorded

The owner replied **"Approve as recommended step 3"** in the main chat, approving all 16 decisions as proposed and asking for Step 3. (An earlier "Approve as recommended" was relayed by another session and was correctly not accepted by the 092 session; this approval was typed by the owner in the chat that built Step 3.) Checkpoint 02 is ticked. Step 3 below was built in that chat, not in the 092 session.

## Findings

**The table already exists in the new app, and so do both tables that use it.** It is P01.08 in the P01 module review ("Not accepted", 10 of 13 checkpoints verified at that time), built before the table-by-table workflow. Step 3 is therefore a small additive hardening, not a build.

| Part | State found |
| --- | --- |
| Migration `reference-data/2026_11_22_000009_create_identity_document_types_table.php` | `id` (auto-increment), `country_code` CHAR(2) FK to `countries.iso2` (restrict on update and delete), `code` VARCHAR(40), `name` VARCHAR(120), `optional_format_regex` VARCHAR(200) null, `is_active` BOOLEAN default true. Keys: **unique (`country_code`, `code`)**, unique (`country_code`, `id`) (target of the patient document foreign key), index (`country_code`, `is_active`). No timestamps, **no `deleted_at`**, **no CHECK or trigger** of any kind (code format, blank name, regex length, flag 0/1, immutable keys, no delete) |
| Model `App\Models\IdentityDocumentTypes\IdentityDocumentType` | Fillable `name`, `optional_format_regex`, `is_active`; `country_code` and `code` are set-once (throws on change), boolean cast, `country()`, `active` and `selectable($country)` scopes, `accepts($number)` (empty number always accepted). **No factory.** Not SoftDeletes |
| Request / rules | `IdentityDocumentTypeRequest` and trait `IdentityDocumentTypeValidationRules`: code `^[A-Z][A-Z0-9_-]{0,39}$` (upper case required, not converted), unique per country, name 120 with `SafeText`, update refuses `country_code`, `code` and `is_active` |
| Pattern safety `App\Support\SafeDocumentPattern` | Already a restricted-subset checker: max 200, UTF-8, no control characters, no backreferences, lookarounds, named groups, flags, anchors, lazy or possessive quantifiers, repeat counts at most 50, nested-repeat shapes refused, must compile and survive 300-character probe inputs with a low backtrack limit; always applied as whole-value match |
| Service `IdentityDocumentTypeService` | create, update (name and pattern only), activate, deactivate; one transaction, row lock, duplicate race turned into a validation error. **No delete exists** by design |
| Routes / controller | `routes/identity-document-types.php` under `platform/master-data/identity-document-types`: index (country must be chosen first), store, update, status, translations, XLSX and PDF export. Middleware `can:manage-master-data` |
| Access | Gate `manage-master-data`: the owner, a role holding `platform.master_data.manage`, **or any active platform user while `MASTER_DATA_OPEN_ACCESS` is on locally** (off by default, never in production). No view, create or update permission and no policy (P01 review T-03) |
| Audit | `MasterDataAudit`: `identity_document_type.created|updated|activated|deactivated` signed, in the same transaction, actor and id only, **no field names or before/after** (P01 review T-04). Translation writes are audited elsewhere |
| Page | `pages/platform/master-data/identity-document-types/index.tsx` plus `components/identity-document-types/document-type-form-dialog.tsx`: country picker first, then list, search, sort, status filter, paging, create/edit dialog, activate/deactivate, translations dialog, export buttons. Dari and Pashto keys exist (e.g. "Identity document types", "No identity document is ever required to register a patient."). **No frontend test** for this page |
| Seeder `Reference/IdentityDocumentTypeSeeder` | Afghanistan only: `TAZKIRA`, `PASSPORT`, `DRIVING_LICENSE`, with en, fa-AF and ps-AF names, `insertOrIgnore`. Only run through `ReferenceDataSeeder` (not `DatabaseSeeder`). **Not audited, not gated to local/testing, not transactional per audit** |
| Tests | `IdentityDocumentTypeSchemaTest`, `ServiceTest`, `HttpTest`, `TranslationTest`, `MasterDataAuditTest`, `ReferenceTranslationAcceptanceTest`: run today with the filter `IdentityDocumentType\|MasterDataAuditTest`: **34 pass, 313 assertions**. Covered: duplicate code per country, immutable keys, unsafe patterns, empty number accepted, no "required" column, create/update/status over HTTP |
| Development database | 3 rows (AF: TAZKIRA, PASSPORT, DRIVING_LICENSE), 9 translations, no audit rows for them (seeded before audit), `patient_identity_documents` table **not yet present** in the real database (its migration `patients/2026_12_21_170000_add_patient_history_and_registry.php` has not been applied there) |

**Later tables that already reference it (so they constrain what we may change):**

- `identity_document_type_translations` (table 093-area, P02.04): FK `document_type_id` to `id`, restrict; `deleted_at` on translations; its own 091-style note and tests exist.
- `patient_identity_documents` (S01): `FOREIGN KEY (issuing_country_code, document_type_id) REFERENCES identity_document_types(country_code, id)`; this is why the extra unique (`country_code`, `id`) must stay. `PatientRegistry` only accepts an **active** type and copies its country; **it never calls `accepts()`, so the format pattern is not checked against the number yet** (finding 6).
- Creating a patient has no document input at all: `PatientService` and the patient requests never mention documents; documents are a separate optional action (`clinic.patient_identity_documents.manage`). The "no document mandatory" rule is true today but is only tested for the `accepts()` helper and the absence of a "required" column, not for the patient create path.

**Legacy app (`D:\dental\dentalMIS`).** A matching table exists: migration `2026_10_25_043658_create_identity_document_types_table.php`, present in `database/p03_dev.sqlite` (0 rows; `database/database.sqlite` is empty). Fields: `id` auto-increment PK; `country_code` VARCHAR(2) not null, FK to `countries.iso2` (restrict on delete); `code` VARCHAR(40) not null; `name` VARCHAR(120) not null; `optional_format_regex` VARCHAR(200) null; `is_active` BOOLEAN not null default 1. Key: **unique (`country_code`, `code`)** (`identity_doc_country_code_unique`); no other index, no soft delete, no CHECK. Legacy also had a model, a policy (view, create, update, deactivate, reactivate mapped to `identity_document_types.*` permissions, platform users only), a Form Request (upper-cases country and code, code `^[A-Z0-9][A-Z0-9_-]*$`), a translation table and a delete route that deactivated instead of deleting. The new table has the same six fields and the same per-country unique key.

**Sign-off of what it needs:**

| Table | State on record |
| --- | --- |
| countries | `iso2` CHAR(2) is the primary key, `iso3` nullable unique; 249 countries, all active, in the development database. SQLite verification complete and owner approval of the retained design recorded; the 5.1 inspection still lists final owner acceptance as awaiting and no separate closing record exists. Same position as for 089 and 091, which were built on it |
| locales (for translations) | Accepted as it is, SQLite only |

## Where it differs from the sheet

1. **Unique code.** The sheet says "unique code"; the table (and legacy) is unique per (`country_code`, `code`). A global unique code would block "PASSPORT" in a second country. Recommended: keep per-country (decision 2).
2. **No soft delete.** The sheet proposes `deleted_at`; the table uses `is_active` and has no delete path. The dependent patient documents are sensitive evidence that must never lose their type (decision 4).
3. **Indexes.** The sheet lists "index `country_code`"; covered by the leading column of the unique and selection indexes. Two additive indexes exist beyond the sheet (`country_id` unique, selection index); the first is required by `patient_identity_documents`.
4. **No database checks:** nothing in the database stops a lower-case or malformed `code`, a blank `name`, an over-long or unsafe `optional_format_regex`, a flag other than 0/1, a changed `country_code`/`code`, or a direct `DELETE` (only the foreign keys protect used rows). Application rules only.
5. **No policy or permissions** (view, create, update); coarse `manage-master-data` that the local open-access switch can widen. Since 089 that switch no longer opens platform catalog links.
6. **Pattern is never applied to a patient document number** by `PatientRegistry` (belongs to table `patient_identity_documents`, but the pattern's contract is decided here).
7. **Audit lacks field names and before/after** (newer audit trail supports it).
8. **No factory; seeder not audited or gated; no tests for `SafeDocumentPattern` itself** (it is only reached through the service tests); no frontend test; exports exist though the sheet lists none.
9. **PostgreSQL has not been run** and there is no approved disposable PostgreSQL database.

## Proposed design (needs your approval)

**Columns stay as they are** (the six of the sheet). No new columns; `deleted_at` is not added (decision 4). Additive work only, no table rebuild.

**Decisions**

1. **Code format.** Keep upper case only, 1 to 40 characters, `[A-Z][A-Z0-9_-]{0,39}`, trimmed, not auto-converted (a lower-case code is refused with a clear message); never changeable after creation. Name: trimmed, `SafeText`, 1 to 120 characters, Unicode allowed, editable and audited.
2. **Unique key.** Keep unique (`country_code`, `code`); the sheet's "unique code" is read as unique within the country. `country_code` is set at creation, must exist, never changes.
3. **Country foreign key** stays restrictive on update and delete (a country with document types cannot be removed or re-keyed). The additive migration adds a refusal of any change to `id`, `country_code` or `code` and any `DELETE` of a type row (trigger on SQLite, trigger or constraint on PostgreSQL), plus CHECKs (SQLite: triggers) for: code format, non-blank name, `optional_format_regex` null or 1 to 200 characters, `is_active` real 0/1. The database does not run the regex dialect (only the application does, decision 5).
4. **Lifecycle: active flag, not soft delete.** Types are never deleted; they are deactivated and reactivated. Reason: patient documents point to them through a composite key and must keep their type for retention; a soft-deleted row would hide a type that records still depend on. Proposed: checkpoint 19 Delete / restore = **deactivate and reactivate** (done, not N/A), the sheet's `deleted_at` proposal approved as **not used**. Deactivating a type that already has patient documents is allowed (existing documents keep it; new documents cannot pick it) and is audited; reactivation needs the update permission and validates the country is active (see decision 7). Alternative: add `deleted_at` anyway.
5. **`optional_format_regex` safety.** Keep `SafeDocumentPattern` as the single contract: dialect = the restricted subset documented in that class (literals, classes, `\d`, `\w`, escaped specials, groups, alternation, `? * + {n,m}` with n, m up to 50), always a whole-value match, same meaning in PHP and JavaScript; at most 200 characters, must compile, nested-repeat shapes and anything else refused, validated server-side on every write and **again before use** (`accepts()` already re-checks); never run against input longer than the number limit (to be set at the patient table; proposal here: 60 characters, refused beyond). Tests to add: a dedicated unit test of accepted and refused patterns (including the classic `(a+)+`, `(a|aa)+`, `(a*)*`, huge repeat counts, 201 characters, control characters, Unicode), a timing bound on long hostile input, and a PHP-versus-JavaScript equivalence list. Pattern edits are not retroactive (existing documents are not re-validated).
6. **Pattern use on patient documents** is **not built here**. Recorded as a requirement for `patient_identity_documents`: the registry must call `accepts()` and refuse a number that does not match, still never requiring a document. Proposed: I open a follow-up card for that table and do not touch `PatientRegistry` in 092.
7. **Dependency guard (fail closed, like 054 and 062).** Because there is no delete, the guard protects the changes that can hurt later tables: refuse a change of `id`, `country_code`, `code` (decision 3); refuse reactivating a type whose country is inactive; no delete route, no soft delete. A service method `inUse()` that counts `patient_identity_documents` and translations is added only for the audit note and the screen ("N documents use this type"); if the later table cannot be queried (missing or error) it reports unknown and the screen warns rather than assuming zero. The restrictive foreign keys remain the final guard.
8. **Permissions** (platform scope, default deny, no role holds them, owner or role grant only, the open-access switch never applies, as 089 and 090): `platform.identity_document_types.view` (medium), `create` (high), `update` (high, also covers deactivate and reactivate). Archive and restore are not added (no archive). Exports follow `view` (no separate permission); the sheet lists none, so alternative: mark exports N/A and remove the two routes. Translations keep `manage-reference-translations`. Add `IdentityDocumentTypePolicy` and replace `can:manage-master-data` on the routes; note that, as in 089, the local open-access switch **no longer opens this page**.
9. **Audit** (through the signed audit trail, same transaction, rolled back if the write fails): events `identity_document_type.created|updated|activated|deactivated` with ids and codes; changes list field names, and before/after only for `is_active`; name and pattern record that they changed, not their values. Never any document number or patient data (none touches this table). Refused writes recorded as now.
10. **No document is mandatory to create a patient.** Enforced by design: no "required" flag, no patient-create input for documents, no foreign key from `patients`. Proposed to document it in the model docblock (already there) and in the migration, and to add two tests: creating a patient through the create path with no documents succeeds and has no document row, and a fixture of this table with zero types does not block patient creation.
11. **Seed data.** Rewrite `IdentityDocumentTypeSeeder` to be idempotent (skips existing country and code, never overwrites a changed name or flag), one transaction, a signed console audit entry per inserted type, rolls back when the audit write fails, and runs only locally, in testing or when master data seeding is explicitly requested (like the other catalog seeders); the three Afghan types and their en, fa-AF and ps-AF names stay (Dari and Pashto names are machine-drafted, need native review). **No other country gets invented types**; an optional alternative is a generic `PASSPORT` for each active country (standard document, no regex). No regexes are shipped (real formats not verified). The 3 development rows stay as they are (not re-seeded).
12. **Factory:** `IdentityDocumentTypeFactory` (country, unique code, name, no pattern, active) for tests and demo data.
13. **Screen:** keep the existing page; add the tests and checks that are missing: loading, empty, validation, access denied and read-only viewer states, Dari and Pashto in right to left, the "N documents use this type" hint; no new page. Stays country-first (list needs a country) with an "all countries" option **not** added, to keep the list small.
14. **Tests (Step 6):** valid create and update succeed and are audited with field names; duplicate code in the same country is refused (HTTP, service and database); same code in another country is accepted; the database refuses bad code, blank name, bad flag, key change, delete; policy default deny per permission; seeder idempotent, audited, rolls back on audit failure; pattern unit tests (decision 5); patient create without documents (decision 10).
15. **PostgreSQL.** The rule test (Step 6) needs an approved disposable PostgreSQL database; none exists on this machine. As with 060 and 062, **table 092 stays open for that one test** while everything else can be accepted on SQLite. The PostgreSQL branch of the new migration is written like the other catalog guards and flagged untested.
16. **Proceed although Countries has no separate closing record** (as for 089, 090 and 091).

## Step 3 evidence | 22 December 2026

- **Migration** [protect_identity_document_types](../../database/migrations/reference-data/2026_12_22_210000_protect_identity_document_types.php): no column changes and no `deleted_at` (decision 4). SQLite triggers, the same style as country_locales and administrative_areas: code 1 to 40 characters, upper case letter first, then upper case letters, digits, `_` or `-`; country code two upper case letters; name 1 to 120 characters after trimming, no tab or line break; optional pattern null or 1 to 200 characters; no NUL byte in code, name or pattern; flag a real 0 or 1; id, country and code fixed; no delete; no replace (a replacement attempt shows as a duplicate key); an inactive type cannot be reactivated while its country is inactive (deactivating is always allowed). `down()` drops the triggers. Unique (country, code), unique (country, id), the country foreign key and the selection index are unchanged.
- **Not written: the PostgreSQL branch.** The migration returns on other drivers, like the other catalog guards. The PostgreSQL rule test needs an approved disposable database, so it stays untested.
- **Factory** [IdentityDocumentTypeFactory](../../database/factories/IdentityDocumentTypes/IdentityDocumentTypeFactory.php) (synthetic unique codes and names, no pattern; `forCountry`, `inactive`, `withPattern`), model uses it.
- **Seeder** [IdentityDocumentTypeSeeder](../../database/seeders/Reference/IdentityDocumentTypeSeeder.php) rewritten: Afghanistan's three types and their English, Dari and Pashto names only, no patterns, no other country. Idempotent: an existing country and code is untouched (a renamed or deactivated type and a removed translation are not put back); one signed console audit per inserted type, no names in it; the batch rolls back if audit storage fails. **Behaviour change for you to confirm:** it runs only in local and testing; in any other environment it does nothing and prints a warning, so a full reference seed in production no longer loads these three types (decision 11 said "local, testing or explicitly requested"; there is no reliable way to detect "explicitly", so I chose the safe side).
- **Tests** [IdentityDocumentTypeGuardTest](../../tests/Feature/IdentityDocumentTypeGuardTest.php), 8 tests, 90 assertions: guard replay; bounds on code, name, pattern, flag and country (including NUL); fixed identity, no delete, no replace; code unique per country and not globally; reactivation in an inactive country; factory and the set-once guard; seeder idempotence, audit without text, edits preserved; rollback on failed audit and no action in production. With the older document type, audit and translation tests: 72 tests, 615 assertions pass. Pint and PHPStan pass on the new and changed files.
- **Seeder on a copy of the development database** (pending migrations applied to the copy only): the 3 existing Afghan types were left as they are, nothing was added (0 audits, as intended for rows that already exist), the 6 guards were present, a delete was refused; the copy was deleted. The real development database is unchanged: the guards are not applied there.
- **Full PHP suite:** started; the result is recorded below once it finishes.
- **Not done in Step 3 (belongs to later steps):** policy and the three platform permissions, audit field names, dependency hint, pattern unit tests, patient-create test, screen tests, exports decision.

## Step 3 acceptance recorded on 22 December 2026

The owner replied **"accept step 3"** in the 092 session: 03 Migration, 04 Model and 05 DB integrity are accepted on the Step 3 evidence above, with the PostgreSQL branch not written and untested (the table stays open for that rule test) and the seeder limited to local and testing. Step 4 has not started.

## Step 4 evidence | 22 December 2026

The owner replied **"Start Step 4"**. Built (no column or table change, nothing written to the real development database):

- **Permissions** `platform.identity_document_types.view` (medium), `create` and `update` (high) in `Permission.php` and `config/permissions.php`; gates for the platform owner or a role grant. The open-access switch never applies, no role holds them. `update` also covers deactivate and reactivate (no archive, no delete). Exports follow `view`; translations keep `manage-reference-translations` plus view.
- **`IdentityDocumentTypePolicy`**: every action needs the view permission plus its own, active platform accounts only; default deny. Used by routes (`can:` middleware), `IdentityDocumentTypeRequest::authorize`, and the controller (index, status, exports, translations). Routes: view for the whole group, create for store, update for update and status.
- **Audit** through the signed trail in the same transaction (rolls back on failure): `created`, `updated`, `activated`, `deactivated` with the field names that changed, and before and after only for `is_active`. Name and pattern record `changed`, never the text; no code, name or pattern in the audit changes. `MasterDataAudit::save()` gained an optional `$changes` argument (Pint also normalised braces in that shared file).
- **Reactivation** in an inactive country is refused with a message (the database trigger from Step 3 stays as the last guard).
- **Usage hint:** `documentCounts()` returns the number of patient documents per type; it returns **unknown (null), never zero,** when the patient documents table cannot be read. The list rows carry `documents_count`; the page shows "N patient documents use this type" or "Usage unknown" under the status.
- **Screen (minimal, the rest is Step 5):** page props `abilities`; Add, Edit, Activate and Deactivate buttons follow create and update; sidebar item "Identity document types" now follows `viewIdentityDocumentTypes` instead of the coarse master-data flag; forbidden page for the route group in `bootstrap/app.php`. Dari and Pashto strings for the two new labels (machine drafted, need native review).
- **Behaviour change to know about:** the local master-data open-access switch **no longer opens** this page or its writes; the owner or a role grant is needed, as for country languages.
- **Seed data:** unchanged from Step 3.

**Tests:** new `IdentityDocumentTypeAccessTest` (9 tests, 90 assertions): view plus own permission per action and default deny (all 6 routes), owner passes while the switch, a clinic account and an inactive account do not, page abilities and sidebar flag, usage counts and unknown, audit field names and no text, signed and verified, rollback of create, edit and status when the audit fails, reactivation in an inactive country and per-country duplicates, **patient registered with no document and with zero document types**. New `SafeDocumentPatternTest` (4 tests) and a Vitest equivalence test (8 tests) share `tests/fixtures/document-patterns.json`: 8 safe patterns with matches and misses (whole value only, Dari text, character classes, alternation), 40 refused patterns (nested repeats, anchors, backreferences, lookarounds, flags, unsupported escapes, repeat counts, lazy and possessive, unbalanced, empty, NUL, tab), length in characters and invalid UTF-8, long hostile input under 2 seconds. Updated: `IdentityDocumentTypeHttpTest` (owner login, the switch is refused, `documents_count`) and `app-sidebar.test.tsx` (the identity link needs its own flag). Filtered PHP tests (document types, audit, translations, pattern): **129 pass, 902 assertions**. Full Vitest: 90 files, 460 tests pass. `tsc --noEmit` clean. Pint, Prettier and PHPStan pass on my files (shared files Pint touched: `MasterDataAudit.php`).

**Full PHP suite:** 1712 tests, 1617 passed, 3 skipped; the only problems are the 88 old-path errors and the 4 known `AdministratorBaselineTest` failures. No other failure.

**Copy of the development database** (a copy in the temporary scratchpad folder): migrate, permission sync and the seeder ran clean; the 3 existing Afghan types stayed, the 3 permissions were added, a delete was refused. The real development database was checked afterwards: no new permissions and no new triggers, so it is unchanged. **It does not have the 092 permissions or guards yet.**

**Not done / not verified:** no browser check; PostgreSQL; the page's own states, Dari and Pashto in right to left and a frontend test of the page are Step 5; exports are kept behind `view` (decision 8) and not re-reviewed; patient registry still does not call `accepts()` (decision 6, belongs to `patient_identity_documents`).

Proposed for acceptance: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering, 15 Pagination (all exercised by the tests above and the older HTTP tests). None N/A.

## Step 4 acceptance recorded on 22 December 2026

The owner replied **"Accept Step 4"** in the 092 session: 06 Validation, 07 Service, 08 Authorization, 09 Audit, 10 HTTP, 11 Listing, 12 Search, 13 Sorting, 14 Filtering and 15 Pagination are accepted on the Step 4 evidence above, none N/A, including the change that the local open-access switch no longer opens this page. Step 5 has not started.

## Step 5 evidence | 22 December 2026

The owner replied **"Start Step 5"**. The page already existed (country picker, list, search, sort, status filter, paging, create and edit dialog, status dialog, translations, export); Step 5 closes the gaps. No backend change.

**Built:**
- **Loading:** a "Loading…" status and `aria-busy` while a search, filter, sort or page change is requested; the form button shows "Saving…" while saving and the status dialog shows "Saving…" and is disabled while the change is sent.
- **Validation:** field errors stay beside code, name and pattern in the form; a refused status change (for example reactivation in an inactive country) now shows the server's message in the dialog instead of closing silently.
- **Usage warning:** the deactivate dialog shows "N patient documents use this type" (or "Usage unknown") and that existing documents keep the type while new ones can no longer choose it.
- **Read-only state:** a viewer sees a note that the types can be viewed but not changed; no Add, Edit, Activate or Deactivate.
- **Right to left:** the page now carries the interface direction; codes, patterns and the country code stay left to right.
- **Empty and denied states:** choose-a-country and "No document types found." (existing); the forbidden page for an account without the view permission (Step 4).
- **Dari and Pashto:** 3 new keys in each of `lang/fa-AF.json` and `lang/ps-AF.json` (machine drafted, **need native review**); a test now checks that every label used by the page and its dialog has Dari and Pashto text.

**Tests:** new `tests/frontend/identity-document-types.test.tsx` (9 tests): Dari and Pashto in right to left with left-to-right codes and patterns, English left to right, choose-a-country and empty states, viewer and create-only states, loading on a request, status confirmation with usage warning and a server refusal, field errors and the saving state with the "no document is ever required" note, and Dari and Pashto text for every label. Full Vitest: 91 files, 470 tests pass. `tsc --noEmit` clean, `npm run build` passes, PHP document type tests 43 pass (426 assertions). Prettier reformatted the page and dialog files (quote style), so their diff is larger than the real change.

**Not done:** no person has viewed the screen in a browser; Dari and Pashto strings are machine drafted; PostgreSQL. 21 Exports: the PDF and Excel export exist behind `view` (decision 8); no export review was done.

Proposed for acceptance: 16 React UI, 17 Create, 18 Update, 19 Delete / restore (deactivate and reactivate, decision 4), 20 Localization. 21 Exports: keep as built behind the view permission, **or** confirm N/A and remove the routes (your call).

## Step 5 acceptance recorded on 22 December 2026

The owner replied **"Accept, keep exports"** in the 092 session: 16 React UI, 17 Create, 18 Update, 19 Delete / restore (deactivate and reactivate) and 20 Localization are accepted on the Step 5 evidence above. 21 Exports is accepted as built (PDF and Excel behind the view permission), not N/A. No person has viewed the screen in a browser and the Dari and Pashto strings still need native review. 22 to 24 remain open; Step 6 has not started.

## Step 6 evidence | 22 December 2026

The owner replied **"Start Step 6"**. The two sheet tests are now one named acceptance file, on top of the Step 3 to 5 suites.

**Sheet tests** (`IdentityDocumentTypeAcceptanceTest`, 2 tests, 22 assertions):
- A valid create and a valid update succeed through the page routes as a platform account holding the three permissions; each writes one signed audit entry (`identity_document_type.created`, `.updated`) with the actor and the type id, and the signature verifies.
- A duplicate code in the same country is refused by the page (field error), by the service (validation error) and by the database (unique key); the refused attempts leave no audit entry and one row; the same code in another country is accepted (decision 2).

**Other evidence for 22 and 23:** `IdentityDocumentTypeGuardTest` (database bounds, fixed identity, no delete or replace, seeder idempotence, audit and rollback), `IdentityDocumentTypeAccessTest` (permissions, audit field names and no text, rollback on audit failure, usage counts, patient registered with no document and with no document types), `IdentityDocumentTypeServiceTest`, `HttpTest`, `SchemaTest`, `TranslationTest`, `SafeDocumentPatternTest`, the pattern equivalence test and the page test (9). Step 4 and 5 results stand.

**Full PHP suite (folder quiet first):** 1714 tests, 1619 passed, 3 skipped; the only problems are the 88 old-path errors and the 4 known `AdministratorBaselineTest` failures. Full Vitest 91 files, 470 tests pass (Step 5); `tsc` and the build pass.

**PostgreSQL rule test: not run, blocker.** `psql`, `pg_ctl` and `postgres` are not on this machine, there is no approved disposable PostgreSQL database and the S01 environment variables used by the patient registry test are not set. The Step 3 guards exist for SQLite only (the migration returns on other drivers). **Table 092 therefore stays open** for that one test, as 060 and 062 do. When a disposable database is approved the test must check, on PostgreSQL: the unique (country, code) and (country, id) keys, the restrictive country key, the code, name, pattern and flag rules (not yet written there), no delete, fixed identity, and the composite foreign key from patient documents.

**Not done:** browser check by a person; native review of Dari and Pashto; PostgreSQL.

Proposed for acceptance: 22 Automated tests (SQLite) and 23 Acceptance tests on the evidence above, with the PostgreSQL rule test still open. 24 Close cannot be accepted until that test passes.

## Step 6 acceptance recorded on 22 December 2026

The owner replied **"Accept 22 and 23"** in the 092 session: 22 Automated tests and 23 Acceptance tests are accepted on the Step 6 evidence above (SQLite). The PostgreSQL rule test is still not run, so **24 Close is not accepted and table 092 stays open**, like 060 and 062. 01 to 23 are accepted. Still outstanding: the PostgreSQL rule test on an approved disposable database, a person viewing the screen in a browser, and native review of the Dari and Pashto strings.

## Checkpoint starting position (proposal, nothing accepted yet)

| 01 | 02 | 03 | 04 | 05 | 06 | 07 | 08 | 09 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 | 18 | 19 | 20 | 21 | 22 | 23 | 24 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| this note | approved 22 Dec | partial (no CHECKs, no factory) | partial | open | mostly built | built | open | open | built | built | built | built | built | built | built, untested | built | built | decision 4 | built, not reviewed natively | decision 8 | open | open | open |

## Not verified here

No browser check, no full test suite run, no PostgreSQL. Only the 34 filtered tests were run.

**Please reply "Approve as recommended" (all 16 decisions, six columns unchanged, no `deleted_at`) or amend by number, in particular decisions 2 (per-country code), 4 (no soft delete), 8 (permissions and exports) and 11 (seed scope).**
