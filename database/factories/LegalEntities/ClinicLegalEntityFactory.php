<?php

namespace Database\Factories\LegalEntities;

use App\Models\LegalEntities\ClinicLegalEntity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic legal entities only. Clinic and status are guarded, so pass `clinic_id` through `forClinic()`; the
 * clinic and country (default `AF`) must already exist. A plain entity is a draft with no tax identifier; the
 * `registered()` and `retired()` states insert a finished row for fixtures and do not go through the audited
 * lifecycle. The identifier, when asked for, is a synthetic value.
 *
 * @extends Factory<ClinicLegalEntity>
 */
final class ClinicLegalEntityFactory extends Factory
{
    public function definition(): array
    {
        return [
            'country_code' => 'AF',
            'legal_name' => 'Synthetic Dental '.fake()->unique()->numerify('######').' Ltd',
            'registration_number' => null,
            'registered_at' => null,
        ];
    }

    public function forClinic(int $clinicId): static
    {
        return $this->state(['clinic_id' => $clinicId]);
    }

    public function registered(): static
    {
        return $this->state(fn (): array => [
            'registration_status' => 'registered',
            'registration_number' => 'SYN-'.fake()->unique()->numerify('######'),
            'registered_at' => '2020-01-01',
        ]);
    }

    public function retired(): static
    {
        return $this->registered()->state(['registration_status' => 'retired']);
    }

    public function withTaxIdentifier(string $value = 'SYNTHETIC-TAX-0001'): static
    {
        return $this->state(['tax_identifier_encrypted' => $value]);
    }
}
