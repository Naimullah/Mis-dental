<?php

namespace App\Enums;

enum PrescriptionStatus: string
{
    case Draft = 'draft';
    case Signed = 'signed';
    case Cancelled = 'cancelled';

    public function permits(string $action): bool
    {
        return match ($this) {
            self::Draft => in_array($action, ['update', 'sign', 'cancel-draft'], true),
            self::Signed => in_array($action, ['cancel-signed', 'print'], true),
            self::Cancelled => false,
        };
    }
}
