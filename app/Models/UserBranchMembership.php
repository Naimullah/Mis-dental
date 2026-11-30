<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * T04.01 membership of a clinic user in one branch for [starts_at, ends_at), stored in UTC.
 * Written only through BranchMembershipService; the database refuses deletes and identity changes.
 */
class UserBranchMembership extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'status' => MembershipStatus::class,
            'is_primary' => 'boolean',
        ];
    }

    /** A UTC time as the database compares it. PostgreSQL needs the offset, or it assumes its session zone. */
    public static function stamp(CarbonInterface $time): string
    {
        return $time->toImmutable()->utc()->format('Y-m-d H:i:s').(DB::getDriverName() === 'pgsql' ? '+00' : '');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }
}
