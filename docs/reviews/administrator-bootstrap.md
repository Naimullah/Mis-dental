# Local administrator bootstrap for Khan Hospital

## Verified local state

- The configured SQLite database is `database/database.sqlite` in the local workspace. User ID 1 is the active platform owner and passes the bootstrap role-assignment gate. The separate web permission-approval workflow also requires a verified owner and password confirmation.
- KBL (clinic 1) and MAIN (branch 1) are active. MAIN is linked to registered legal entity ID 1 and retains `AF`, `AFN`, `Asia/Kabul`, and `en`.
- The owner confirmed that legal entity ID 1 is Khan Hospital, registration number `2555`, registration date `2026-11-09`, and country `AF`. Its draft name was corrected through the legal entity service, then the entity was registered, linked to MAIN, and used to activate MAIN and KBL.
- `LOCAL-DEV` is active as plan ID 1, with price ID 1 at 0.00 AFN for 12 months and KBL term ID 1. The term starts at `2026-12-13T03:54:57Z` and expires at `2027-12-13T03:54:57Z`. The coverage query returned current. The subscription event and signed plan, price, activation, and assignment audits verified.
- Platform Administrator user ID 4 remains active with `platform_admin` and no clinic membership. The approved email update was applied through `PlatformAccounts`, its signed audit verified, and the password was preserved. The ignored local environment matches the updated email. Clinic Super Administrator ID 5 and Clinic Sub Administrator ID 6 are active with primary MAIN memberships 1 and 2 respectively. Email verification and MFA remain pending.

## Owner decisions

The owner approved the subscription, exact 19 / 1 / 1 matrix, narrow protected workflow, effect on active platform users 2 and 4, specified local SQLite writes, and email update for user 4. The owner subsequently confirmed the genuine legal information and explicitly authorized registration, linkage, activation, and both clinic administrator seeders.

## Protected permission baseline

The owner approved this baseline. Local grants remain at 0 / 0 / 0 pending authenticated owner approval and execution in the application.

| Target system role | Current → proposed | Permission codes                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| ------------------ | ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `platform_admin`   | 0 → 19             | `platform.clinics.view`, `platform.clinics.create`, `platform.clinics.update`, `platform.clinics.manage`, `platform.clinic_legal_entities.view`, `platform.clinic_legal_entities.manage`, `platform.users.manage`, `platform.roles.view`, `platform.permissions.view`, `platform.master_data.manage`, `platform.subscription_plans.view`, `platform.subscription_plans.edit`, `platform.subscription_plans.status`, `platform.subscription_plan_prices.view`, `platform.subscription_plan_prices.manage`, `platform.clinic_subscriptions.view`, `platform.clinic_subscriptions.manage`, `platform.subscription_events.view`, `platform.audit_logs.view` |
| `clinic_admin`     | 0 → 1              | `clinic.genders.view`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `clinic_sub_admin` | 0 → 1              | `clinic.genders.view`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |

Both active platform accounts assigned to `platform_admin`, IDs 2 and 4, would acquire the platform permissions. The newly created users 5 and 6 would each receive `clinic.genders.view` through their respective MAIN membership. The workflow currently requires zero existing clinic-role memberships at request, approval, and application. With memberships 1 and 2 now present, the existing impact guard will reject the rollout. An explicitly authorized update to the expected impact is needed before live owner approval. Current grants are zero for all three roles.

The ordinary role-permission screen, scope guard, and system-role definition protections remain in force. The dedicated local page at `/platform/security/administrator-baseline` previews the exact matrix and affected accounts. Its service reuses the existing owner gate, permission request records, signed approval state, and grant history. It requires verified owner ID 1 with confirmed MFA, a password and fresh authenticator code for approval, and a separate apply action within the existing approval period. The batch is applied atomically with signed audits. Unexpected grants or affected accounts block execution.

## Clinic administration boundaries

