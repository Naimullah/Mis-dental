# User Management Acceptance

## Implemented

- Platform and clinic account listings
- Platform and clinic account details
- Existing profile settings
- Branch membership listing and lifecycle
- Branch role assignment and removal
- Platform role assignment
- Effective platform and branch permission resolution
- Signed account and membership audit history
- Scope and branch isolation
- English, Dari and Pashto frontend formatting

## Not implemented or not approved

- User export: no existing approved export contract or route was found in the user listing modules.
- Separate profile table: none exists in the inspected approved schema; profile fields are the existing `users` fields and settings preferences.
- Direct user-permission assignments: not used; effective permissions resolve through platform roles or branch roles.

## Verification

- Membership and role suites: 48 tests, 1226 assertions passed in the final combined user-management run.
- Final membership/role rerun: 15 tests, 348 assertions passed.
- Frontend: 207 Vitest tests plus 4 Node tests passed.
- Scoped user-management PHPStan passed.
- TypeScript passed.
- Production build passed.
- Frontend formatting and lint passed with zero issues.
- Platform and clinic account details were added with effective permissions and signed audit history.
- Profile management uses existing `users` fields and presentation preferences; no profile table exists.
- Export was not approved or implemented; no user export route exists.

## Remaining acceptance

Persistent administrator role-permission grants remain 0 / 0 / 0. Human owner approval and persistent browser sessions are required for full administrator acceptance.

## Scoped details and account status

- Platform details: `GET /platform/security/users/{account}/details`
- Global clinic details: `GET /platform/tenants/clinic-users/{account}/details`
- Clinic-scoped details: `GET /clinic/{clinic}/users/{account}`
- Branch-scoped details: `GET /clinic/{clinic}/branches/{branch}/users/{account}`

Clinic and branch details verify active clinic/branch ownership and deny cross-clinic or unassigned-account access. Profile photos and direct user-permission assignments are not approved because no supported schema or contract exists.
