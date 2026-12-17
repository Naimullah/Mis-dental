<?php

namespace App\Services;

use App\Enums\SubscriptionPlanStatus;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SubscriptionPlans
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function create(User $actor, string $code, string $name): void
    {
        Gate::forUser($actor)->authorize(Permission::EDIT_SUBSCRIPTION_PLANS);

        try {
            DB::transaction(function () use ($actor, $code, $name): void {
                $plan = new SubscriptionPlan;
                $plan->code = $code;
                $plan->name = $name;
                $this->persist($actor, $plan, 'created');
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! SubscriptionPlan::query()->where('code', $code)->exists()) {
                throw $exception;
            }

            throw ValidationException::withMessages(['code' => __('This plan code is already in use.')]);
        }
    }

    public function rename(User $actor, SubscriptionPlan $plan, string $name): void
    {
        Gate::forUser($actor)->authorize(Permission::EDIT_SUBSCRIPTION_PLANS);

        DB::transaction(function () use ($actor, $plan, $name): void {
            $plan = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status === SubscriptionPlanStatus::Retired) {
                throw ValidationException::withMessages(['name' => __('A retired plan cannot be changed.')]);
            }
            if ($plan->name !== $name) {
                $plan->name = $name;
                $this->persist($actor, $plan, 'renamed');
            }
        });
    }

    public function changeStatus(User $actor, SubscriptionPlan $plan, SubscriptionPlanStatus $next): void
    {
        Gate::forUser($actor)->authorize(Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS);

        DB::transaction(function () use ($actor, $plan, $next): void {
            $plan = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status === $next) {
                return;
            }
            if ($plan->status === SubscriptionPlanStatus::Retired || $next === SubscriptionPlanStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('This plan status change is unavailable.')]);
            }

            $plan->status = $next;
            $this->persist($actor, $plan, $next === SubscriptionPlanStatus::Active ? 'activated' : 'retired');
        });
    }

    private function persist(User $actor, SubscriptionPlan $plan, string $action): void
    {
        if (! $plan->save()) {
            throw new RuntimeException('The subscription plan write was cancelled.');
        }

        $this->audit->record('subscription_plan.'.$action, 'subscription_plan', $plan->id, $actor);
    }
}