| Feature                       | Existing route and controller                                                                                 | Authorization and scope                                                                                                                        | Gap                                                                 |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------- |
| Dashboard                     | `GET /dashboard`, Inertia route                                                                               | Authenticated session. The route does not establish a clinic or branch context.                                                                | A clinic or branch dashboard would need its own scoped entry point. |
| Clinic profile and lifecycle  | `/platform/tenants/clinics`, `ClinicController` and `ClinicPolicy`                                            | Platform clinic view and lifecycle gates. The target is a clinic.                                                                              | No clinic-scoped profile or lifecycle management route.             |
| Clinic settings               | `/platform/tenants/clinic-settings/{clinic}`, `ClinicSettingsController`                                      | `platform.clinic_settings.view` and `platform.clinic_settings.manage`.                                                                         | Clinic users cannot administer these settings.                      |
| Branch list and configuration | `/platform/tenants/clinics/{clinic}/branches`, `BranchController`                                             | `platform.clinics.view` and `platform.clinics.manage`. Branch mutations resolve the branch within the clinic.                                  | No clinic-scoped branch administration.                             |
| Clinic accounts               | `/platform/tenants/clinic-users`, `ClinicUserController`, `UserPolicy`, and `ClinicAccounts`                  | Platform `platform.clinic_users.view` and `platform.clinic_users.manage`. The managed users have clinic scope.                                 | No tenant-scoped account management for clinic actors.              |
| Branch memberships            | `/platform/tenants/clinics/{clinic}/branches/{branch}/memberships`, `BranchMembershipController`              | Platform `platform.user_branch_memberships.view` and `platform.user_branch_memberships.manage`. The service checks clinic and branch identity. | Clinic users cannot grant memberships.                              |
| Branch roles                  | `/platform/tenants/clinics/{clinic}/branches/{branch}/memberships/{membership}/roles`, `BranchRoleController` | Platform `platform.user_branch_roles.view` and `platform.user_branch_roles.manage`. Assignment resolves within the branch membership.          | Clinic users cannot assign branch roles.                            |
| Clinic sidebar                | `AppSidebar`                                                                                                  | Shared authorization props control visibility. Backend routes enforce access independently.                                                    | A menu item cannot supply a missing clinic permission.              |

A separate clinic-management proposal could begin with `clinic.dashboard.view`, `clinic.settings.view`, and `clinic.branches.view` for an explicitly authorized clinic administrator, and `clinic.branch.dashboard.view` for an active assigned-branch member. These are candidate codes, absent from the current baseline. Define clinic and branch route binding, active-membership checks, and explicit read/write separation before adding catalog entries. Verify cross-clinic denial, unauthorized-branch denial, revocation, and platform-scope isolation before considering account or role delegation.

### Additional Clinic Super Administrator capability review

Routes for clinic and branch settings, contacts, hours, and locales use platform gates today. A future clinic version needs separate approval and scoped routes. It should start with reads, and delegate writes only with explicit duty and tenant boundaries.

| Capability                                                           | Routes and service                                                                            | Current authorization                                                                                                                                                                                                                                                   |
| -------------------------------------------------------------------- | --------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Clinic supported locales                                             | `/platform/tenants/clinics/{clinic}/supported-locales`, `ClinicSupportedLocales`              | `platform.clinic_supported_locales.view` / `platform.clinic_supported_locales.manage`. Platform actor and target clinic.                                                                                                                                                |
| Branch contacts                                                      | `/platform/tenants/clinics/{clinic}/branches/{branch}/contacts`, `ClinicContactService`       | `platform.branch_contacts.view` / `platform.branch_contacts.manage`. Platform actor and branch within the clinic.                                                                                                                                                       |
| Branch working hours                                                 | Same scoped branch route with `/working-hours`, `BranchWorkingHoursService`                   | `platform.branch_working_hours.view` / `platform.branch_working_hours.manage`. Platform actor and branch within the clinic.                                                                                                                                             |
| Branch supported locales                                             | Same scoped branch route with `/supported-locales`, `BranchSupportedLocales`                  | `platform.branch_supported_locales.view` / `platform.branch_supported_locales.manage`. Platform actor and branch within the clinic.                                                                                                                                     |
| Reference data                                                       | `/clinics/{clinic}/branches/{branch}/genders`, `GenderController`                             | `clinic.genders.view` via branch permission middleware. Requires a clinic actor with effective membership in that branch and the grant on its assigned role.                                                                                                            |
| Patient registry                                                     | `/clinics/{clinic}/branches/{branch}/patients`, `PatientController` and `PatientService`      | `clinic.patients.view`, with additional create, update, sensitive data, and branch access permissions as applicable. Clinic actor, effective branch membership, and the existing patient record access controls. These are outside the approved administrator baseline. |
| Appointments, treatment operations, invoices, inventory, and reports | No corresponding clinic administration routes and catalog grants were found in this checkout. | Each needs its own module and separately approved actions, data scope, and permissions before administrator delegation.                                                                                                                                                 |

