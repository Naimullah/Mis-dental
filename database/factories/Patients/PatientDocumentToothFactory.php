<?php

namespace Database\Factories\Patients;

use App\Models\Patients\PatientDocumentTooth;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic document tooth links only. Identity is guarded, so pass `clinic_id`, `document_id`, `tooth_id` and
 * `created_by` through `state`. The document must be active.
 *
 * @extends Factory<PatientDocumentTooth>
 */
final class PatientDocumentToothFactory extends Factory
{
    public function definition(): array
    {
        return ['created_at' => now()->utc()->toDateTimeString()];
    }
}
