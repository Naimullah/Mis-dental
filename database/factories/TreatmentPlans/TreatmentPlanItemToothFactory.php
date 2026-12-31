<?php

namespace Database\Factories\TreatmentPlans;

use App\Models\TreatmentPlans\TreatmentPlanItemTooth;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic treatment plan item tooth links only. Identity is guarded, so pass `clinic_id`, `plan_item_id`, `tooth_id`
 * and `created_by` through `state`. The item must be proposed in a draft plan.
 *
 * @extends Factory<TreatmentPlanItemTooth>
 */
class TreatmentPlanItemToothFactory extends Factory
{
    public function definition(): array
    {
        return ['created_at' => '2026-12-19 04:00:00'];
    }
}
