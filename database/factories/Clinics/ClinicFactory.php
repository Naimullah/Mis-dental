<?php

namespace Database\Factories\Clinics;

use App\Enums\ClinicFacilityType;
use App\Enums\ClinicOwnershipType;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Test data only: it writes the row directly, without the settings, main branch or audit
 * record that ClinicService creates.
 *
 * @extends Factory<Clinic>
 */
class ClinicFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => 'CL-'.fake()->unique()->numerify('######'),
            'name' => fake()->company(),
            'short_name' => null,
            'facility_type' => ClinicFacilityType::DentalClinic->value,
            'ownership_type' => ClinicOwnershipType::Private->value,
            'status' => ClinicStatus::Draft,
            'default_locale_code' => function (): string {
                DB::table('locales')->insertOrIgnore([
                    'code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true,
                ]);

                return 'en';
            },
        ];
    }
}
