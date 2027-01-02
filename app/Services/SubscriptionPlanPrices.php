<?php

namespace App\Services;

use App\Enums\SubscriptionPlanStatus;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Subscriptions\SubscriptionPlanPrice;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * P04.02 add, correct, end and remove plan prices. A new price never starts in the past; a started
 * price only receives an end date; a retired plan only has prices ended. "Today" is the UTC date.
 */
class SubscriptionPlanPrices
{
    public const PERIODS = [1, 3, 6, 12];

    public const MAX_AMOUNT = '99999999999.9999';

    public function __construct(private readonly AuditTrail $audit) {}

    public static function today(): string
    {
        return now()->utc()->toDateString();
    }

    /** @param array<string, mixed> $input validated by SaveSubscriptionPlanPriceRequest */
    public function create(User $actor, SubscriptionPlan $plan, array $input): SubscriptionPlanPrice
    {
        return $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $input): SubscriptionPlanPrice {
            $this->ensureNotRetired($plan);
            $price = new SubscriptionPlanPrice;
            $price->plan_id = $plan->id;
            $this->fill($price, $input);
            $this->persist($actor, $price, 'created');

            return $price;
        });
    }

    /** Corrections are for prices that have not started yet. */
    public function update(User $actor, SubscriptionPlan $plan, int $id, array $input): void
    {
        $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $id, $input): void {
            $this->ensureNotRetired($plan);
            $price = $this->locked($plan, $id);
            $this->ensureNotStarted($price);
            $this->fill($price, $input);
            $this->persist($actor, $price, 'updated');
        });
    }

    public function end(User $actor, SubscriptionPlan $plan, int $id, string $date): void
    {
        $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $id, $date): void {
            $price = $this->locked($plan, $id);
            if ($price->effective_to !== null) {
                throw ValidationException::withMessages(['effective_to' => __('This price already has an end date.')]);
            }
            if ($date < self::today() || $date <= $price->effective_from) {
                throw ValidationException::withMessages(['effective_to' => __('The end date must be today or later, and after the start date.')]);
            }
            $price->effective_to = $date;
            $this->persist($actor, $price, 'ended');
        });
    }

    public function remove(User $actor, SubscriptionPlan $plan, int $id): void
    {
        $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $id): void {
            $this->ensureNotRetired($plan);
            $price = $this->locked($plan, $id);
            $this->ensureNotStarted($price);
            if (! $price->delete()) {
                throw new RuntimeException('The plan price removal was cancelled.');
            }
            $this->audit->record('subscription_plan_price.removed', 'subscription_plan_price', $id, $actor);
        });
    }

    public function restore(User $actor, SubscriptionPlan $plan, int $id): void
    {
        $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $id): void {
            $this->ensureNotRetired($plan);
            $price = SubscriptionPlanPrice::withTrashed()->where('plan_id', $plan->id)->lockForUpdate()->findOrFail($id);
            if ($price->deleted_at === null) {
                throw ValidationException::withMessages(['amount' => __('This price is not removed.')]);
            }
            $this->ensureNotStarted($price);
            if ($price->effective_to !== null && $price->effective_to <= $price->effective_from) {
                throw ValidationException::withMessages(['effective_to' => __('The end must be later than the start.')]);
            }

            $overlaps = SubscriptionPlanPrice::query()
                ->where($price->only(['plan_id', 'country_code', 'currency_code', 'billing_period_months']))
                ->where('id', '<>', $price->id)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $price->effective_from))
                ->when($price->effective_to !== null, fn ($query) => $query->where('effective_from', '<', $price->effective_to))
                ->exists();
            if ($overlaps) {
                throw ValidationException::withMessages(['effective_from' => __('Another price already covers part of this period.')]);
            }
            if (! $price->restore()) {
                throw new RuntimeException('The plan price restore was cancelled.');
            }
            $this->audit->record('subscription_plan_price.restored', 'subscription_plan_price', $id, $actor);
        });
    }

    private function write(User $actor, SubscriptionPlan $plan, callable $operation): mixed
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES);

        return DB::transaction(fn (): mixed => $operation(SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id)));
    }

    private function locked(SubscriptionPlan $plan, int $id): SubscriptionPlanPrice
    {
        return SubscriptionPlanPrice::query()->where('plan_id', $plan->id)->lockForUpdate()->findOrFail($id);
    }

    private function ensureNotRetired(SubscriptionPlan $plan): void
    {
        if ($plan->status === SubscriptionPlanStatus::Retired) {
            throw ValidationException::withMessages(['amount' => __('A retired plan can only have prices ended.')]);
        }
    }

    private function ensureNotStarted(SubscriptionPlanPrice $price): void
    {
        if ($price->effective_from <= self::today()) {
            throw ValidationException::withMessages(['amount' => __('A price that has started cannot be changed or removed.')]);
        }
    }

    private function fill(SubscriptionPlanPrice $price, array $input): void
    {
        foreach (['country_code', 'currency_code', 'amount', 'effective_from'] as $field) {
            $price->{$field} = $input[$field];
        }
        $price->billing_period_months = (int) $input['billing_period_months'];
        $price->effective_to = $input['effective_to'] ?? null;

        if ($price->effective_from < self::today()) {
            throw ValidationException::withMessages(['effective_from' => __('A price cannot start in the past.')]);
        }
        if ($price->effective_to !== null && $price->effective_to <= $price->effective_from) {
            throw ValidationException::withMessages(['effective_to' => __('The end must be later than the start.')]);
        }

        $overlaps = SubscriptionPlanPrice::query()
            ->where($price->only(['plan_id', 'country_code', 'currency_code', 'billing_period_months']))
            ->when($price->exists, fn ($query) => $query->where('id', '<>', $price->id))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $price->effective_from))
            ->when($price->effective_to !== null, fn ($query) => $query->where('effective_from', '<', $price->effective_to))
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['effective_from' => __('Another price already covers part of this period.')]);
        }
    }

    private function persist(User $actor, SubscriptionPlanPrice $price, string $event): void
    {
        if (! $price->save()) {
            throw new RuntimeException('The plan price write was cancelled.');
        }

        $this->audit->record('subscription_plan_price.'.$event, 'subscription_plan_price', $price->id, $actor);
    }
}
