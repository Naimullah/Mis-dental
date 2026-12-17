<?php

namespace Database\Factories\ClinicServices;

use App\Models\ClinicServices\ClinicServiceTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The parent and language must already exist: pass `clinic_id`, `clinic_service_id` and `locale_code`.
 *
 * @extends Factory<ClinicServiceTranslation>
 */
class ClinicServiceTranslationFactory extends Factory
{
    protected $model = ClinicServiceTranslation::class;

    public function definition(): array
    {
        return [
            'display_name' => ucfirst(fake()->words(3, true)),
            'description' => null,
        ];
    }
}
