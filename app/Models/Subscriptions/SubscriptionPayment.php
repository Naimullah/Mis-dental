<?php

namespace App\Models\Subscriptions;

use App\Enums\SubscriptionPaymentStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Subscriptions\SubscriptionPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $clinic_subscription_id
 * @property string $payment_reference
 * @property string $currency_code
 * @property string $amount
 * @property CarbonImmutable|null $paid_at
 * @property SubscriptionPaymentStatus $status
 */
final class SubscriptionPayment extends Model
{
    /** @use HasFactory<SubscriptionPaymentFactory> */
    use HasFactory;

    public $timestamps = false;
    protected $guarded = ['*'];
    protected $hidden = ['idempotency_key'];

    protected function casts(): array
    {
        return ['status' => SubscriptionPaymentStatus::class, 'paid_at' => 'immutable_datetime',
            'clinic_subscription_id' => 'integer', 'amount' => 'decimal:4'];
    }

    /** @return BelongsTo<ClinicSubscription,$this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ClinicSubscription::class, 'clinic_subscription_id');
    }
}
