<?php

namespace App\Models\Patients;

use App\Enums\PatientAllergySeverity;
use App\Enums\PatientAllergyStatus;
use App\Models\Clinics\Clinic;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientAllergyFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recorded allergy of a patient. Clinical text is kept as entered, hidden by default and never
 * written to logs or audit details. Rows are retired by status, not deleted.
 *
 * @property int $clinic_id
 * @property int $patient_id
 * @property string|null $substance_name
 * @property string|null $reaction
 * @property PatientAllergySeverity|null $severity
 * @property PatientAllergyStatus|null $status
 * @property CarbonImmutable|null $reviewed_at
 */
#[Hidden(['substance_name', 'reaction', 'severity', 'reviewed_at'])]
class PatientAllergy extends Model
{
    /** @use HasFactory<PatientAllergyFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'severity' => PatientAllergySeverity::class,
            'status' => PatientAllergyStatus::class,
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
