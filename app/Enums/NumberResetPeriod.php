<?php

namespace App\Enums;

/** When a document counter starts again. Monthly is not offered: the number carries no month, so it would repeat. */
enum NumberResetPeriod: string
{
    case Never = 'never';
    case Yearly = 'yearly';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
