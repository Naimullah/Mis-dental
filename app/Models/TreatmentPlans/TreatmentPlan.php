<?php

namespace App\Models\TreatmentPlans;

use App\Enums\TreatmentPlanStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientConsent;
use App\Models\Users\User;
use Database\Factories\TreatmentPlans\TreatmentPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One treatment plan of a patient, made by a primary dentist at a branch. Dentist, date, notes and consent change only
 * while it is a draft; later only the status moves, through the service's named actions. An accepted plan changes by a
 * new version (a new plan whose supersedes_plan_id names it). The notes are sensitive clinical text: hidden from
 * serialization and never audited. There is no soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $primary_dentist_id
 * @property string $plan_no
 * @property string $plan_date
 * @property TreatmentPlanStatus $status
 * @property string|null $notes
 * @property int|null $consent_id
 * @property int|null $supersedes_plan_id
 * @property int $created_by
 * @property Carbon $created_at
 */
#[Fillable(['primary_dentist_id', 'plan_date', 'notes', 'consent_id'])]
class TreatmentPlan extends Model
{
    /** @use HasFactory<TreatmentPlanFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'status' => TreatmentPlanStatus::class];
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

    /** @return BelongsTo<PatientConsent, $this> */
    public function consent(): BelongsTo
    {
        return $this->belongsTo(PatientConsent::class, 'consent_id');
    }

    /** @return BelongsTo<self, $this> */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<TreatmentPlanEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TreatmentPlanEvent::class, 'plan_id')->orderBy('id');
    }

    /**
     * @param  Builder<TreatmentPlan>  $query
     * @return Builder<TreatmentPlan>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('treatment_plans.clinic_id', $clinicId)->where('treatment_plans.branch_id', $branchId);
    }
}
