<?php

namespace App\Enums;

/**
 * State of a diagnosis. It starts as provisional; the named actions confirm, resolve or mark it entered in error.
 * Resolved can only become entered in error, and entered in error is final. There is no way back and no deletion.
 */
enum DiagnosisStatus: string
{
    case Provisional = 'provisional';
    case Confirmed = 'confirmed';
    case Resolved = 'resolved';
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
            self::Provisional => [self::Confirmed, self::Resolved, self::EnteredInError],
            self::Confirmed => [self::Resolved, self::EnteredInError],
            self::Resolved => [self::EnteredInError],
            self::EnteredInError => [],
        };
    }

    public function canBecome(self $target): bool
    {
        return in_array($target, $this->moves(), true);
    }

    /** Whether it still counts as an open diagnosis (blocks a duplicate for the same patient, tooth and code). */
    public function isOpen(): bool
    {
        return in_array($this, [self::Provisional, self::Confirmed], true);
    }
}
