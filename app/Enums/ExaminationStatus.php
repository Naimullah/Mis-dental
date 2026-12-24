<?php

namespace App\Enums;

/**
 * State of an examination. It starts as a draft; signing moves it to signed, and amending moves a signed or amended
 * examination to amended (it may be amended again). There is no way back to draft and no deletion.
 */
enum ExaminationStatus: string
{
    case Draft = 'draft';
    case Signed = 'signed';
    case Amended = 'amended';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<self> The states an action may move this one to. */
    public function moves(): array
    {
        return match ($this) {
            self::Draft => [self::Signed],
            self::Signed, self::Amended => [self::Amended],
        };
    }

    public function canBecome(self $target): bool
    {
        return in_array($target, $this->moves(), true);
    }

    /** Whether the clinical text is frozen except by amending. */
    public function isSigned(): bool
    {
        return $this !== self::Draft;
    }
}
