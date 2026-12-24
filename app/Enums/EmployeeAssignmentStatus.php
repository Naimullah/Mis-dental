<?php

namespace App\Enums;

/**
 * Table 108 states. Only an active assignment changes: to ended or to cancelled, both final. "Planned" is not
 * stored; it is how an active assignment that has not started is shown.
 */
enum EmployeeAssignmentStatus: string
{
    case Active = 'active';
    case Ended = 'ended';
    case Cancelled = 'cancelled';

    public function canBecome(self $next): bool
    {
        return $this === self::Active && $next !== self::Active;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
