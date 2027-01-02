<?php

namespace App\Enums;

enum SubscriptionPaymentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Failed = 'failed';
    case Reversed = 'reversed';

    public function permits(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Confirmed, self::Failed], true),
            self::Confirmed => $next === self::Reversed,
            self::Failed, self::Reversed => false,
        };
    }
}
