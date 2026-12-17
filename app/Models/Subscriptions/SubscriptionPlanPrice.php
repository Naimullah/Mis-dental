<?php

namespace App\Models\Subscriptions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** P04.02 one price of a plan. Dates stay 'Y-m-d' text; written only through SubscriptionPlanPrices. */
class SubscriptionPlanPrice extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['billing_period_months' => 'integer'];
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }
}
