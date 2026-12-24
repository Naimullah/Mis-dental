<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

/**
 * Branch permission check for treatment plans (patient view, plan view and the action's own permission), and the rule that
 * the dentist actions (create, edit, propose, start, complete, revise) are made by the plan's primary dentist, meaning the
 * user linked to that dentist's employee record. Accepting or rejecting records the patient's decision and cancelling
 * closes a plan out, so those need only their permission.
 */
final class TreatmentPlanPolicy
{
    /** Actions that only the primary dentist may take, besides having the permission. */
    public const DENTIST_ACTIONS = ['create', 'update', 'propose', 'start', 'complete', 'revise'];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_TREATMENT_PLANS,
            'create' => Permission::CREATE_TREATMENT_PLANS,
            'update' => Permission::UPDATE_TREATMENT_PLANS,
            'propose' => Permission::PROPOSE_TREATMENT_PLANS,
            'accept' => Permission::ACCEPT_TREATMENT_PLANS,
            'reject' => Permission::REJECT_TREATMENT_PLANS,
            'start', 'complete' => Permission::PROGRESS_TREATMENT_PLANS,
            'cancel' => Permission::CANCEL_TREATMENT_PLANS,
            'revise' => Permission::REVISE_TREATMENT_PLANS,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, $required],
            $this->access->permissions($actor, $branch)) !== [], 403);
    }

    public function isPrimaryDentist(User $actor, ClinicBranch $branch, int $dentistId): bool
    {
        return DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'd.id' => $dentistId, 'd.professional_status' => 'active',
                'e.clinic_id' => $branch->clinic_id, 'e.user_id' => $actor->id, 'e.status' => 'active'])->exists();
    }
}