| Candidate first release        | Proposed read-only route                           | Scope constraint                                                                                          |
| ------------------------------ | -------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| `clinic.dashboard.view`        | `GET /clinic/{clinic}/dashboard`                   | Resolve the clinic from an effective membership and require explicit clinic-wide dashboard authorization. |
| `clinic.settings.view`         | `GET /clinic/{clinic}/settings`                    | Limit the response to approved clinic configuration fields and the authorized clinic.                     |
| `clinic.branches.view`         | `GET /clinic/{clinic}/branches`                    | Return only branches where the actor has effective membership.                                            |
| `clinic.branch.dashboard.view` | `GET /clinic/{clinic}/branches/{branch}/dashboard` | Require an effective membership in that branch and verify it belongs to the route clinic.                 |

Clinic profile writes, branch changes, user administration, membership grants, and role assignment need separate delegation rules before adding write permissions. The existing `clinic.genders.view` remains the only proposed permission in the initial clinic-role bootstrap.

## Execution after approvals

`ClinicAdminSeeder` is opt-in and is never invoked by routine `DatabaseSeeder`. For KBL set `SEED_ADMIN_CLINIC_CODE=KBL` and `SEED_CLINIC_ADMIN_EMAIL=clinic.admin@example.test`. Provide the existing password through `SEED_CLINIC_ADMIN_PASSWORD`. Optional `SEED_CLINIC_ADMIN_NAME` and `SEED_CLINIC_ADMIN_USERNAME` default to `Clinic Super Administrator` and `clinic_admin`. New accounts start with English and an unverified email. `SEED_ADMIN_BRANCH_CODE` selects the sub administrator's branch. The super administrator always resolves the active, designated main branch of the selected clinic.

Provisioning requires an eligible configured platform owner, the existing clinic system role, an active clinic, current coverage or grace, and an active main branch that still satisfies the lifecycle configuration and registered legal entity checks. The account, primary membership, branch role, and signed `user.created`, `branch.membership_granted`, and `branch.role_assigned` audits are written together. A rerun checks the existing identity and access and reports an unchanged result. Permission grants follow the separate protected workflow.

Legal correction, registration, linkage, activation, and both seeders were executed successfully in the local database with audit verification before commit. The seed commands below are retained for the record. The remaining baseline is blocked until the expected impact includes the explicitly authorized clinic memberships. After that review, owner ID 1 must verify email, confirm MFA, and complete the request, password and authenticator approval, and apply actions at `/platform/security/administrator-baseline`.

```powershell
php artisan db:seed --class=ClinicAdminSeeder
php artisan db:seed --class=ClinicSubAdminSeeder
```

For local email verification, sign in, open the verification notice, and request a link. Use the signed link privately from the local Laravel mail log. In Security settings, confirm the account password, enroll an authenticator, and confirm enrollment with its current code. Sign out and sign back in to verify the challenge and dashboard. Keep links, authentication codes, and recovery codes out of reports. Browser acceptance and final owner acceptance remain pending.

## Operational milestones

