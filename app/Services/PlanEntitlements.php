<?php

namespace App\Services;

use App\Enums\SubscriptionPlanStatus;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PlanEntitlements
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, SubscriptionPlan $plan, string $code, bool $enabled, ?int $limit): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_PLAN_ENTITLEMENTS);
        $feature = config('plan_features')[$code] ?? null;
        if ($feature === null) {
            throw ValidationException::withMessages(['feature_code' => __('Choose an approved plan feature.')]);
        }
        if ($limit !== null && (! $enabled || ! $feature['quota'])) {
            throw ValidationException::withMessages(['limit_value' => __('Only enabled quota features can have a limit.')]);
        }

        DB::transaction(function () use ($actor, $plan, $code, $enabled, $limit): void {
            $plan = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status !== SubscriptionPlanStatus::Draft) {
                throw ValidationException::withMessages(['feature_code' => __('Only draft plan entitlements can change.')]);
            }

            $row = $plan->entitlements()->firstOrNew(['feature_code' => $code]);
            $row->fill(['enabled' => $enabled, 'limit_value' => $limit]);
            if ($row->exists && ! $row->isDirty()) {
                return;
            }

            $event = $row->exists ? 'updated' : 'created';
            if (! $row->save()) {
                throw new RuntimeException('The plan entitlement write was cancelled.');
            }
            $this->audit->record('plan_entitlement.'.$event, 'plan_entitlement', $row->id, $actor);
        });
    }
}
