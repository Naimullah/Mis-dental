<?php

namespace App\Enums;

enum DoctorCommissionStatus: string
{
    case Accrued = 'accrued';
    case Approved = 'approved';
    case Paid = 'paid';
    case Reversed = 'reversed';

    /** @return array<string,self> */
    public function actions(): array
    {
        return match ($this) {
            self::Accrued => ['approve' => self::Approved, 'reverse' => self::Reversed],
            self::Approved => ['pay' => self::Paid, 'reverse' => self::Reversed],
            self::Paid => ['reverse' => self::Reversed],
            self::Reversed => [],
        };
    }
}
