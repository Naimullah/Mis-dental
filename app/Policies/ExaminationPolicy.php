<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

final class ExaminationPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_EXAMINATIONS,
            'create' => Permission::CREATE_EXAMINATIONS,
            'update' => Permission::UPDATE_EXAMINATIONS,
            'sign' => Permission::SIGN_EXAMINATIONS,
            'amend' => Permission::AMEND_EXAMINATIONS,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, $required],
            $this->access->permissions($actor, $branch)) !== [], 403);
    }

    public function isExaminer(User $actor, ClinicBranch $branch, int $dentistId): bool
    {
        return DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
            ->where(['d.clinic_id' => $branch->clinic_id, 'd.id' => $dentistId, 'd.professional_status' => 'active',
                'e.clinic_id' => $branch->clinic_id, 'e.user_id' => $actor->id, 'e.status' => 'active'])->exists();
    }
}
