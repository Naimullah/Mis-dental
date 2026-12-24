<?php

namespace App\Enums;

/** How serious a recorded dental finding is. */
enum DentalFindingSeverity: string
{
    case Mild = 'mild';
    case Moderate = 'moderate';
    case Severe = 'severe';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
