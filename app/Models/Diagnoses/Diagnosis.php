<?php

namespace App\Models\Diagnoses;

use App\Enums\DiagnosisStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Examinations\Examination;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\Diagnoses\DiagnosisFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One diagnosis of a patient, recorded by a dentist at a branch. All content is set once; only the status moves,
 * through the service's named actions. The code and the text are sensitive clinical data: hidden from serialization
 * and never audited. There is no soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int|null $examination_id
 * @property int $dentist_id
 * @property int|null $tooth_id
 * @property string $diagnosis_code
 * @property string $diagnosis_text
 * @property DiagnosisStatus $status
 * @property string|null $authored_locale_code
 * @property int $created_by
 * @property Carbon $created_at
 */
#[Fillable(['dentist_id', 'examination_id', 'tooth_id', 'diagnosis_code', 'diagnosis_text', 'authored_locale_code'])]
class Diagnosis extends Model
{
    /** @use HasFactory<DiagnosisFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['diagnosis_code', 'diagnosis_text'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'status' => DiagnosisStatus::class];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Examination, $this> */
    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<DiagnosisEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(DiagnosisEvent::class)->orderBy('id');
    }

    /**
     * @param  Builder<Diagnosis>  $query
     * @return Builder<Diagnosis>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('diagnoses.clinic_id', $clinicId)->where('diagnoses.branch_id', $branchId);
    }
}
