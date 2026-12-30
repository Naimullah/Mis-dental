<?php

namespace App\Enums;

/** The states of a patient refund. The database enforces the same moves. */
enum PatientRefundStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Paid = 'paid';
    case Rejected = 'rejected';

    public function canMoveTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Requested => [self::Approved, self::Rejected],
            self::Approved => [self::Paid, self::Rejected],
            self::Paid, self::Rejected => [],
        }, true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
