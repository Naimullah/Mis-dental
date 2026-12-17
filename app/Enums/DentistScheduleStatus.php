<?php

namespace App\Enums;

/** State of a dentist schedule. Changes go through the named actions activate and deactivate only. */
enum DentistScheduleStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** The one state an action may start from. */
    public function canBecome(self $target): bool
    {
        return $this !== $target;
    }
}
