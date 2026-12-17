<?php

namespace App\Enums;

enum PatientAllergyStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case EnteredInError = 'entered_in_error';

    /** entered_in_error is terminal; the other two can swap or be retired as an error. */
    public function canMoveTo(self $next): bool
    {
        return match ($this) {
            self::Active => in_array($next, [self::Inactive, self::EnteredInError], true),
            self::Inactive => in_array($next, [self::Active, self::EnteredInError], true),
            self::EnteredInError => false,
        };
    }
}
