<?php

namespace App\Enums;

enum ClinicAddressType: string
{
    case HeadOffice = 'head_office';
    case Correspondence = 'correspondence';

    public function label(): string
    {
        return match ($this) {
            self::HeadOffice => __('Head office'),
            self::Correspondence => __('Correspondence'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $type): string => $type->value, self::cases());
    }
}
