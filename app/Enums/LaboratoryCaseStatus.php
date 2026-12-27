<?php

namespace App\Enums;

/**
 * State of one laboratory case: ordered, sent, received, fitted. A received or fitted case can be remade, and an
 * unfitted one cancelled. Remake and cancelled are final. There is no way back and no deletion.
 */
enum LaboratoryCaseStatus: string
{
    case Ordered = 'ordered';
    case Sent = 'sent';
    case Received = 'received';
    case Fitted = 'fitted';
    case Remake = 'remake';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<self> The states an action may move this one to. */
    public function moves(): array
    {
        return match ($this) {
            self::Ordered => [self::Sent, self::Cancelled],
            self::Sent => [self::Received, self::Cancelled],
            self::Received => [self::Fitted, self::Remake, self::Cancelled],
            self::Fitted => [self::Remake],
            default => [],
        };
    }

    public function canBecome(self $target): bool
    {
        return in_array($target, $this->moves(), true);
    }
}
