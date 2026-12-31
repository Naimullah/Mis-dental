<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for treatment plan items (patient view, plan view, item view and the action's own
 * permission). The dentist actions (add, edit, mark done) are also made only by the plan's primary dentist, checked by
 * the service through TreatmentPlanPolicy::isPrimaryDentist. Cancelling needs only its permission. Showing or linking a
 * diagnosis also needs diagnoses view at the branch.
 */
final class TreatmentPlanItemPolicy
{
    /** Actions that only the plan's primary dentist may take, besides having the permission. */
    public const DENTIST_ACTIONS = ['create', 'update', 'complete'];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_TREATMENT_PLAN_ITEMS,
            'create' => Permission::CREATE_TREATMENT_PLAN_ITEMS,
            'update' => Permission::UPDATE_TREATMENT_PLAN_ITEMS,
            'complete' => Permission::PROGRESS_TREATMENT_PLAN_ITEMS,
            'cancel' => Permission::CANCEL_TREATMENT_PLAN_ITEMS,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::VIEW_TREATMENT_PLAN_ITEMS, $required],
            $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /** Teeth of an item: view always, create to add one and update to remove one, on top of the item's own permission. */
    public function authorizeTeeth(User $actor, ClinicBranch $branch, bool $adds, bool $removes): void
    {
        $required = [Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, ...($adds ? [Permission::CREATE_TREATMENT_PLAN_ITEM_TEETH] : []),
            ...($removes ? [Permission::UPDATE_TREATMENT_PLAN_ITEM_TEETH] : [])];
        abort_if(array_diff($required, $this->access->permissions($actor, $branch)) !== [], 403);
    }

    public function mayViewTeeth(User $actor, ClinicBranch $branch): bool
    {
        return in_array(Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, $this->access->permissions($actor, $branch), true);
    }

    public function mayViewDiagnoses(User $actor, ClinicBranch $branch): bool
    {
        return in_array(Permission::VIEW_DIAGNOSES, $this->access->permissions($actor, $branch), true);
    }
}
