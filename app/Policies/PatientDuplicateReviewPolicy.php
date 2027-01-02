<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PatientDuplicateReviewPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @param list<string> $granted
     * @return array{view: bool, create: bool, update: bool}
     */
    public function abilities(array $granted): array
    {
        $view = ! array_diff([P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PATIENT_DUPLICATE_REVIEWS], $granted);

        return [
            'view' => $view,
            'create' => $view && in_array(P::CREATE_PATIENT_DUPLICATE_REVIEWS, $granted, true),
            'update' => $view && in_array(P::UPDATE_PATIENT_DUPLICATE_REVIEWS, $granted, true),
        ];
    }

    public function view(User $actor, ClinicBranch $branch): bool
    {
        return $this->abilities($this->access->permissions($actor, $branch))['view'];
    }

    public function create(User $actor, ClinicBranch $branch): bool
    {
        return $this->abilities($this->access->permissions($actor, $branch))['create'];
    }

    public function update(User $actor, ClinicBranch $branch): bool
    {
        return $this->abilities($this->access->permissions($actor, $branch))['update'];
    }
}
