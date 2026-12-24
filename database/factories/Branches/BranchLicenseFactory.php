<?php

namespace Database\Factories\Branches;

use App\Enums\ClinicLicenseStatus;
use App\Models\Branches\BranchLicense;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<BranchLicense> */
final class BranchLicenseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'license_number' => strtoupper(fake()->unique()->bothify('LIC-########')),
            'issuing_authority' => fake()->company(),
            'issued_on' => fake()->date(),
            'expires_on' => fake()->optional()->date(),
            'verification_status' => ClinicLicenseStatus::Pending,
            'document_storage_key' => 'branch-licenses/'.Str::uuid(),
            'created_at' => now(),
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }

    public function ofType(int $licenseTypeId): static
    {
        return $this->state(['license_type_id' => $licenseTypeId]);
    }
}
