<?php

namespace Database\Factories\Clinics;

use App\Models\Clinics\ClinicSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic clinic settings only. A clinic has exactly one settings row and clinic creation already makes it, so
 * pass an existing clinic that has none through `forClinic()`. Defaults match the database: everything off,
 * FDI numbering, A4 paper, patient grants required.
 *
 * @extends Factory<ClinicSetting>
 */
class ClinicSettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'online_booking_enabled' => false,
            'patient_portal_enabled' => false,
            'cross_branch_patient_access_enabled' => false,
            'require_patient_grant' => true,
            'appointment_buffer_minutes' => 0,
            'default_dental_numbering_code' => 'fdi',
            'default_paper_size' => 'A4',
        ];
    }

    public function forClinic(int $clinicId): static
    {
        return $this->state(['clinic_id' => $clinicId]);
    }

    public function sharingAcrossBranches(): static
    {
        return $this->state(['cross_branch_patient_access_enabled' => true]);
    }
}
