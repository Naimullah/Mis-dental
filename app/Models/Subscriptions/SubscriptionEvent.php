<?php

namespace App\Models\Subscriptions;

use App\Models\Users\User;
use Database\Factories\Subscriptions\SubscriptionEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only: the subscription service writes events; the database also refuses updates and deletes. */
class SubscriptionEvent extends Model
{
    /** @use HasFactory<SubscriptionEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['reason'];

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Subscription events are append-only.');
        static::updating($refuse);
        static::deleting($refuse);
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime'];
    }

    public function getDateFormat(): string
    {
        return $this->getConnection()->getDriverName() === 'pgsql' ? 'Y-m-d H:i:sP' : 'Y-m-d H:i:s';
    }

    /** @return BelongsTo<ClinicSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ClinicSubscription::class, 'clinic_subscription_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
