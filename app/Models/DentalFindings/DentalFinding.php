<?php

namespace App\Models\DentalFindings;

use App\Enums\DentalFindingSeverity;
use App\Enums\DentalFindingStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Examinations\Examination;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\DentalFindings\DentalFindingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One finding recorded in an examination. Clinic, branch, examination, patient, tooth, code and creator are set once;
 * severity and notes change only while recorded (the service allows it only for a draft examination); the status moves
 * only to withdrawn. The notes are sensitive clinical text: hidden from serialization and never audited. No soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $examination_id
 * @property int $patient_id
 * @property int|null $tooth_id
 * @property string $finding_code
 * @property DentalFindingSeverity $severity
 * @property string|null $notes
 * @property Carbon $recorded_at
 * @property DentalFindingStatus $status
 * @property int $created_by
 * @property Carbon|null $withdrawn_at
 * @property int|null $withdrawn_by
 */
#[Fillable(['severity', 'notes'])]
class DentalFinding extends Model
{
    /** @use HasFactory<DentalFindingFactory> */
    use HasFactory;

    public const CREATED_AT = null;

    /** @var list<string> */
    protected $hidden = ['notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'severity' => DentalFindingSeverity::class,
            'status' => DentalFindingStatus::class,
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

    /** @return BelongsTo<Examination, $this> */
    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class);
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    /**
     * @param  Builder<DentalFinding>  $query
     * @return Builder<DentalFinding>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('dental_findings.clinic_id', $clinicId)->where('dental_findings.branch_id', $branchId);
    }
}
