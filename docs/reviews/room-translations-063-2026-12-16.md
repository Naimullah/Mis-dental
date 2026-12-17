# 063 clinic_room_translations | SQLite | 16 December 2026

The owner replied “approve” to the inspection, SQLite prerequisite confirmation for 062 and additive proposal. Clinics and locales have SQLite acceptance dated 5 and 7 December. See [062 inspection](rooms-062-step1-inspection-2026-12-16.md) and [locales acceptance](currencies-locales-sqlite-acceptance-2026-12-07.md). Neither legacy SQLite file nor the searched legacy code exposed a matching table. Legacy PostgreSQL fields remain unverified. No data imported.

- [x] 01 Inspection accepted
- [x] 02 Schema approved
- [ ] 03–10 Migration, model, integrity, validation, service, authorization, audit and HTTP implemented. Owner acceptance pending.
- 11–15 and 21 N/A. Names are edited per room, with no separate translation collection screen or export. Room listing controls remain on the parent.
- [ ] 16–20 Room editor, create, update, archive, restore and localization implemented. Owner acceptance pending.
- [ ] 22 Automated evidence available. Owner acceptance pending.
- [ ] 23 Interactive owner acceptance pending
- [ ] 24 Final sign-off pending

## Review and verification

Reviewed the scoped changes including new untracked files in the shared working tree. The migration adds the four requested columns, timestamps, archive marker, composite identity, tenant FK, indexes and retention triggers. No downstream translation dependencies were identified. Active translations block room archival. Archived translations remain reserved and cannot be restored under an archived room. The permission catalog grants no roles automatically. Demo seeding is opt-in.

- In-memory SQLite, php vendor/bin/phpunit --filter ClinicRoom passed 20 tests and 389 assertions. Includes lifecycle, audit rollback, seed repeatability, duplicate language, default and base fallback, cross-branch and cross-clinic attempts, retained rows and parent archival.
- Vite+ room and translation component suites reported 11 passing tests in two files. Checked editor direction, read-only controls and archive submission in three languages.
- Headless Edge with fixture Inertia props at 360 px rendered English LTR, Dari and Pashto RTL without horizontal overflow.

## Authenticated verification on 17 December 2026

After rebuilding the frontend, headless Edge displayed Scheduling and marked Rooms as current inside the translation editor. An authorized user created and renamed a translation, archived it, saw the base room name, restored it and confirmed the restored name after reload. A second account without translation permission received HTTP 403 and the access-denied screen. Read-only inspection of disposable SQLite confirmed all four audit events. The sidebar, room and translation suites passed 19 tests. Final owner acceptance remains open.

For acceptance, open a branch room’s Translations action with an authorized staff account. Add a language, rename it, archive and restore it. Verify the default name when a language is missing and verify denial with an unauthorized account. Confirm the audit history before closing. No persistent migration or deployment performed. Table 064 untouched.
