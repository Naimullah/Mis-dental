<?php

namespace App\Enums;

/** Table 106 document types. */
enum EmployeeDocumentType: string
{
    case Identity = 'identity';
    case Contract = 'contract';
    case Qualification = 'qualification';
    case ProfessionalLicense = 'professional_license';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Identity => __('Identity document'),
            self::Contract => __('Employment contract'),
            self::Qualification => __('Qualification'),
            self::ProfessionalLicense => __('Professional license'),
            self::Other => __('Other'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
