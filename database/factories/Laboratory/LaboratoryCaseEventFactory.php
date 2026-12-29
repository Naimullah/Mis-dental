<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryCaseEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryCaseEvent> */
final class LaboratoryCaseEventFactory extends Factory
{
    protected $model = LaboratoryCaseEvent::class;

    /**
     * The first event of a newly ordered case. Pass clinic_id, case_id and actor_user_id.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['previous_status' => null, 'new_status' => 'ordered', 'occurred_at' => now()->utc()->format('Y-m-d H:i:s')];
    }
}
