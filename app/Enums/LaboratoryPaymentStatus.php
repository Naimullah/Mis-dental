<?php

namespace App\Enums;

enum LaboratoryPaymentStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
    case Reversed = 'reversed';

    public function transition(string $action): ?self
    {
        return match (true) {
            $this === self::Pending && $action === 'post' => self::Posted,
            $this === self::Posted && $action === 'reverse' => self::Reversed,
            default => null,
        };
    }
}
