<?php

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionPaymentStatus;
use App\Models\Subscriptions\SubscriptionPayment;

/**
 * Bind only a trusted server adapter. Authenticate the provider and resolve the
 * event independently of the browser. Verification must be read-only and retryable.
 */
interface PaymentVerifier
{
    public function verify(SubscriptionPayment $payment, SubscriptionPaymentStatus $target): ?VerifiedPayment;
}
