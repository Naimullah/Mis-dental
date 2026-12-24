<?php

namespace App\Enums;

/**
 * State of one treatment session. It starts as planned; the session's dentist starts, completes and signs it, and it can
 * be cancelled until it is completed. Signed and cancelled are final. There is no way back and no deletion.
 */
enum TreatmentSessionStatus: string
{
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Signed = 'signed';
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
            self::Planned => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Completed, self::Cancelled],
            self::Completed => [self::Signed],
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

    /** Whether the session still counts as open work of its plan (not yet signed or cancelled). */
    public function isOpen(): bool
    {
        return ! $this->isFinal();
    }
}
