<?php

namespace App\Models\Subscriptions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicSubscription extends Model
{
    public const UPDATED_AT = null;

    protected $attributes = ['status' => 'confirmed', 'auto_renew' => false];

    protected $fillable = ['plan_id', 'starts_at', 'expires_at', 'grace_until', 'auto_renew'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'grace_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'auto_renew' => 'boolean',
        ];
    }

    public function getDateFormat(): string
    {
        return $this->getConnection()->getDriverName() === 'pgsql' ? 'Y-m-d H:i:sP' : 'Y-m-d H:i:s';
    }

    public static function stamp(CarbonInterface $time): string
    {
        return $time->toImmutable()->utc()->format((new self)->getDateFormat());
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function stateAt(CarbonInterface $at): string
    {
        return match (true) {
            $this->status === 'cancelled' => 'cancelled',
            $at->lt($this->starts_at) => 'scheduled',
            $at->lt($this->expires_at) => 'current',
            $this->grace_until !== null && $at->lt($this->grace_until) => 'grace',
            default => 'expired',
        };
    }
}
