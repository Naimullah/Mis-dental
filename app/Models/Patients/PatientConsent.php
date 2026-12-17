<?php

namespace App\Models\Patients;

use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Users\User;
use Database\Factories\Patients\PatientConsentFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['evidence_storage_key'])]
class PatientConsent extends Model
{
    /** @use HasFactory<PatientConsentFactory> */
    use HasFactory;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'given_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'is_guardian' => 'boolean',
        ];
    }

    /**
     * @param  Builder<PatientConsent>  $query
     * @return Builder<PatientConsent>
     */
    public function scopeForClinic(Builder $query, int $clinicId): Builder
    {
        return $query->where('patient_consents.clinic_id', $clinicId);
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

    /** @return BelongsTo<ConsentTemplateVersion, $this> */
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(ConsentTemplateVersion::class, 'template_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function capturedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'captured_by');
    }
}
