<?php

namespace App\Enums;

/** P05.01 clinic lifecycle: draft → active ⇄ suspended → closed (final). */
enum ClinicStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Active => __('Active'),
            self::Suspended => __('Suspended'),
            self::Closed => __('Closed'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
