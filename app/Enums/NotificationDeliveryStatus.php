<?php

namespace App\Enums;

enum NotificationDeliveryStatus: string
{
    case Queued = 'queued';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function allows(self $next): bool
    {
        return match ($this) {
            self::Queued => in_array($next, [self::Sent, self::Failed, self::Cancelled], true),
            self::Sent => in_array($next, [self::Delivered, self::Failed], true),
            default => false,
        };
    }
}
