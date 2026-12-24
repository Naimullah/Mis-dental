<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for session procedures (patient view, session view, procedure view and the action's own
 * permission). Performing and signing are also made only by the session's own dentist, checked by the service through
 * TreatmentPlanPolicy::isPrimaryDentist. Linking a plan item also needs plan item view at the branch.
 */
final class SessionProcedurePolicy
{
    /** Actions that only the session's own dentist may take, besides having the permission. */
    public const DENTIST_ACTIONS = ['perform', 'sign'];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_SESSION_PROCEDURES,
            'create' => Permission::CREATE_SESSION_PROCEDURES,
            'update' => Permission::UPDATE_SESSION_PROCEDURES,
            'perform' => Permission::PERFORM_SESSION_PROCEDURES,
            'sign' => Permission::SIGN_SESSION_PROCEDURES,
            'void' => Permission::VOID_SESSION_PROCEDURES,
            'teeth' => Permission::UPDATE_SESSION_PROCEDURES,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES, $required],
            $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /**
     * Setting the teeth of a procedure needs tooth view, tooth create to add and tooth update to remove (on top of the
     * procedure's own create or update permission, checked by authorize).
     */
    public function authorizeTeeth(User $actor, ClinicBranch $branch, bool $adds, bool $removes): void
    {
        $needed = [Permission::VIEW_PROCEDURE_TEETH];
        if ($adds) {
            $needed[] = Permission::CREATE_PROCEDURE_TEETH;
        }
        if ($removes) {
            $needed[] = Permission::UPDATE_PROCEDURE_TEETH;
        }
        abort_if(array_diff($needed, $this->access->permissions($actor, $branch)) !== [], 403);
    }

    public function mayViewTeeth(User $actor, ClinicBranch $branch): bool
    {
        return in_array(Permission::VIEW_PROCEDURE_TEETH, $this->access->permissions($actor, $branch), true);
    }

    public function mayViewPlanItems(User $actor, ClinicBranch $branch): bool
    {
        return in_array(Permission::VIEW_TREATMENT_PLAN_ITEMS, $this->access->permissions($actor, $branch), true);
    }
}
