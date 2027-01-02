<?php

namespace Database\Factories\Tutorials;

use App\Models\Tutorials\TutorialProgress;
use App\Models\Tutorials\TutorialStep;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TutorialProgress> */
final class TutorialProgressFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => null,
            'user_id' => User::factory(),
            'step_code' => fn () => TutorialStep::factory()->withLanguage()->create(['is_active' => true])->step_code,
            'completed_at' => null,
        ];
    }
}
