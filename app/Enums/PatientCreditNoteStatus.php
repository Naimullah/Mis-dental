<?php

namespace App\Enums;

/** The states of a patient credit note. The database enforces the same moves. */
enum PatientCreditNoteStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function canMoveTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Draft => [self::Approved, self::Cancelled],
            self::Approved => [self::Posted, self::Cancelled],
            self::Posted, self::Cancelled => [],
        }, true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
