<?php

namespace App\Enums;

/**
 * State of an appointment. Moves go through named actions only; completed, cancelled, no_show and expired are final.
 * Pending, confirmed, arrived, in_treatment and completed hold the dentist's and the room's time.
 */
enum AppointmentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Arrived = 'arrived';
    case InTreatment = 'in_treatment';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';
    case Expired = 'expired';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<self> The states an action may move this one to. */
    public function moves(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::Cancelled, self::Expired],
            self::Confirmed => [self::Arrived, self::Cancelled, self::NoShow],
            self::Arrived => [self::InTreatment, self::Cancelled],
            self::InTreatment => [self::Completed],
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

    /** Whether an appointment in this state holds the time of its dentist and room. */
    public function blocks(): bool
    {
        return in_array($this, [self::Pending, self::Confirmed, self::Arrived, self::InTreatment, self::Completed], true);
    }
}
