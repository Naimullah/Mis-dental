<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for treatment sessions (patient view, session view and the action's own permission). The
 * clinical actions (start, complete, sign) are also made only by the session's own dentist, checked by the service
 * through TreatmentPlanPolicy::isPrimaryDentist. Linking a treatment plan also needs plan view at the branch.
 */
final class TreatmentSessionPolicy
{
    /** Actions that only the session's own dentist may take, besides having the permission. */
    public const DENTIST_ACTIONS = ['start', 'complete', 'sign'];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_TREATMENT_SESSIONS,
            'create' => Permission::CREATE_TREATMENT_SESSIONS,
            'update' => Permission::UPDATE_TREATMENT_SESSIONS,
            'start', 'complete' => Permission::PROGRESS_TREATMENT_SESSIONS,
            'sign' => Permission::SIGN_TREATMENT_SESSIONS,
            'cancel' => Permission::CANCEL_TREATMENT_SESSIONS,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, $required], $this->access->permissions($actor, $branch)) !== [], 403);
    }

    public function mayViewPlans(User $actor, ClinicBranch $branch): bool
    {
        return in_array(Permission::VIEW_TREATMENT_PLANS, $this->access->permissions($actor, $branch), true);
    }
}
