<?php

namespace App\Models\Examinations;

use App\Enums\ExaminationStatus;
use App\Models\Appointments\Appointment;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\Examinations\ExaminationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The record of one dental examination of a patient at a branch by a dentist. Clinic, branch, patient and creator are
 * set once; the status and the signature change only through the service's named actions. The chief complaint and the
 * clinical notes are sensitive clinical text: hidden from serialization and never audited. There is no soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int|null $appointment_id
 * @property int $dentist_id
 * @property string $chief_complaint
 * @property string $clinical_notes
 * @property Carbon $examined_at
 * @property ExaminationStatus $status
 * @property string|null $authored_locale_code
 * @property int $created_by
 * @property Carbon|null $signed_at
 * @property int|null $signed_by
 */
#[Fillable(['dentist_id', 'appointment_id', 'chief_complaint', 'clinical_notes', 'examined_at', 'authored_locale_code'])]
class Examination extends Model
{
    /** @use HasFactory<ExaminationFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['chief_complaint', 'clinical_notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'examined_at' => 'datetime',
            'signed_at' => 'datetime',
            'status' => ExaminationStatus::class,
        ];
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

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /** @return HasMany<ExaminationNoteVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(ExaminationNoteVersion::class)->orderBy('version_no');
    }

    /**
     * @param  Builder<Examination>  $query
     * @return Builder<Examination>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('examinations.clinic_id', $clinicId)->where('examinations.branch_id', $branchId);
    }
}
