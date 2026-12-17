<?php

namespace Database\Factories\DentistSchedules;

use App\Models\DentistSchedules\DentistSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic schedules only. Needs an existing branch and dentist: pass `clinic_id`, `branch_id` and `dentist_id`,
 * or use `forDentist`. Identity and status are guarded attributes, so they are set through `state`.
 *
 * @extends Factory<DentistSchedule>
 */
class DentistScheduleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'weekday' => 1,
            'starts_at_local' => '08:00',
            'ends_at_local' => '12:00',
            'slot_minutes' => 30,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'status' => 'inactive',
            'room_id' => null,
        ];
    }

    public function forDentist(int $clinicId, int $branchId, int $dentistId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId, 'dentist_id' => $dentistId]);
    }

    public function active(): static
    {
        return $this->state(['status' => 'active']);
    }
}
