<?php

namespace Database\Factories\Branches;

use App\Models\Branches\ClinicBranch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic branches only. Branches normally come from BranchService; this factory inserts fixtures
 * directly, so the states do not walk the lifecycle. Pass an existing clinic through `forClinic()`.
 * `active()` also needs a registered legal entity of the same clinic (`withLegalEntity()`), as the
 * database requires.
 *
 * @extends Factory<ClinicBranch>
 */
class ClinicBranchFactory extends Factory
{
    protected $model = ClinicBranch::class;

    public function definition(): array
    {
        return [
            'code' => 'BR'.fake()->unique()->numerify('####'),
            'name' => 'Test branch '.fake()->unique()->numerify('####'),
            'country_iso2' => 'AF',
            'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN',
            'default_locale_code' => 'en',
            'status' => 'draft',
            'is_main_branch' => false,
            'legal_entity_id' => null,
            'opened_on' => null,
        ];
    }

    public function forClinic(int $clinicId): static
    {
        return $this->state(['clinic_id' => $clinicId]);
    }

    public function withLegalEntity(int $legalEntityId): static
    {
        return $this->state(['legal_entity_id' => $legalEntityId]);
    }

    public function active(): static
    {
        return $this->state(['status' => 'active']);
    }

    public function suspended(): static
    {
        return $this->state(['status' => 'suspended']);
    }

    public function closed(): static
    {
        return $this->state(['status' => 'closed']);
    }

    public function main(): static
    {
        return $this->state(['is_main_branch' => true]);
    }
}
