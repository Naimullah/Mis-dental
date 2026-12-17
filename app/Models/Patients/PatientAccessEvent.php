<?php

namespace App\Models\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessPurpose;
use App\Enums\PatientAccessResult;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Relations\BelongsToClinicRecord;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientAccessEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Table 051: append-only journal of patient access decisions. Nothing is mass assignable; only the
 * internal recording service writes it. Database triggers enforce the same rule for direct queries.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $user_id
 * @property PatientAccessAction $action
 * @property PatientAccessResult $result
 * @property PatientAccessPurpose $purpose
 * @property CarbonImmutable $occurred_at
 */
class PatientAccessEvent extends Model
{
    /** @use HasFactory<PatientAccessEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $dateFormat = 'Y-m-d H:i:s';

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'clinic_id' => 'integer',
            'branch_id' => 'integer',
            'patient_id' => 'integer',
            'user_id' => 'integer',
            'action' => PatientAccessAction::class,
            'result' => PatientAccessResult::class,
            'purpose' => PatientAccessPurpose::class,
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /** Times are stored and read as UTC whatever the application time zone is. */
    protected function asDateTime($value)
    {
        if (is_string($value) && ! is_numeric($value)) {
            return Carbon::parse($value, 'UTC')->utc();
        }

        return parent::asDateTime($value)->copy()->utc();
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Patient access events are append-only.'));
        static::deleting(fn () => throw new LogicException('Patient access events are append-only.'));
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class);
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** The branch and the patient are only ever resolved within the event's own clinic. */
    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        if (in_array($relation, ['patient', 'branch'], true)) {
            return new BelongsToClinicRecord($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }
}
