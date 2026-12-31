<?php

namespace App\Models\TreatmentPlans;

use App\Enums\TreatmentPlanItemStatus;
use App\Models\ClinicServices\ClinicService;
use App\Models\Currencies\Currency;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Factories\TreatmentPlans\TreatmentPlanItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One planned service of a treatment plan, for one diagnosis of the plan's patient, with an estimated fee and a priority.
 * Service, fee, currency and priority change only while the item is proposed in a draft plan; later only the status
 * moves, through the service's named actions. The diagnosis is sensitive: hidden from serialization and never audited.
 * There is no soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $plan_id
 * @property int $diagnosis_id
 * @property int $clinic_service_id
 * @property string $estimated_fee
 * @property string $currency_code
 * @property int $priority
 * @property TreatmentPlanItemStatus $status
 * @property int $created_by
 * @property Carbon $created_at
 */
#[Fillable(['clinic_service_id', 'estimated_fee', 'currency_code', 'priority'])]
class TreatmentPlanItem extends Model
{
    /** @use HasFactory<TreatmentPlanItemFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['diagnosis_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'status' => TreatmentPlanItemStatus::class, 'estimated_fee' => 'decimal:4'];
    }

    /** @return BelongsTo<TreatmentPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlan::class, 'plan_id');
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Diagnosis, $this> */
    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    /** @return BelongsTo<ClinicService, $this> */
    public function clinicService(): BelongsTo
    {
        return $this->belongsTo(ClinicService::class);
    }

    /** @return BelongsTo<Currency, $this> */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_code', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<TreatmentPlanItemTooth, $this> */
    public function teeth(): HasMany
    {
        return $this->hasMany(TreatmentPlanItemTooth::class, 'plan_item_id');
    }

    /** @return HasMany<TreatmentPlanItemEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TreatmentPlanItemEvent::class, 'item_id')->orderBy('id');
    }
}
