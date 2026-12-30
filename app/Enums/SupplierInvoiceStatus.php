<?php

namespace App\Enums;

enum SupplierInvoiceStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case PartlyPaid = 'partly_paid';
    case Paid = 'paid';
    case Void = 'void';

    /** The named actions of this table. Payment states belong to supplier payments. */
    public function transition(string $action): ?self
    {
        return match (true) {
            $action === 'approve' && $this === self::Draft => self::Approved,
            $action === 'void' && ($this === self::Draft || $this === self::Approved) => self::Void,
            default => null,
        };
    }
}
