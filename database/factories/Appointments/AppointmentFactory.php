<?php

namespace Database\Factories\Appointments;

use App\Models\Appointments\Appointment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic appointments only. Needs existing clinic, branch, patient, dentist, clinic service and user: pass
 * `clinic_id`, `branch_id`, `patient_id`, `dentist_id`, `clinic_service_id`, `created_by` and `appointment_no`
 * (or use `forBranch`). Identity and status are guarded attributes, so they are set through `state`.
 *
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'appointment_no' => 'AP-'.fake()->unique()->numerify('######'),
            'starts_at' => '2026-12-19 03:30:00',
            'ends_at' => '2026-12-19 04:00:00',
            'status' => 'confirmed',
            'source' => 'staff',
            'pending_expires_at' => null,
            'room_id' => null,
            'reason' => null,
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }

    public function pending(string $expiresAt): static
    {
        return $this->state(['status' => 'pending', 'pending_expires_at' => $expiresAt]);
    }

    public function walkIn(): static
    {
        return $this->state(['status' => 'arrived', 'source' => 'walk_in']);
    }
}
