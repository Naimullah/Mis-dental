<?php

namespace App\Models\TreatmentPlans;

use App\Enums\SessionProcedureStatus;
use App\Models\ClinicServices\ClinicService;
use App\Models\Currencies\Currency;
use App\Models\Users\User;
use Database\Factories\TreatmentPlans\SessionProcedureFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One clinical service performed in a treatment session, with the fee actually charged (a snapshot: a later price list
 * change never touches it). Service, fee, currency and plan item change only while planned; the notes (sensitive,
 * hidden from serialization, never audited or listed) change until signing; the state moves only through the service's
 * named actions. A mistaken procedure is voided (entered_in_error), never deleted. There is no soft delete.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $session_id
 * @property int|null $plan_item_id
 * @property int $clinic_service_id
 * @property string $actual_fee
 * @property string $currency_code
 * @property Carbon $performed_at
 * @property SessionProcedureStatus $status
 * @property string|null $notes
 * @property int $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $signed_at
 * @property int|null $signed_by
 */
#[Fillable(['plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code', 'notes'])]
class SessionProcedure extends Model
{
    /** @use HasFactory<SessionProcedureFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'performed_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'signed_at' => 'datetime',
            'status' => SessionProcedureStatus::class, 'actual_fee' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<TreatmentSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(TreatmentSession::class, 'session_id');
    }

    /** @return BelongsTo<TreatmentPlanItem, $this> */
    public function planItem(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlanItem::class, 'plan_item_id');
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

    /** @return BelongsTo<User, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /** @return HasMany<ProcedureTooth, $this> */
    public function teeth(): HasMany
    {
        return $this->hasMany(ProcedureTooth::class, 'procedure_id')->orderBy('tooth_id');
    }

    /** @return HasMany<SessionProcedureEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SessionProcedureEvent::class, 'procedure_id')->orderBy('id');
    }
}
