<?php

namespace Database\Factories\Appointments;

use App\Enums\AppointmentHoldStatus;
use App\Models\Appointments\AppointmentHold;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Supply existing clinic, branch, dentist and patient IDs from the same tenant.
 *
 * @extends Factory<AppointmentHold>
 */
class AppointmentHoldFactory extends Factory
{
    public function definition(): array
    {
        $now = now('UTC')->startOfSecond();
        $start = $now->copy()->addDay()->startOfHour();

        return [
            'room_id' => null,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(30),
            'expires_at' => $now->addMinutes(30),
            'hold_token_hash' => hash('sha256', random_bytes(32)),
            'status' => AppointmentHoldStatus::Held,
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }
}
