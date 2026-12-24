<?php

namespace App\Models\Branches;

use App\Enums\ClosurePhase;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $reason
 * @property int $created_by
 * @property CarbonImmutable $created_at
 * @property-read string|null $creator_name Only set by BranchClosureQuery's listing select.
 *
 * T02.06 branch closure: the branch is unavailable in [starts_at, ends_at). Times are UTC.
 * Closures are history: they are never deleted, and identity, owner and creator never change.
 * The database enforces the same rules; this class only fails earlier with a clearer error.
 */
#[Fillable(['starts_at', 'ends_at', 'reason'])]
class BranchClosure extends Model
{
    public const IMMUTABLE = ['id', 'clinic_id', 'branch_id', 'created_by', 'created_at'];

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected static function booted(): void
    {
        static::updating(function (self $closure): void {
            if ($closure->isDirty(self::IMMUTABLE)) {
                throw new LogicException('Branch closure identity is immutable.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('Branch closures cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    public function phase(CarbonInterface $at): ClosurePhase
    {
        return match (true) {
            $at < $this->starts_at => ClosurePhase::Upcoming,
            $at < $this->ends_at => ClosurePhase::Active,
            default => ClosurePhase::Completed,
        };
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
