<?php

namespace App\Models\Patients;

use App\Enums\PatientCommunicationType;
use App\Models\Clinics\Clinic;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientCommunicationMethodFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Contact values are personal data: hidden by default and never written to logs or audit details.
 *
 * @property int $clinic_id
 * @property int $patient_id
 * @property PatientCommunicationType|null $method_type
 * @property string|null $value
 * @property string|null $normalized_value
 * @property bool $is_primary
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $deleted_at
 */
#[Hidden(['value', 'normalized_value'])]
class PatientCommunicationMethod extends Model
{
    /** @use HasFactory<PatientCommunicationMethodFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = ['is_primary' => false];

    protected function casts(): array
    {
        return [
            'method_type' => PatientCommunicationType::class,
            'is_primary' => 'boolean',
            'verified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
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