| Milestone                                     | Status                                                                                                         |
| --------------------------------------------- | -------------------------------------------------------------------------------------------------------------- |
| Local setup and owner verification            | Complete for bootstrap eligibility. Web verification is a separate requirement.                                |
| Platform Administrator account                | Complete. Active user ID 4 has the expected system role.                                                       |
| Legal entity registration and linkage         | Complete. Registered entity 1 is linked to MAIN.                                                               |
| Subscription provisioning and coverage        | Complete. Plan, price, and term ID 1 with current coverage verified.                                           |
| MAIN and KBL activation                       | Complete. Both active with current coverage.                                                                   |
| Protected administrator permission grants     | Pending authorized reconciliation of the impact guard, followed by authenticated owner approval and execution. |
| Clinic administrator accounts and memberships | Complete. Users 5 and 6 have active primary MAIN memberships 1 and 2 and their distinct system roles.          |
| Authentication and browser acceptance         | Pending email verification, MFA, and authenticated acceptance.                                                 |

Operational completion is 6 of 8 milestones (75%).

## Local development authentication relaxation

The local `.env` and `.env.example` files configure `LOCAL_REQUIRE_EMAIL_VERIFICATION=false` and `LOCAL_REQUIRE_MFA=false`. `config/auth.php` exposes these values only when `APP_ENV=local`; every non-local environment forces both requirements to remain enabled at the configuration level.

The `verified` middleware alias now uses `App\Http\Middleware\EnsureLocalEmailVerification`. In local or testing environments with `auth.local_development.require_email_verification=false`, ordinary routes may continue without `email_verified_at`. In production or another non-local environment the framework's normal email-verification middleware remains active. This change does not populate or modify email-verification timestamps.

Fortify MFA behavior is unchanged. Accounts with a confirmed MFA secret still receive the existing two-factor challenge after a valid password. Accounts with no MFA enrollment remain able to log in locally when the local relaxation is enabled. MFA enrollment and confirmation remain available in Settings → Security.

The protected administrator-baseline workflow remains separate and unchanged. It still requires the verified owner, active account, confirmed MFA, password proof, fresh authenticator code, exact impact snapshot, unexpired approval, signed audit, replay protection, and transactional grant application.

Disposable verification passed 5 local-authentication tests with 21 assertions. A separate authentication and baseline run passed 35 tests with 295 assertions. A clinic scope and branch isolation run passed 23 tests with 342 assertions. The tests cover unverified local login, local dashboard access, invalid passwords, inactive accounts, existing MFA challenges, and production email-verification enforcement.

## Final formatting and frontend acceptance

The initial frontend formatting check reported 57 formatting issues. The repository formatter was run with `npm run check:fix`; the final `npm run check` reports all 243 checked files correctly formatted and no lint warnings or lint errors.

The following genuine frontend defect was corrected for permission-limited clinic settings: switches now receive explicit disabled and `aria-disabled` state when `canManage=false`. The clinic-settings localization test now passes for English, Dari, and Pashto. The complete frontend run passed 58 files and 207 Vitest tests, plus 4 countries-query Node tests.

The browser login page was opened at `http://127.0.0.1:8000/login` and rendered successfully. Disposable, synthetic browser authentication was not performed against the persistent SQLite database. Persistent account passwords and authentication identities were not reset or exposed.

## Platform and clinic user listings

The Platform Users route `/platform/security/users` remains intentionally platform-scoped. It returns only users with `scope=platform`, so clinic administrator IDs 5 and 6 do not appear there.

The authorized Clinic Users route `/platform/tenants/clinic-users` remains gated by `platform.clinic_users.view`, with mutation controls additionally gated by `platform.clinic_users.manage`. It now exposes clinic, branch, system role, membership status, account status, and last-login data. The current listing supports username/name/email search, clinic, branch, role, account-status, sorting, and pagination.

Persistent administrator membership values remain unchanged: ID 5 is membership 1 in KBL/MAIN as `clinic_admin`; ID 6 is membership 2 in KBL/MAIN as `clinic_sub_admin`. The live role grant baseline remains 0 / 0 / 0, so clinic role grants are not being added merely to expose this listing.

