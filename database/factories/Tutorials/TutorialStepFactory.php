<?php

namespace Database\Factories\Tutorials;

use App\Models\Tutorials\TutorialStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TutorialStep> */
final class TutorialStepFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return ['step_code' => fake()->unique()->bothify('demo.????####'), 'sort_order' => 10,
            'applies_to_role' => '*', 'is_active' => false];
    }

    public function withLanguage(string $locale = 'en'): static
    {
        return $this->afterCreating(function (TutorialStep $step) use ($locale): void {
            $step->translations()->create(['locale_code' => $locale, 'title' => 'Demo step', 'description' => 'Start here.']);
        });
    }
}
