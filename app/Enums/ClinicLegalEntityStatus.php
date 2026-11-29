<?php

namespace App\Enums;

enum ClinicLegalEntityStatus: string
{
    case Draft = 'draft';
    case Registered = 'registered';
    case Retired = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Registered => __('Registered'),
            self::Retired => __('Retired'),
        };
    }
}
