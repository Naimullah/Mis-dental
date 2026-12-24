<?php

namespace Database\Factories\TreatmentPlans;

use App\Models\TreatmentPlans\TreatmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic treatment plans only, with plainly fake notes. Identity is guarded, so pass `clinic_id`, `branch_id`,
 * `patient_id`, `primary_dentist_id`, `plan_no`, `plan_date` and `created_by` through `state`. A new plan is always a
 * draft and gets its first history event; `moved` follows the allowed path to a later state and records each event, as
 * the service does (pass `consent_id` through `state` before moving past draft).
 *
 * @extends Factory<TreatmentPlan>
 */
class TreatmentPlanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'notes' => 'Synthetic plan note '.fake()->unique()->numberBetween(1, 999999),
            'status' => 'draft',
            'consent_id' => null,
            'plan_date' => '2026-12-19',
            'created_at' => '2026-12-19 04:00:00',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (TreatmentPlan $plan): void {
            $this->event($plan, null, 'draft', (int) $plan->created_by);
        });
    }

    /** @param  list<string>  $path  later states in order, for example ['proposed', 'accepted'] */
    public function moved(array $path, int $userId): static
    {
        return $this->afterCreating(function (TreatmentPlan $plan) use ($path, $userId): void {
            $from = 'draft';
            foreach ($path as $to) {
                $plan->forceFill(['status' => $to, 'updated_at' => now()->format('Y-m-d H:i:s')])->save();
                $this->event($plan, $from, $to, $userId);
                $from = $to;
            }
        });
    }

    private function event(TreatmentPlan $plan, ?string $from, string $to, int $actor): void
    {
        DB::table('treatment_plan_events')->insert(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
