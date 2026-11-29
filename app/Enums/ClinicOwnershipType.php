<?php

namespace App\Enums;

enum ClinicOwnershipType: string
{
    case Private = 'private';
    case Public = 'public';
    case Ngo = 'ngo';
    case Academic = 'academic';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Private => __('Private'),
            self::Public => __('Public'),
            self::Ngo => __('NGO'),
            self::Academic => __('Academic'),
            self::Other => __('Other'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
