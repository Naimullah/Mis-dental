<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientBranchRequest;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PatientBranchRequestEventPolicy
{
    public function __construct(private PatientBranchRequestPolicy $parent, private BranchMembershipAccess $access) {}

    public function view(User $actor, ClinicBranch $branch): bool
    {
        return $this->parent->abilities($actor, $branch)['view']
            && in_array(Permission::VIEW_PATIENT_BRANCH_REQUEST_EVENTS, $this->access->permissions($actor, $branch), true);
    }

    public function create(User $actor, ClinicBranch $branch, PatientBranchRequest $row, string $event): bool
    {
        if ((int) $row->clinic_id !== (int) $branch->clinic_id) {
            return false;
        }
        $can = $this->parent->abilities($actor, $branch);
        $source = (int) $row->source_branch_id === (int) $branch->id;
        $destination = (int) $row->destination_branch_id === (int) $branch->id;

        return match ($event) {
            'created' => $can['create'] && $source,
            'submitted' => $can['update'] && $source,
            'cancelled' => $can['update'] && ($source || $destination),
            'accepted', 'rejected', 'started', 'completed' => $can['review'] && $destination,
            // A request list or action triggers the existing clinic-wide expiry sweep.
            'expired' => $can['view'] && $row->expires_at !== null && $row->expires_at->lte(now()->utc()),
            default => false,
        };
    }
}
