<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicLegalEntityStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;

/** Activation rule: a clinic can only be activated once it has an active main branch. */
class MainBranchCheck
{
    public function hasActiveMainBranch(Clinic $clinic): bool
    {
        return ClinicBranch::query()
            ->where('clinic_id', $clinic->getKey())
            ->where('is_main_branch', true)
            ->where('status', BranchStatus::Active->value)
            ->whereHas('legalEntity', fn ($entity) => $entity
                ->where('clinic_id', $clinic->getKey())
                ->where('registration_status', ClinicLegalEntityStatus::Registered->value))
            ->exists();
    }
}
