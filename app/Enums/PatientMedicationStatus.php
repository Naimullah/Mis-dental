<?php

namespace App\Enums;

enum PatientMedicationStatus: string
{
    case Active = 'active';
    case Stopped = 'stopped';
    case EnteredInError = 'entered_in_error';

    /** entered_in_error is terminal; active and stopped can swap or be retired as an error. */
    public function canMoveTo(self $next): bool
    {
        return match ($this) {
            self::Active => in_array($next, [self::Stopped, self::EnteredInError], true),
            self::Stopped => in_array($next, [self::Active, self::EnteredInError], true),
            self::EnteredInError => false,
        };
    }
}
