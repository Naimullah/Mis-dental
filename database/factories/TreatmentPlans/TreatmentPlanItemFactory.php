<?php

namespace Database\Factories\TreatmentPlans;

use App\Models\TreatmentPlans\TreatmentPlanItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic treatment plan items only. Identity is guarded, so pass `clinic_id`, `branch_id`, `patient_id`, `plan_id`,
 * `diagnosis_id`, `clinic_service_id` and `created_by` through `state`. A new item is always proposed and gets its
 * first history event; `moved` follows the allowed path to a later state and records each event, as the service does.
 * The plan must be a draft when the item is made.
 *
 * @extends Factory<TreatmentPlanItem>
 */
class TreatmentPlanItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'estimated_fee' => '1500.0000',
            'currency_code' => 'AFN',
            'priority' => 1,
            'status' => 'proposed',
            'created_at' => '2026-12-19 04:00:00',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (TreatmentPlanItem $item): void {
            $this->event($item, null, 'proposed', (int) $item->created_by);
        });
    }

    /** @param  list<string>  $path  later states in order, for example ['accepted', 'done'] */
    public function moved(array $path, int $userId): static
    {
        return $this->afterCreating(function (TreatmentPlanItem $item) use ($path, $userId): void {
            $from = 'proposed';
            foreach ($path as $to) {
                $item->forceFill(['status' => $to, 'updated_at' => now()->format('Y-m-d H:i:s')])->save();
                $this->event($item, $from, $to, $userId);
                $from = $to;
            }
        });
    }

    private function event(TreatmentPlanItem $item, ?string $from, string $to, int $actor): void
    {
        DB::table('treatment_plan_item_events')->insert(['clinic_id' => $item->clinic_id, 'item_id' => $item->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
