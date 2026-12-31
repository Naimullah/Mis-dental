<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/** Default deny: every ability needs patient view plus its own code on the branch the actor is working in. */
final class PatientBranchRequestPolicy
{
    private const ABILITIES = [
        'view' => P::VIEW_PATIENT_BRANCH_REQUESTS,
        'create' => P::CREATE_PATIENT_BRANCH_REQUESTS,
        'update' => P::UPDATE_PATIENT_BRANCH_REQUESTS,
        'review' => P::REVIEW_PATIENT_BRANCH_REQUESTS,
        'sensitive' => P::VIEW_SENSITIVE_PATIENT_DATA,
    ];

    public function __construct(private readonly BranchMembershipAccess $membership) {}

    /** @return array{view: bool, create: bool, update: bool, review: bool, sensitive: bool} */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $held = $actor->scope === 'clinic' && $actor->is_active ? $this->membership->permissions($actor, $branch) : [];
        $base = in_array(P::VIEW_PATIENTS, $held, true) && in_array(P::VIEW_PATIENT_BRANCH_REQUESTS, $held, true);

        return array_map(fn (string $code): bool => $base && in_array($code, $held, true), self::ABILITIES);
    }
}
