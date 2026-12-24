<?php

namespace App\Enums;

/**
 * State of one treatment plan item. It starts as proposed; accepting its plan accepts it, a dentist marks it done, and
 * it can be cancelled until it is done. Done and cancelled are final. There is no way back and no deletion.
 */
enum TreatmentPlanItemStatus: string
{
    case Proposed = 'proposed';
    case Accepted = 'accepted';
    case Done = 'done';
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
            self::Proposed => [self::Accepted, self::Cancelled],
            self::Accepted => [self::Done, self::Cancelled],
            default => [],
        };
    }

    public function canBecome(self $target): bool
    {
        return in_array($target, $this->moves(), true);
    }

    public function isFinal(): bool
    {
        return $this->moves() === [];
    }

    /** Whether the item still counts as open work of its plan. */
    public function isOpen(): bool
    {
        return $this === self::Proposed || $this === self::Accepted;
    }
}
