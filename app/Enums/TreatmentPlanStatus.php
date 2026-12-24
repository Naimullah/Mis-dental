<?php

namespace App\Enums;

/**
 * State of a treatment plan. It starts as a draft; the named actions propose, accept, reject, start, complete, cancel
 * or supersede it. Completed, rejected, cancelled and superseded are final. There is no way back and no deletion.
 */
enum TreatmentPlanStatus: string
{
    case Draft = 'draft';
    case Proposed = 'proposed';
    case Accepted = 'accepted';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Superseded = 'superseded';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<self> The states an action may move this one to. */
    public function moves(): array
    {
        return match ($this) {
            self::Draft => [self::Proposed, self::Cancelled],
            self::Proposed => [self::Accepted, self::Rejected, self::Cancelled],
            self::Accepted => [self::InProgress, self::Cancelled, self::Superseded],
            self::InProgress => [self::Completed, self::Cancelled, self::Superseded],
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

    /** Whether a new version may replace it. */
    public function canBeRevised(): bool
    {
        return $this === self::Accepted || $this === self::InProgress;
    }
}