The persistent inventory is confirmed: IDs 1, 2, and 4 are platform users; IDs 5 and 6 are clinic users. The Platform Users route is platform-scoped and intentionally excludes clinic users. The Clinic Users route now includes clinic, branch, role, membership status, account status, and last login in the backend resource and table.

Backend account-listing verification passed 28 tests with 894 assertions. The platform and clinic user frontend suites passed 8 tests. The complete frontend suite passed 58 files and 207 Vitest tests plus 4 Node tests. Frontend formatting and lint pass with no warnings or errors. TypeScript and the production build pass. Production-scoped PHPStan passes for the account controllers and service.

Both protected listing routes return an unauthenticated redirect to `/login`. The existing platform/sidebar navigation exposes Platform Users and Clinic Users according to `viewClinicUsers`, `managePlatformUsers`, and the matching permission gates. Clinic users cannot access platform account pages or actions.

## Platform and clinic user management integration

The persistent users table contains IDs 1, 2, 3, 4, 5, and 6. Platform IDs 1, 2, and 4 retain platform scope. Clinic IDs 3, 5, and 6 retain clinic scope. User 3 has no row in `user_branch_memberships` and no verified KBL or MAIN relationship; the Clinic Users listing reports this account as unassigned and does not create an inferred membership.

Users 5 and 6 each have active primary memberships: 5 in KBL/MAIN membership 1 with `clinic_admin`, and 6 in KBL/MAIN membership 2 with `clinic_sub_admin`.

The Platform Users controller retains `scope=platform` and now returns assigned platform roles. The Clinic Users controller retains `scope=clinic` and attaches all actual membership rows to each account without joining memberships into the account pagination query, avoiding duplicate user rows.

Sidebar navigation now separates:

- **User Management**: Platform users, Clinic users, branch memberships, and user roles where authorized.
- **Roles & Permissions**: Roles, permissions, and role permissions where authorized.

Authorized navigation is driven by existing permission props. Parameterized branch membership links are not rendered unless the existing clinic/branch context is available.

Browser verification used the existing Clinic Super Administrator ID 5 session. The dashboard rendered, and `/platform/tenants/clinic-users` returned Access denied because ID 5 lacks `platform.clinic_users.view`. This is not a persistent permission grant and does not mark user-listing browser acceptance as complete.

## Proposed authorization correction, not yet approved or applied

The current 19 / 1 / 1 baseline is insufficient for complete user-management access. No additional role-permission grants have been made.

An exact platform-administrator revision is:

- Retain the existing 19 approved platform baseline codes.
- Add `platform.clinic_users.view`.
- Add `platform.clinic_users.manage`.
- Add `platform.user_branch_memberships.view`.
- Add `platform.user_branch_memberships.manage`.
- Add `platform.user_branch_roles.view`.
- Add `platform.user_branch_roles.manage`.
- Add `platform.user_roles.manage`.

This is a 26-permission candidate matrix. Route dependencies:

- `/platform/tenants/clinic-users` uses `platform.clinic_users.view` and `platform.clinic_users.manage`.
- Parameterized branch membership routes use `platform.user_branch_memberships.view` and `platform.user_branch_memberships.manage`.
- Parameterized membership role routes add `platform.user_branch_roles.view` and `platform.user_branch_roles.manage`.
- `/platform/security/user-roles` uses `platform.user_roles.manage`.

Clinic-super and clinic-sub roles have no matching clinic-scoped user-management, clinic-settings, or branch-membership permission catalog entries. The existing `clinic.genders.view` code is reference-data access only. Proposed separate codes do not yet exist and must be approved before catalog or route implementation:

- `clinic.users.view`
- `clinic.users.create`
- `clinic.users.update`
- `clinic.users.status`
- `clinic.branches.view`
- `clinic.memberships.view`
- `clinic.memberships.manage`
- `clinic.settings.view`
- `clinic.settings.update`

