<?php

namespace App\Models\Patients;

use App\Enums\PatientMedicationStatus;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientMedicationFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A medication taken by a patient. The name, dose and frequency are clinical text kept exactly as
 * entered (trimmed only): hidden by default and never written to logs or audit details.
 * Rows are retired by status, not deleted.
 *
 * @property int $clinic_id
 * @property int $patient_id
 * @property string|null $medication_name
 * @property string|null $dose_text
 * @property string|null $frequency_text
 * @property CarbonImmutable|null $started_on
 * @property CarbonImmutable|null $ended_on
 * @property PatientMedicationStatus|null $status
 * @property int $recorded_by
 */
#[Hidden(['medication_name', 'dose_text', 'frequency_text'])]
class PatientMedication extends Model
{
    /** @use HasFactory<PatientMedicationFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'status' => PatientMedicationStatus::class,
            'started_on' => 'immutable_date:Y-m-d',
            'ended_on' => 'immutable_date:Y-m-d',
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

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
