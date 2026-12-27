<?php

namespace App\Enums;

enum ExpenseStatus: string
{
    case Recorded = 'recorded';
    case Approved = 'approved';
    case PartlyPaid = 'partly_paid';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Void = 'void';

    /** @return list<string> */
    public function actions(bool $archived): array
    {
        if ($archived) {
            return ['restore'];
        }

        return match ($this) {
            self::Recorded => ['edit', 'approve', 'reject', 'void', 'archive'],
            self::Approved => ['void'],
            self::Rejected => ['archive'],
            default => [],
        };
    }
}
