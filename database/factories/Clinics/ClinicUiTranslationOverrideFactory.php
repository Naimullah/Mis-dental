<?php

namespace Database\Factories\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicUiTranslationOverride;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClinicUiTranslationOverride> */
final class ClinicUiTranslationOverrideFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'locale_code' => 'en',
            'translation_key' => 'clinic.welcome',
            'message_text' => 'Welcome, :clinic',
            'review_status' => 'pending',
            'reviewed_by_user_id' => null,
        ];
    }
}
