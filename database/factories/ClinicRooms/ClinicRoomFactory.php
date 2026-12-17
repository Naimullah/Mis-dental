<?php

namespace Database\Factories\ClinicRooms;

use App\Models\ClinicRooms\ClinicRoom;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic rooms only. Needs an existing clinic branch: pass `clinic_id` and `branch_id`, or use `forBranch`.
 *
 * @extends Factory<ClinicRoom>
 */
class ClinicRoomFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('RM-[A-Z0-9]{8}'),
            'name' => 'Synthetic room '.fake()->unique()->numerify('####'),
            'room_type' => 'TREATMENT',
            'is_active' => true,
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }
}
