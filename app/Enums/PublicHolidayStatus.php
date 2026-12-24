<?php

namespace App\Enums;

/**
 * Public holiday lifecycle (table 093): draft → confirmed → cancelled, and a cancelled holiday can be reopened as a draft.
 * Named actions: confirm (draft → confirmed), cancel (draft or confirmed → cancelled), reopen (cancelled → draft).
 * A confirmed holiday never goes back to draft.
 */
enum PublicHolidayStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Confirmed => __('Confirmed'),
            self::Cancelled => __('Cancelled'),
        };
    }

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Draft => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Cancelled],
            self::Cancelled => [self::Draft],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /** The named action that makes this move, or null when the move is not allowed. */
    public function actionTo(self $next): ?string
    {
        if (! $this->canMoveTo($next)) {
            return null;
        }

        return match ($next) {
            self::Confirmed => 'confirm',
            self::Cancelled => 'cancel',
            self::Draft => 'reopen',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
