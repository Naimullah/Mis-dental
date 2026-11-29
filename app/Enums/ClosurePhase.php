<?php

namespace App\Enums;

/** T02.06 derived time phase of a branch closure. It is never stored. */
enum ClosurePhase: string
{
    case Upcoming = 'upcoming';
    case Active = 'active';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => __('Upcoming'),
            self::Active => __('Active'),
            self::Completed => __('Completed'),
        };
    }
}
