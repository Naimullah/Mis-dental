<?php

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionPaymentStatus;
use DateTimeImmutable;

final readonly class VerifiedPayment
{
    public function __construct(
        public string $providerEventId,
        public int $subscriptionId,
        public string $reference,
        public string $amount,
        public string $currency,
        public SubscriptionPaymentStatus $status,
        public DateTimeImmutable $occurredAt,
    ) {}
}