Until separate approval, clinic administrators must not be granted platform permissions or proposed clinic permissions. Platform routes remain platform-authority routes, and clinic-facing use must require a clinic or branch membership context that rejects cross-clinic and unauthorized-branch access.

## Revised protected administrator matrix

The implementation now defines 11 clinic-scoped permission identities and `platform.user_roles.manage`. The revised protected candidate matrix is:

- `platform_admin`: 26 grants.
- `clinic_admin`: 12 grants.
- `clinic_sub_admin`: 4 grants.
- Total: 42 grants.

The platform 26-grant candidate contains the original 19 baseline plus `platform.clinic_users.view`, `platform.clinic_users.manage`, `platform.user_branch_memberships.view`, `platform.user_branch_memberships.manage`, `platform.user_branch_roles.view`, `platform.user_branch_roles.manage`, and `platform.user_roles.manage`.

The clinic-super 12-grant candidate contains clinic dashboard, branch dashboard, four clinic-user operations, branch listing, two membership operations, two clinic-settings operations, and `clinic.genders.view`.

The clinic-sub 4-grant candidate contains branch dashboard, clinic user viewing, membership viewing, and `clinic.genders.view`.

The live database has zero grants for all three roles until a fresh protected approval for this revised 26/12/4 matrix is applied.

## Final 26/12/4 execution status

The persistent permission catalog preview has no pending changes. The persistent role-permission grant count remains 0 / 0 / 0 until a fresh owner-authenticated protected approval is created and executed.

Owner actions required in the actual application:

1. Authenticate as owner ID 1 using the existing password.
2. Open `/platform/security/administrator-baseline`.
3. Confirm the 26/12/4 matrix and affected identities:
    - `platform_admin`: users 2 and 4.
    - `clinic_admin`: user 5 and membership 1.
    - `clinic_sub_admin`: user 6 and membership 2.
4. Request a fresh baseline.
5. Enter the owner password in the password-only approval form.
   Do not enter or claim an MFA authenticator code for this local password contract.
6. Apply the approved batch before expiration.
7. Confirm the resulting database counts and signed audit records.

## Final acceptance attempt

As of this execution, no fresh protected baseline approval or role-permission application exists in the persistent database. The catalog preview reports no pending changes. Persistent role-permission counts remain 0 / 0 / 0, and no relevant approval or baseline-applied audit exists.

The owner session was not authenticated and confirmed by the current browser, so the application-level password approval could not be executed. Administrator login and browser acceptance for users 1, 4, 5, and 6 remains human-dependent.

Independent acceptance evidence passed: 29 backend tests with 927 assertions, 207 Vitest tests, 4 Node tests, TypeScript, production build, Pint, scoped PHPStan, zero formatting issues, and zero lint warnings or errors.

After persistent execution, human browser acceptance is still required for owner ID 1 and administrator IDs 4, 5, and 6. Existing passwords must not be reset or exposed.

## Final User Management and administrator acceptance

The live approval state is unchanged: zero approval requests, zero role-permission assignments, and no baseline-applied or granted permission audit. The catalog preview reports no pending catalog changes.

The active shared browser session is Clinic Super Administrator ID 5, so `/platform/security/administrator-baseline` is unauthorized for that session and cannot approve the batch. Owner ID 1 must authenticate and open the baseline page.

The final focused protected/user-management run passed 29 tests with 927 assertions. User Management has account details, profile settings, memberships, roles, effective permissions, audit history, search, filtering, sorting, pagination, and scoped navigation. Export is not applicable because no approved user export contract exists.

Frontend and static checks remain clean: 246 files formatted, 222 linted files with zero warnings/errors, 207 Vitest tests and 4 Node tests passed, TypeScript and production build passed.

Operational status remains:

## Administrator Baseline sidebar navigation

The `Roles & Permissions` sidebar group now includes the owner-only `Administrator Baseline` item at `/platform/security/administrator-baseline`.

