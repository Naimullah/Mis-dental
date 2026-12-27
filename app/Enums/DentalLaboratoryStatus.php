<?php

namespace App\Enums;

enum DentalLaboratoryStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function transition(string $action): ?self
    {
        return match ([$this, $action]) {
            [self::Active, 'deactivate'] => self::Inactive,
            [self::Inactive, 'activate'] => self::Active,
            default => null,
        };
    }
}
