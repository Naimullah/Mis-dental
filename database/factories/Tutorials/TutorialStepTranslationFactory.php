<?php

namespace Database\Factories\Tutorials;

use App\Models\Tutorials\TutorialStep;
use App\Models\Tutorials\TutorialStepTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TutorialStepTranslation> */
final class TutorialStepTranslationFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'tutorial_step_id' => TutorialStep::factory(),
            'locale_code' => 'en',
            'title' => 'Demo step',
            'description' => 'Start here.',
        ];
    }
}
