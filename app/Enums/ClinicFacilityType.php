<?php

namespace App\Enums;

enum ClinicFacilityType: string
{
    case DentalClinic = 'dental_clinic';
    case DentalHospital = 'dental_hospital';
    case Polyclinic = 'polyclinic';
    case MobileUnit = 'mobile_unit';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DentalClinic => __('Dental clinic'),
            self::DentalHospital => __('Dental hospital'),
            self::Polyclinic => __('Polyclinic'),
            self::MobileUnit => __('Mobile unit'),
            self::Other => __('Other'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
