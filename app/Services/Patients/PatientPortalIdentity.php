<?php

namespace App\Services\Patients;

use App\Models\Users\User;

/**
 * Trusted portal integration only. Never infer identity from submitted IDs, names or staff roles.
 * The application has no verified patient-account directory yet.
 */
interface PatientPortalIdentity
{
    /** @return list<string> Current grants for this exact verified account, clinic and patient. */
    public function permissions(User $actor, int $clinicId, int $patientId): array;

    public function canSignAs(User $actor, int $clinicId, int $patientId, string $relationship, bool $guardian): bool;
}
