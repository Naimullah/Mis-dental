<?php

namespace App\Enums;

enum SupplierStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
    case Inactive = 'inactive';

    public function transition(string $action): ?self
    {
        return match ([$this, $action]) {
            [self::Active, 'block'] => self::Blocked,
            [self::Active, 'deactivate'] => self::Inactive,
            [self::Blocked, 'unblock'], [self::Inactive, 'activate'] => self::Active,
            default => null,
        };
    }
}
