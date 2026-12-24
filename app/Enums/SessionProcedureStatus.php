<?php

namespace App\Enums;

/**
 * State of one session procedure. It starts as planned; the session's dentist performs and signs it; any live one can be
 * voided (entered_in_error) with a reason, which keeps the row. Entered in error is final. There is no way back and no
 * deletion.
 */
enum SessionProcedureStatus: string
{
    case Planned = 'planned';
    case Performed = 'performed';
    case Signed = 'signed';
    case EnteredInError = 'entered_in_error';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<self> The states an action may move this one to. */
    public function moves(): array
    {
        return match ($this) {
            self::Planned => [self::Performed, self::EnteredInError],
            self::Performed => [self::Signed, self::EnteredInError],
            self::Signed => [self::EnteredInError],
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

    /** Whether the procedure still counts (not voided). */
    public function isLive(): bool
    {
        return $this !== self::EnteredInError;
    }
}
