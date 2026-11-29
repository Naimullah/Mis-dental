<?php

namespace App\Enums;

enum ClinicContactType: string
{
    case Phone = 'phone';
    case Email = 'email';
    case Website = 'website';

    public function label(): string
    {
        return match ($this) {
            self::Phone => __('Phone'),
            self::Email => __('Email'),
            self::Website => __('Website'),
        };
    }
}
