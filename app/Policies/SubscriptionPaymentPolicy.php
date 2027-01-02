<?php

namespace App\Policies;

use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use Illuminate\Auth\Access\AuthorizationException;

final class SubscriptionPaymentPolicy
{
    public function allows(?User $actor, string $action): bool
    {
        if (! $actor || ! $actor->is_active || ! $actor->isPlatform()
            || ! $actor->can(P::VIEW_CLINIC_SUBSCRIPTIONS) || ! $actor->can(P::VIEW_SUBSCRIPTION_PAYMENTS)) {
            return false;
        }

        return match ($action) {
            'view' => true,
            'create' => $actor->can(P::CREATE_SUBSCRIPTION_PAYMENTS),
            'update' => $actor->can(P::UPDATE_SUBSCRIPTION_PAYMENTS),
            default => false,
        };
    }

    public function authorize(User $actor, string $action): void
    {
        if (! $this->allows($actor, $action)) {
            throw new AuthorizationException;
        }
    }
}
