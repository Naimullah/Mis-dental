<?php

namespace App\Models\Subscriptions;

use App\Enums\SubscriptionPlanStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    public const UPDATED_AT = null;

    protected $attributes = ['status' => 'draft'];

    public function entitlements(): HasMany
    {
        return $this->hasMany(PlanEntitlement::class, 'plan_id');
    }

    protected function casts(): array
    {
        return ['status' => SubscriptionPlanStatus::class, 'created_at' => 'immutable_datetime'];
    }
}
