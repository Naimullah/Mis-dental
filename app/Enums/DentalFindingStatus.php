<?php

namespace App\Enums;

/** A finding is recorded, and may only ever be withdrawn (never deleted, never recorded again). */
enum DentalFindingStatus: string
{
    case Recorded = 'recorded';
    case Withdrawn = 'withdrawn';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<self> */
    public function moves(): array
    {
        return match ($this) {
            self::Recorded => [self::Withdrawn],
            self::Withdrawn => [],
        };
    }

    public function canBecome(self $target): bool
    {
        return in_array($target, $this->moves(), true);
    }
}
