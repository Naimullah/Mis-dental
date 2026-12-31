<?php

namespace App\Models\Patients;

use Database\Factories\Patients\PatientAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a patient's address. A version is never edited or deleted (database guards): it is only ended, and a
 * change adds a new one. Type and street are sensitive: hidden by default, never written to logs or audit details.
 *
 * @property int $clinic_id
 * @property int $patient_id
 * @property string $address_type
 */
#[Hidden(['address_type', 'street_address'])]
class PatientAddress extends Model
{
    /** @use HasFactory<PatientAddressFactory> */
    use HasFactory;

    public const TYPES = ['current', 'permanent', 'mailing'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_datetime',
            'valid_to' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
