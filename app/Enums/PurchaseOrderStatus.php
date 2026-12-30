<?php

namespace App\Enums;

enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case PartlyReceived = 'partly_received';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function canCancel(): bool
    {
        return $this === self::Draft || $this === self::Approved;
    }
}
