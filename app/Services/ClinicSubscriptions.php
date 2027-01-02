<?php

namespace App\Services;

use App\Enums\ClinicSubscriptionStatus;
use App\Enums\ClinicStatus;
use App\Enums\SubscriptionPlanStatus;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\ClinicSubscription;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicSubscriptions
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function assign(User $actor, Clinic $clinic, array $input): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SUBSCRIPTIONS);

        DB::transaction(function () use ($actor, $clinic, $input): void {
            $clinic = $this->lockOpen($clinic);
            $plan = SubscriptionPlan::query()->lockForUpdate()->find($input['plan_id']);
            if ($plan?->status !== SubscriptionPlanStatus::Active) {
                throw ValidationException::withMessages(['plan_id' => __('Choose an active subscription plan.')]);
            }

            $now = now()->toImmutable()->utc();
            $start = CarbonImmutable::parse($input['starts_at'], 'UTC');
            $end = CarbonImmutable::parse($input['expires_at'], 'UTC');
            $grace = isset($input['grace_until']) ? CarbonImmutable::parse($input['grace_until'], 'UTC') : null;
            if ($start->lt($now) || ! $end->gt($start) || ($grace !== null && $grace->lt($end))) {
                throw ValidationException::withMessages(['starts_at' => __('Choose a future start and a valid subscription window.')]);
            }

            if (isset($input['replace_id'])) {
                $previous = $clinic->subscriptions()->lockForUpdate()->findOrFail($input['replace_id']);
                if ($previous->stateAt($now) !== 'current' || ! $start->gt($previous->starts_at) || ! $start->lt($previous->expires_at)) {
                    throw ValidationException::withMessages(['replace_id' => __('A transition must start during the current subscription term.')]);
                }

                $previous->expires_at = $start;
                $previous->grace_until = null;
                $previous->auto_renew = false;
                $this->persist($actor, $previous, 'transitioned', $input['reason'] ?? null);
            }

            if ($clinic->subscriptions()->whereIn('status', ['trial', 'active', 'grace', 'read_only'])
                ->where('starts_at', '<', ClinicSubscription::stamp($end))->where('expires_at', '>', ClinicSubscription::stamp($start))->exists()) {
                throw ValidationException::withMessages(['starts_at' => __('This term overlaps an existing clinic subscription.')]);
            }

            $term = $clinic->subscriptions()->make([
                'plan_id' => $plan->id,
                'starts_at' => $start,
                'expires_at' => $end,
                'grace_until' => $grace,
                'auto_renew' => $input['auto_renew'] ?? false,
            ]);
            $this->persist($actor, $term, 'assigned', $input['reason'] ?? null);
        });
    }

    public function cancel(User $actor, Clinic $clinic, int $id, string $reason): void
    {
        $this->change($actor, $clinic, $id, $reason, function (ClinicSubscription $term): ?string {
            if ($term->status === ClinicSubscriptionStatus::Cancelled) {
                return null;
            }
            if ($term->stateAt(now()) !== 'scheduled') {
                throw ValidationException::withMessages(['status' => __('Only a scheduled subscription can be cancelled.')]);
            }
            $term->status = ClinicSubscriptionStatus::Cancelled;
            $term->auto_renew = false;

            return 'cancelled';
        });
    }

    public function setRenewal(User $actor, Clinic $clinic, int $id, bool $autoRenew, ?string $reason = null): void
    {
        $this->change($actor, $clinic, $id, $reason, function (ClinicSubscription $term) use ($autoRenew): ?string {
            if (! in_array($term->stateAt(now()), ['scheduled', 'current'], true)) {
                throw ValidationException::withMessages(['auto_renew' => __('Renewal preferences apply to scheduled or current subscriptions.')]);
            }
            if ($term->auto_renew === $autoRenew) {
                return null;
            }
            $term->auto_renew = $autoRenew;

            return 'renewal_changed';
        });
    }

    private function change(User $actor, Clinic $clinic, int $id, ?string $reason, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SUBSCRIPTIONS);
        DB::transaction(function () use ($actor, $clinic, $id, $reason, $operation): void {
            $clinic = $this->lockOpen($clinic);
            $term = $clinic->subscriptions()->lockForUpdate()->findOrFail($id);
            $event = $operation($term);
            if ($event !== null) {
                $this->persist($actor, $term, $event, $reason);
            }
        });
    }

    private function lockOpen(Clinic $clinic): Clinic
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        return $clinic;
    }

    private function persist(User $actor, ClinicSubscription $term, string $event, ?string $reason): void
    {
        $previousStatus = $event === 'assigned'
            ? null
            : ($term->getOriginal('status') instanceof ClinicSubscriptionStatus
                ? $term->getOriginal('status')->value
                : (string) $term->getOriginal('status'));
        if (! $term->save()) {
            throw new RuntimeException('The clinic subscription write was cancelled.');
        }
        $newStatus = $term->status instanceof ClinicSubscriptionStatus
            ? $term->status->value
            : (string) $term->status;

        // P04.06: the history row is part of the same transaction, so neither exists without the other.
        if (! DB::table('subscription_events')->insert([
            'clinic_subscription_id' => $term->id,
            'event_type' => $event,
            'old_status' => $previousStatus,
            'new_status' => $newStatus,
            'actor_user_id' => $actor->id,
            'reason' => $reason,
            'occurred_at' => ClinicSubscription::stamp(now()),
        ])) {
            throw new RuntimeException('The subscription event write was cancelled.');
        }

        $this->audit->record('clinic_subscription.'.$event, 'clinic_subscription', $term->id, $actor, clinicId: $term->clinic_id);
    }
}
