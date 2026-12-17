<?php

namespace App\Enums;

/** The finance documents that take a number from a numbering policy. A new type needs a migration. */
enum DocumentType: string
{
    case Invoice = 'invoice';
    case Receipt = 'receipt';
    case CreditNote = 'credit_note';
    case Refund = 'refund';
    case Payment = 'payment';
    case Quotation = 'quotation';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
