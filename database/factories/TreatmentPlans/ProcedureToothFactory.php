<?php

namespace Database\Factories\TreatmentPlans;

use App\Models\TreatmentPlans\ProcedureTooth;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic procedure tooth links only. Identity is guarded, so pass `clinic_id`, `procedure_id`, `tooth_id` and
 * `created_by` through `state`. The procedure must be planned in a planned or in-progress session.
 *
 * @extends Factory<ProcedureTooth>
 */
class ProcedureToothFactory extends Factory
{
    public function definition(): array
    {
        return ['created_at' => '2026-12-19 04:00:00'];
    }
}
