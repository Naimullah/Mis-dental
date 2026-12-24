<?php

namespace Database\Factories\DentalFindings;

use App\Models\DentalFindings\DentalFinding;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic findings only, with plainly fake notes. Identity is guarded, so pass `clinic_id`, `branch_id`,
 * `examination_id`, `patient_id`, `finding_code` and `created_by` through `state` (the examination must belong to that
 * clinic, branch and patient). A new finding is always recorded; `withdrawn` moves it along the only allowed path.
 *
 * @extends Factory<DentalFinding>
 */
class DentalFindingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tooth_id' => null,
            'severity' => 'mild',
            'notes' => 'Synthetic finding note '.fake()->unique()->numberBetween(1, 999999),
            'recorded_at' => '2026-12-19 04:00:00',
            'status' => 'recorded',
        ];
    }

    public function withdrawn(int $userId): static
    {
        return $this->afterCreating(function (DentalFinding $finding) use ($userId): void {
            $now = now()->format('Y-m-d H:i:s');
            $finding->forceFill(['status' => 'withdrawn', 'withdrawn_at' => $now, 'withdrawn_by' => $userId, 'updated_at' => $now])->save();
        });
    }
}
