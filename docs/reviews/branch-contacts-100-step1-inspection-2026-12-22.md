# 100 branch_contacts | Step 1 inspection and Step 2 proposal | 22 December 2026

## Step 1 findings

**Legacy table:** no `branch_contacts` or `clinic_contacts` migration, model or schema file was found in `D:\dental\dentalMIS`. This table has no legacy equivalent; it is new to this project.

**Dependencies:** `clinics` and `clinic_branches` are long-standing core tables, already in use throughout the app and covered by their own tests (`DiagnoseClinicBranchesTest` among others); treated as signed off, as for 096's dependencies.

**What already exists here**, committed before this session, not built by this session:
- Migration `database/migrations/clinics/2026_11_29_100400_create_branch_contacts_table.php`: its own checks (`contact_type` in `phone`/`email`/`website`; non-empty, length-bounded `contact_value`/`normalized_value`), a composite FK tying the branch to the same clinic (`clinic_id, branch_id` → `clinic_branches.clinic_id, id`), a unique index of one **primary** contact per type per branch, a plain unique constraint on `(branch_id, contact_type, normalized_value)`, and a trigger (SQLite) / function and trigger (PostgreSQL) that freeze `id`, `clinic_id`, `branch_id` and `created_at`. **This table does use `deleted_at`/`SoftDeletes`**, matching the sheet's proposed lifecycle (unlike 096, which deliberately used no-delete).
- Model `App\Models\Branches\BranchContact extends App\Models\Clinics\ClinicContact` (shared with the clinic-level contacts table): `SoftDeletes`, casts, a `branch()`/`clinic()` relation, default `is_primary`/`is_public` of `false`.
- Enum `App\Enums\ClinicContactType` (`phone`, `email`, `website`), with labels.
- Permissions `platform.branch_contacts.view` and `.manage` (gates: platform owner or role grant — the same pattern as 092/093/096), already wired in `Permission.php`, `config/permissions.php` and `AppServiceProvider`.
- Shared service `App\Services\Clinics\ClinicContactService` (used by both `clinic_contacts` and `branch_contacts`): authorizes, runs in a transaction, locks the clinic/branch and the contact row, refuses a write on a closed clinic or closed branch, normalizes phone (E.164-ish, `+` and digits), email (lower-cases the domain only) and website (lower-cases scheme/host only, keeps the rest as typed) values, demotes a previous primary contact of the same type when a new one is marked primary (and audits that demotion separately), and audits `created`/`updated`/`primary_changed`/`visibility_changed`/`removed` distinctly — each without the contact value or normalized value in the log (checked: a test asserts the value text never appears in the audit table).
- Controller, form request (`SaveBranchContactRequest extends SaveClinicContactRequest`) and routes (`routes/clinics.php`, under `/platform/tenants/clinics/{clinic}/branches/{branch}/contacts`): index (branch-scoped listing, search, type/visibility filter, sort), store, update, destroy (soft delete). Both the clinic and the branch are route-bound and `->scopeBindings()`'d, so a branch id that belongs to another clinic 404s before the controller runs.
- React page `resources/js/pages/platform/tenants/clinic-contacts/index.tsx` (shared with the clinic-level screen): listing, search, type/visibility filters, sort, create/edit/remove, `canManage` gating, frozen when the clinic or branch is closed. All 25 of its translation keys exist in both `lang/fa-AF.json` and `lang/ps-AF.json` — checked by script, none missing.
- Tests `tests/Feature/BranchContactTest.php` (2 tests, 115 assertions combined with `ClinicContactTest`, all passing): normalize/replace-primary/audit flow, cross-branch 404, cross-clinic 404, closed clinic/branch frozen, audit text never contains the contact value; and a second test for database-level identity, uniqueness and branch-ownership guards.

