<?php

namespace Database\Factories\Clinics;

use App\Models\Clinics\ClinicTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic clinic translations only. The key is the clinic and the language, and the service writes rows
 * through the query builder, so this factory is for fixtures: pass an existing clinic and an existing
 * language through `forClinic()`. Use `removed()` for a soft-removed row.
 *
 * @extends Factory<ClinicTranslation>
 */
class ClinicTranslationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'display_name' => 'Test clinic '.fake()->unique()->numerify('####'),
            'public_description' => null,
        ];
    }

    public function forClinic(int $clinicId, string $localeCode): static
    {
        return $this->state(['clinic_id' => $clinicId, 'locale_code' => $localeCode]);
    }

    public function removed(): static
    {
        return $this->state(['deleted_at' => now()]);
    }
}
