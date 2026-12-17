<?php

namespace App\Models\Patients;

use App\Enums\PatientContactRelationship;
use App\Enums\PatientContactType;
use App\Models\Clinics\Clinic;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientContactFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Relatives and emergency contacts of a patient. Name, phone and email are personal data:
 * hidden by default and never written to logs or audit details.
 *
 * @property int $clinic_id
 * @property int $patient_id
 * @property string|null $contact_name
 * @property PatientContactRelationship|null $relationship
 * @property PatientContactType|null $contact_type
 * @property string|null $phone_e164
 * @property string|null $email
 * @property bool $is_emergency
 * @property bool $is_primary
 * @property CarbonImmutable|null $deleted_at
 */
#[Hidden(['contact_name', 'phone_e164', 'email'])]
class PatientContact extends Model
{
    /** @use HasFactory<PatientContactFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = ['is_emergency' => false, 'is_primary' => false];

    protected function casts(): array
    {
        return [
            'relationship' => PatientContactRelationship::class,
            'contact_type' => PatientContactType::class,
            'is_emergency' => 'boolean',
            'is_primary' => 'boolean',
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
