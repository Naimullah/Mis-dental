<?php

namespace App\Enums;

/** The states of an invoice discount. The database enforces the same moves. */
enum DiscountStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function canMoveTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Requested => [self::Approved, self::Rejected],
            self::Approved => [self::Rejected],
            self::Rejected => [],
        }, true);
    }
}
