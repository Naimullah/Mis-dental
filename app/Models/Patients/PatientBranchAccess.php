<?php

namespace App\Models\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Relations\BelongsToClinicRecord;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Database\Factories\Patients\PatientBranchAccessFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property CarbonImmutable $granted_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 */
class PatientBranchAccess extends Model
{
    /** @use HasFactory<PatientBranchAccessFactory> */
    use HasFactory;

    public const PURPOSES_BY_BASIS = [
        'registration' => ['registration'],
        'verified_visit' => ['care', 'follow_up'],
        'referral' => ['referral'],
        'manual_approval' => ['care', 'follow_up'],
    ];

    protected $table = 'patient_branch_access';

    protected $primaryKey = 'id';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $dateFormat = 'Y-m-d H:i:s';

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'clinic_id' => 'integer',
            'patient_id' => 'integer',
            'branch_id' => 'integer',
            'granted_by' => 'integer',
            'revoked_by' => 'integer',
            'granted_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    protected function asDateTime($value)
    {
        if (is_string($value) && ! is_numeric($value)) {
            return Carbon::parse($value, 'UTC')->utc();
        }

        return parent::asDateTime($value)->copy()->utc();
    }

    protected static function booted(): void
    {
        static::updating(function (PatientBranchAccess $grant): void {
            if ($grant->isDirty([
                'id', 'clinic_id', 'patient_id', 'branch_id', 'grant_basis', 'purpose',
                'granted_by', 'granted_at', 'expires_at',
            ])) {
                throw new LogicException('Patient branch grant identity and issuance fields are immutable.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Patient branch grant history is retained.');
        });
    }

    /** @param Builder<PatientBranchAccess> $query */
    public function scopeEffective(Builder $query): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $query->where('grant_status', 'active')->where('granted_at', '<=', $now)
            ->whereNull('revoked_by')->whereNull('revoked_at')
            ->where(fn (Builder $expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', $now));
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

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        if (in_array($relation, ['patient', 'branch'], true)) {
            return new BelongsToClinicRecord($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }
}
