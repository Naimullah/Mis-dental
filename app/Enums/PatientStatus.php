<?php

namespace App\Enums;

enum PatientStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Deceased = 'deceased';
    case Merged = 'merged';

    public function canMoveTo(self $next): bool
    {
        return match ($this) {
            self::Active => in_array($next, [self::Inactive, self::Deceased], true),
            self::Inactive => in_array($next, [self::Active, self::Deceased], true),
            self::Deceased, self::Merged => false,
        };
    }
}
