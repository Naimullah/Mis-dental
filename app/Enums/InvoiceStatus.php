<?php

namespace App\Enums;

/** The states of a patient invoice. The database enforces the same moves. */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case PartlyPaid = 'partly_paid';
    case Paid = 'paid';
    case Void = 'void';
    case Credited = 'credited';

    /** @return list<self> The states this one may move to. Void and credited are final. */
    public function next(): array
    {
        return match ($this) {
            self::Draft => [self::Issued, self::Void],
            self::Issued => [self::Void, self::PartlyPaid, self::Paid, self::Credited],
            self::PartlyPaid => [self::Issued, self::Paid, self::Credited],
            self::Paid => [self::Issued, self::PartlyPaid, self::Credited],
            self::Void, self::Credited => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