Visibility uses the existing `manageRolePermissions` shared prop, backed by the existing `platform.role-permissions.manage` and owner authorization contract. Clinic and non-owner sessions do not receive the item.

The live unauthenticated route redirects to `/login`; authenticated non-owner sessions are denied. The route displays the current 0 / 0 / 0 counts and the proposed 26 / 12 / 4 matrix after owner authentication.

Focused sidebar and role-permission frontend tests passed 10 tests. Protected baseline and local-authentication tests passed 15 tests with 211 assertions.

- User Management: **95% implementation complete**, with live administrator browser acceptance pending.
- Administrator bootstrap: **75%** before persistent 26/12/4 execution.

Final implementation verification passed 29 backend tests with 927 assertions across revised baseline, clinic scoped routes, clinic users, and listing filtering. The 12-test clinic scoped suite passed 227 assertions. Frontend formatting and lint remain zero-warning/zero-error. A final 26/12/4 role grant application has not occurred.

Clinic-scoped route implementation is now registered:

- `GET /clinic/{clinic}/dashboard`
- `GET /clinic/{clinic}/users`
- `POST /clinic/{clinic}/users`
- `PUT /clinic/{clinic}/users/{account}`
- `PATCH /clinic/{clinic}/users/{account}/status`
- `GET /clinic/{clinic}/branches/{branch}/dashboard`
- `GET /clinic/{clinic}/branches/{branch}/users`

The clinic-wide routes require `EnsureClinicPermission` and the effective `clinic_admin` role for clinic-wide administration. Branch routes use `EnsureBranchPermission` and effective branch membership. Cross-clinic and sub-administrator clinic-wide access are rejected in disposable tests.

The permission catalog now contains the 11 approved clinic-scoped codes plus `platform.user_roles.manage`. Persistent role grants remain zero. A fresh protected approval for 26/12/4 is required before effective permissions can be applied.

## User Management completion

The existing `users` table is the profile model. It contains account identity, scope, active state, locale, presentation preferences, email verification state, MFA state, and last-login state. No separate user-profile table exists in the inspected schema.

Platform and clinic details routes are implemented:

- `/platform/security/users/{account}/details`
- `/platform/tenants/clinic-users/{account}/details`

Both display account data, effective permissions, memberships where applicable, and signed user audit history. Export is not applicable because no approved user export contract or route exists.

Branch membership and branch role services provide signed transactional lifecycle operations and reject cross-clinic, inactive, revoked, duplicate, and unauthorized changes through existing guards.

## Local password-only administrator baseline

The explicit local setting `LOCAL_ADMIN_BASELINE_AUTH_MODE=password` has been implemented. `.env.example` keeps the secure default `disabled`; the local `.env` enables password mode only for this local SQLite application. The mode is ignored outside `APP_ENV=local`, and is also constrained to SQLite and the repository's `database/database.sqlite` in the live environment. Baseline approval and execution reject non-loopback requests.

Security implications: local password mode replaces email verification and MFA proof only for the owner approval of this protected baseline. It does not relax ordinary login MFA challenges for accounts that already have confirmed MFA, password validation, active-account validation, owner authorization, exact impact revalidation, expiry, consumption, replay protection, signed audits, scope validation, or transaction rollback.

The baseline interface now displays a local-development notice and suppresses the authenticator-code field when password mode is active. Approval requires recent owner password confirmation and records `local_password_confirmation` as the authentication method. Execution requires a password-confirmed batch, a matching owner, and password confirmation within the existing password-confirmation timeout.

The live owner and three administrator accounts remain unverified for email and unconfirmed for MFA. No authentication timestamps or passwords were modified. Persistent baseline grants remain 0 / 0 / 0 until the owner completes the local password workflow in the interface.

Browser verification found an existing authenticated Clinic Super Administrator ID 5 session. The dashboard rendered and the account was correctly denied access to `/platform/security/users` and `/platform/tenants/clinic-users`. This session evidence is not a substitute for owner approval or persistent permission-grant verification.

