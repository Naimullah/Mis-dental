<?php

namespace App\Enums;

/** How an appointment was made. `online` is reserved for the later public booking path. */
enum AppointmentSource: string
{
    case Staff = 'staff';
    case WalkIn = 'walk_in';
    case Online = 'online';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
