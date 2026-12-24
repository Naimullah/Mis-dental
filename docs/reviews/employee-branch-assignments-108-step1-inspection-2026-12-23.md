# 108 employee_branch_assignments | Step 1 inspection and Step 2 proposal | 23 December 2026

No file other than this note has been changed for table 108.

## Step 1 findings

**Legacy table:** none found in `D:\dental\dentalMIS` (database, models, docs; the legacy dev database has no assignment, employee or staff table).

**Dependencies:** `clinics`, `clinic_branches`, `employees`, `positions` exist and are in use. This session knows of no separate written sign-off record for them.

**Already built (T05.07):**
- Migration `database/migrations/staff/2026_11_30_230000_create_employee_branch_assignments_table.php`: the sheet's nine columns; composite foreign keys keeping employee, branch and position in one clinic; dates checked; one active primary per employee; triggers blocking overlaps, edits to history and deletes; PostgreSQL branch written, never run.
- Service `EmployeeAssignments` (create, update, end, cancel; transaction and locks; closed clinic or branch and terminated employee refused; dentist work blocks ending or cancelling; audits `clinic.assignment_created|updated|ended|cancelled`), controller, routes with `platform.employee_assignments.view` / `.manage`, React page (all 28 translation keys in Dari and Pashto, right to left).

**Checks now:** `EmployeeTest` 5 of 5 pass; Pint clean; PHPStan 14 typing findings.

## Differences from the sheet and gaps

1. **States:** the sheet proposes `planned`, `active`, `ended`. Built: `active`, `ended`, `cancelled`. A future-dated assignment is stored as `active`; there is no `planned`.
2. **Allowed changes as built:** active to ended (with an end date not before the start), active to cancelled. Ended and cancelled are final.
3. **No model, factory, PHP enum or form request** (validation sits in the controller).
4. **Screen:** no loading indicator and no note for view-only users.
5. **Access:** flat platform-wide permission, not limited to the signed-in clinic's admins and branches.
6. **Tests:** no assertion on assignment audit records; a foreign branch or position is not tested over HTTP; view-only versus manage is not tested for assignments; no acceptance test.

## Step 2 proposal

1. **States:** keep `active`, `ended`, `cancelled` as stored, with the changes in point 2 above. Show "Planned" on screen for an active assignment that has not started. No schema change and no activation job.
2. Add `EmployeeAssignmentStatus` enum, a model and a factory, and a form request; same rules.
3. Add the loading indicator and view-only note; translate any new labels.
4. Keep the flat platform gate, as you approved for earlier tables. "A user without that branch" then means a user without the permission.
5. Add an acceptance test for the sheet's five cases, and typing-only PHPStan fixes.
6. No migration change. Delete/restore: N/A (end and cancel stand in; a new assignment is a new authorization). Exports: N/A.

**Note:** another session is building table 107 and is editing nearby employee files. I will keep to assignment files and re-read any shared file before touching it.

Waiting for your written approval before changing any file.


## Step 2 approval and work | 23 December 2026

The owner replied **"Approve as recommended"**: all six points approved.

**Done (no migration change):**
- `EmployeeAssignmentStatus` enum, `EmployeeBranchAssignment` model and factory, `SaveEmployeeAssignmentRequest` (replaces the controller's inline rules; same rules).
- Screen: "Planned" for an active assignment not yet started (display only; the status filter still lists it under Active), loading notice, view-only note; Dari and Pashto for the new strings (machine drafted).
- Typing fixes in the service; `@property string $status` added to `Employee`.
- New `EmployeeAssignmentAcceptanceTest` (5 tests: create and update audited; another clinic's employee, branch or position not linked; invalid state changes refused; another clinic cannot read or change; no permission denied and viewer cannot change), one page test.

**Checks:** acceptance 5 pass (71 assertions); employee and dentist tests 34 pass; Pint and PHPStan clean on the files above; Vitest 514 of 515 (table 094's known case); build passes. Full PHP suite 1785 tests: 1689 passed, 87 old-path errors, 4 known `AdministratorBaselineTest` failures and the known `UserRoleTest` failure.

**Not done:** no browser check; PostgreSQL never run; native translation review. The development database needed no change.

Proposed for acceptance: 01–18, 20, 22, 23. N/A: 19 (end and cancel stand in), 21 (no export).


## Close | 23 December 2026

The owner replied **"Accept and close 108"**: checkpoints 01–18, 20, 22 and 23 accepted; 19 and 21 N/A; 24 accepted with this entry. Table 108 `employee_branch_assignments` is closed.

Carried forward: no browser check; PostgreSQL never run; Dari and Pashto strings need native review. Next table on the sheet: 109 `specialties`.