## Verification

- Prior suites passed 117 backend tests with 2,236 assertions, and a later overlapping focused run passed 43 backend tests with 732 assertions and 13 frontend tests. These counts describe separate runs.
- The latest disposable SQLite administrator run passed 14 tests with 335 assertions. It covered activation through the existing services, a zero-cost price, signed audits, rollback, scope isolation, and repeatable seeding.
- The four targeted frontend files passed 13 tests. Scoped PHP syntax, Pint, PHPStan, frontend lint, TypeScript, and the frontend build passed. The build reported an optional font fallback warning.
- The final execution review reran 41 backend tests with 745 assertions and four frontend files with 13 passing tests. The backend run included administrator creation, existing protected workflow rejection and rollback, subscription and pricing rules, and authentication regressions. Local browser acceptance was not performed.
- The follow-up ran the administrator seeder and existing role-permission workflow suites on disposable SQLite. All 22 tests passed with 524 assertions.
- The Final Owner Authorization review ran the administrator seeder, role-permission workflow, clinic subscription, and plan price suites on disposable SQLite. All 30 tests passed with 692 assertions.
- After the owner decisions, 46 targeted tests passed with 844 assertions on disposable SQLite. The protected baseline tests covered authenticated request, MFA approval, application, both affected platform accounts, unexpected inactive assignments, expiry, replay, ordinary workflow restrictions, signed audits, and complete rollback on audit failure. Scoped PHP syntax, Pint, and PHPStan passed. No local browser acceptance was performed.
- The Clinic Super Administrator review ran 71 tests with 1,390 assertions on disposable SQLite. The separately run administrator file passed 17 tests with 371 assertions and overlaps the broader run. Coverage includes configurable identity, English locale, grace and expiry handling, invalid main branch data, missing role, signed audits, rollback, and unchanged reruns. Scoped PHP syntax, Pint, PHPStan, frontend lint, TypeScript, and the production build passed. The read-only local check confirmed eligible owner ID 1, current coverage, role ID 2 with zero grants, draft KBL and MAIN, and no clinic administrator account. The persistent seeder and browser acceptance were not run.
- The final bootstrap follow-up passed 69 tests with 1,139 assertions on disposable SQLite, separate from the earlier 46-test and 844-assertion run. Read-only inspection confirmed current coverage, draft entity 1, draft MAIN and KBL, grants of 0 / 0 / 0, active shared platform users 2 and 4, and no clinic administrator memberships. Owners and administrators still require manual authentication where applicable. No persistent records changed and no browser acceptance was performed.
- After legal confirmation, 11 persisted audit signatures verified before the transaction committed. These cover five legal, linkage, and activation events, and three account, membership, and role events for each new user. Each clinic administrator has one active primary MAIN membership, no platform role, and zero effective permissions. The branch access service denied both administrators access to other existing branches. No browser acceptance was performed in this execution.
- The updated impact snapshot implementation is present in `app/Services/RolePermissions/AdministratorBaseline.php`. It binds the live rollout to platform users 2 and 4, membership 1 for clinic user 5, and membership 2 for clinic user 6. The disposable `AdministratorBaselineTest` run passed 7 tests with 131 assertions, including exact application, replay, expiry, impact changes, and audit rollback. The disposable `AdministratorSeederTest` run passed 17 tests with 371 assertions.
- Read-only persistent verification found owner ID 1 unverified and without confirmed MFA. Users 4, 5, and 6 are active, unverified, and without MFA confirmation. Memberships 1 and 2 remain active and primary for users 5 and 6. The live role grant count remains 0 / 0 / 0. All 194 persisted audit records verified against the existing audit infrastructure.
- The root cause of zero persistent grants is the absence of a fresh protected baseline approval and execution: no approval rows exist in `role_permission_change_requests`. The owner must authenticate and use the explicitly enabled local password-only approval contract, then apply the batch. Email verification and new MFA enrollment remain optional for this local contract and were not fabricated. No persistent permission writes were made.
