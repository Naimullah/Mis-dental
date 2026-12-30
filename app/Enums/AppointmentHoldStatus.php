<?php

namespace App\Enums;

enum AppointmentHoldStatus: string
{
    case Held = 'held';
    case Converted = 'converted';
    case Released = 'released';
    case Expired = 'expired';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function canBecome(self $target): bool
    {
        return $this === self::Held && $target !== self::Held;
    }

    public function canArchive(): bool
    {
        return $this === self::Released || $this === self::Expired;
    }
}
