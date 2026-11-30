<?php

namespace App\Enums;

/** T04.01 branch membership status. Revoked is final. */
enum MembershipStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Suspended => __('Suspended'),
            self::Revoked => __('Revoked'),
        };
    }

    public function canMoveTo(self $next): bool
    {
        return $this !== self::Revoked && $this !== $next;
    }
}
