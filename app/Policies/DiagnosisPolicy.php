<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

/**
 * Branch permission check for diagnoses (patient view, diagnosis view and the action's own permission), and the rule that
 * only the diagnosing dentist (the user linked to that dentist's employee record) records or changes a diagnosis.
 */
final class DiagnosisPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_DIAGNOSES,
            'create' => Permission::CREATE_DIAGNOSES,
            'confirm' => Permission::CONFIRM_DIAGNOSES,
            'resolve' => Permission::RESOLVE_DIAGNOSES,
            'void' => Permission::VOID_DIAGNOSES,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_DIAGNOSES, $required],
            $this->access->permissions($actor, $branch)) !== [], 403);
    }

    public function isDiagnosingDentist(User $actor, ClinicBranch $branch, int $dentistId): bool
    {
        return DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'd.id' => $dentistId, 'd.professional_status' => 'active',
                'e.clinic_id' => $branch->clinic_id, 'e.user_id' => $actor->id, 'e.status' => 'active'])->exists();
    }
}
