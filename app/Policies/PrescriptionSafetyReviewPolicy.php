<?php

namespace App\Policies;

use App\Enums\PrescriptionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission as P;
use App\Models\Prescriptions\Prescription;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Prescriptions\PrescriptionDirectory;

final class PrescriptionSafetyReviewPolicy
{
    public function __construct(
        private readonly PrescriptionPolicy $parent,
        private readonly BranchMembershipAccess $access,
        private readonly PrescriptionDirectory $directory,
    ) {}

    /** @return array<string, bool> */
    public function grants(User $actor, ClinicBranch $branch): array
    {
        $permissions = $this->access->permissions($actor, $branch);
        $view = $this->parent->abilities($actor, $branch)['reviews'];
        $decide = $view && in_array(P::UPDATE_PRESCRIPTION_SAFETY_REVIEWS, $permissions, true);

        return [
            'view' => $view,
            'create' => $view && in_array(P::CREATE_PRESCRIPTION_SAFETY_REVIEWS, $permissions, true),
            'resolve' => $decide,
            'override' => $decide && in_array(P::OVERRIDE_PRESCRIPTION_SAFETY_REVIEWS, $permissions, true),
            'complete' => $decide && in_array(P::CREATE_PRESCRIPTION_SAFETY_REVIEWS, $permissions, true),
        ];
    }

    /** @return array<string, bool> */
    public function actions(User $actor, ClinicBranch $branch, Prescription $row): array
    {
        $can = $this->grants($actor, $branch);
        $parent = $this->parent->abilities($actor, $branch);
        $draft = $row->clinic_id === $branch->clinic_id && $row->branch_id === $branch->id
            && $row->status === PrescriptionStatus::Draft
            && $this->directory->patients($branch)->where('patients.id', $row->patient_id)
                ->whereNotIn('patients.status', ['merged', 'deceased'])->exists();
        $prescriber = $draft && (! $row->examination_id || $parent['examination']) && (! $row->session_id || $parent['session'])
            && $this->parent->isPrescriber($actor, $branch, $row->dentist_id);

        $can['create'] = $can['create'] && $draft;
        foreach (['resolve', 'override', 'complete'] as $action) {
            $can[$action] = $can[$action] && $prescriber;
        }

        return $can;
    }
}