**Gaps found:**
1. **Cosmetic, no behavior change** — PHPStan (run on these files only) reports 30 findings, nearly all the same missing-generic/array-shape pattern as 096 (`rules()`, `filters()`/`paginate()`, relation generics, the service's `$data` parameter, and the base-`Model` type PHPStan infers through `$owner->contacts()->make()`/`lockForUpdate()->first()`/`->findOrFail()` wherever `$owner` is `Clinic|ClinicBranch`). One finding looks closer to a real issue on inspection but isn't: `substr(strrchr($value, '@'), 1)` is typed as accepting `string|false` because `strrchr` can return `false`, but it is only reached after `filter_var($value, FILTER_VALIDATE_EMAIL)` has already confirmed an `@` is present, so it never actually receives `false`. Proposed: rewrite that line with an explicit `strrpos` check (no behavior change) so this is self-evident to PHPStan as well as to a reader, matching the style of the existing `phone()`/`website()` helpers.
2. **Not cosmetic — a real question for the owner.** The sheet says this table is "Used by: Tenant / Clinic Admin" and asks for an acceptance case where "a user without that branch is denied". As built, access is the same flat platform-wide gate used for 092/093/096 (`platform.branch_contacts.manage`/`.view`, granted by the platform owner or a role): **any** account holding that permission can manage **every** branch of **every** clinic; there is no per-branch restriction. A real per-branch, tenant-self-service access path already exists elsewhere in this app for other branch-level data — a `clinic.permission` middleware and `*_SCOPED` permission constants (e.g. `VIEW_CLINIC_BRANCHES_SCOPED`, `MANAGE_CLINIC_MEMBERSHIPS_SCOPED`) that check a `user_branch_memberships`/`user_branch_roles` grant for that specific branch — but no such `_SCOPED` permission or route exists for branch contacts. So today, "a user without that branch" and "a user without the permission" are the same thing; there is no narrower per-branch case to test, and a tenant clinic admin cannot reach this screen at all unless also given the platform-wide permission.

## Step 2 proposal

Nothing here needs a schema change. Proposed, for approval before touching anything:
1. The cosmetic PHPStan typing fixes described above (array/generic shapes throughout the shared contact files; the email-normalization rewrite), same scope and spirit as 096's. No behavior change.
2. The owner's decision on the access-model gap:
   - **(a)** Accept the existing flat platform-wide gate as this table's intended access model (same as 092/093/096), and treat the sheet's "a user without that branch is denied" line as already covered by "a user without the permission is denied" (already tested). Checkpoint 08 would be accepted on that basis, with this note recording why.
   - **(b)** Add a clinic-scope, per-branch `_SCOPED` permission pair and a `clinic.permission`-guarded route, mirroring `VIEW_CLINIC_BRANCHES_SCOPED` and friends, so a tenant clinic admin can manage only their own branches' contacts, and a genuine "has access to this clinic but not this branch" denial becomes testable. This is new work, not covered by what already exists, and would need its own schema-free but code-sized change (new permissions, route group, controller/service wiring to the existing `ClinicContactService`, and tests) before checkpoints 08/23 could be marked complete against the sheet's literal wording.
   - Flagged, not decided here; this session will build to whichever the owner picks.
3. Write a `BranchContactAcceptanceTest` (same pattern as 096) covering the sheet's four Step 6 cases, scoped to whichever access model the owner picks: valid create/update succeeds and is audited; linking another clinic's record is rejected; another clinic cannot read or change rows; the branch-access case, worded to match (a) or (b) above.
4. No change to the schema, the triggers, the lifecycle (soft delete, as already built), or any user-facing behavior beyond what (b) would add if chosen.

Waiting for the owner's written approval, and their choice on point 2, before making any of the above changes.

## Step 2 decision | 22 December 2026

The owner replied **"Keep flat platform gate"**: point 2(a) is chosen — the existing platform-wide gate is this table's intended access model, matching 092/093/096. The sheet's "a user without that branch is denied" line is read as already covered by "a user without the permission is denied", which `BranchContactTest` already proves. Checkpoint 08 is accepted on that basis. Proceeding with points 1, 3 and 4 of the Step 2 proposal (the cosmetic typing fixes and the new acceptance test), as laid out in that proposal and not separately re-raised, since they carried no open question of their own.

## Step 2 work and evidence | 22–23 December 2026

**Done:**
1. Typing-only fixes, no behavior change, across 7 files (52 insertions, 5 deletions): PHPDoc array/generic shapes on both form requests and `ClinicContactQuery::filters()`/`paginate()`; a `@property` docblock on the shared `ClinicContact` model (`clinic_id`, `contact_type`, `contact_value`, `normalized_value`, `is_primary`, `is_public`, `created_at`, `deleted_at`) and one on `BranchContact` (`branch_id`) — the root cause of most findings was simply that this model had no property docblock at all; one targeted `@return HasMany<BranchContact, $this>` tag added to `ClinicBranch::contacts()` only (its other, unrelated relations were left alone — adding generics to all of them surfaced a large amount of pre-existing, out-of-scope debt on that shared file, which this review does not touch); the email-normalization line rewritten into its own `email()` helper (matching the existing `phone()`/`website()` style) so a `strrchr` result that can never actually be `false` here is no longer typed as if it could be; one `@var` assertion on `ClinicContactQuery::paginate()`'s return value, because `LengthAwarePaginator`'s generic is not covariant, so a paginator of `BranchContact` rows and one of `ClinicContact` rows cannot otherwise both satisfy the declared `LengthAwarePaginator<int, ClinicContact>` even though `BranchContact extends ClinicContact`. Pint and PHPStan are both clean on every file this review touched (`ClinicBranch.php` itself still has pre-existing, unrelated PHPStan findings on relations this review did not change).
2. New `tests/Feature/BranchContactAcceptanceTest.php` (4 tests, 45 assertions; 9 tests/160 assertions together with the existing `BranchContactTest`): a valid create and update succeed and each is audited with the signed actor, and the audit never contains the contact value; linking another clinic's branch to the record is rejected by the clinic- and branch-scoped route (404) and by the service's own scoped lookup (`ModelNotFoundException`), with no extra audit record from the rejected attempts; another clinic can neither read the row (list scoped to its own branch; cross-clinic/cross-branch URLs 404) nor change or soft-delete it; a user without the permission is denied at every route (login redirect when a guest, 403 otherwise), per the owner's Step 2 decision that there is no narrower per-branch grant to test separately.
3. Authorization left as the existing flat platform-wide gate, as decided.
4. No schema, migration, trigger or user-facing behavior change.

**A blocker found and waited out, not caused by this review:** partway through, `routes/clinics.php` had an uncommitted, in-progress route-definition bug from another session (a `branches/{branch}/addresses` route group nested inside the `employees/{clinic}` group, duplicating the `{clinic}` parameter), which broke every HTTP-level test in the app for a time. This session made no change to that file; it waited and the file settled on its own.

**Checks:** `BranchContactTest` + `BranchContactAcceptanceTest` together: 9 tests, 160 assertions, passing. Vitest: 496 of 497 (the 1 failure is table 094's known case, unrelated). `tsc` clean. Build passes. Pint and PHPStan clean on every file touched. Full PHP suite (1751 tests, run after the `routes/clinics.php` issue cleared): 1655 passed, 3 skipped, 88 old-path errors, the 4 known `AdministratorBaselineTest` failures, and the same pre-existing `UserRoleTest` failure already seen and confirmed unrelated during tables 093 and 096's work.

No schema change was made, and the real development database was not touched by this table's review.

Proposed for acceptance: 02 Approve (the typing-only changes), 04 Model, 06 Validation, 07 Service, 08 Authorization (as decided), 22 Automated tests, 23 Acceptance tests.

## Close | 23 December 2026

**Diff reviewed:** this session's own changes are exactly 7 files (52 insertions, 5 deletions) — `SaveBranchContactRequest`, `SaveClinicContactRequest`, `BranchContact`, `ClinicContact`, `ClinicBranch` (one line), `ClinicContactQuery`, `ClinicContactService` — all typing-only, no behavior change, plus 2 new files (this note and `BranchContactAcceptanceTest`). The working tree also carries unrelated, concurrent changes from another session (a patient-contacts table and a small clinic-contacts page tweak); those are not part of this review and were not touched by it.

**Test results, as last run:** `BranchContactTest` + `BranchContactAcceptanceTest` 9 tests, 160 assertions, all passing. Vitest 496 of 497 (table 094's known case). `tsc` clean. Build passes. Pint and PHPStan clean on every file this review touched. Full PHP suite 1655 of 1751 passed, 3 skipped, 88 old-path errors, the 4 known `AdministratorBaselineTest` failures, and the pre-existing `UserRoleTest` failure already confirmed unrelated.

**Owner sign-off:** the owner replied **"Accept and close 100"**. Checkpoints 01–07, 09–18, 20, 22, 23 are accepted; 08 is accepted on the flat-platform-gate decision; 19 and 21 are open (no restore endpoint found; exports N/A proposed, same reasoning as 096) but not blocking; checkpoint 24 (close) is accepted with this entry. Table 100 `branch_contacts` is closed.

**Carried forward, not blocking the close:**
- 19/21 as above — owner's call if ever revisited.
- The table 091 migration on the real development database is still pending (noted repeatedly across 093/095/096).
- No browser check of the existing clinic-contacts/branch-contacts page was done by this session.
- The unrelated patient-contacts work and clinic-contacts page tweak found in the working tree belong to another session, not this one.

Next table on the sheet: **101 branch_licenses.**

## Checkpoint starting position (already true for most rows, pending the owner's written sign-off on this note)

| 01 | 02 | 03 | 04 | 05 | 06 | 07 | 08 | 09 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 | 18 | 19 | 20 | 21 | 22 | 23 | 24 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| done | — | done | done | done | done | done | open (2a/2b) | done | done | done | done | done | done | done | done | done | done | done | done | N/A? | done | open | — |

19 (delete/restore): soft delete already built; a restore endpoint was not found and is not required by the sheet's own step 6 cases — flagged, not blocking.
21 (exports): no export route found for this table; proposed N/A (an internal branch record, not a reference catalog), owner's call, same reasoning as 096.
08 / 23: open on the access-model question above.
24 (close): open until the owner signs off.

Evidence / blockers: see above. Owner/date: pending.
