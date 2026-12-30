<?php

namespace App\Enums;

enum StockTransferStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Shipped = 'shipped';
    case Received = 'received';
    case Cancelled = 'cancelled';

    /** Stock that has left is received and sent back, never cancelled. */
    public function canCancel(): bool
    {
        return $this === self::Requested || $this === self::Approved;
    }

    /** @return list<string> States that still need their locations to stay usable. */
    public static function open(): array
    {
        return [self::Requested->value, self::Approved->value, self::Shipped->value];
    }
}
