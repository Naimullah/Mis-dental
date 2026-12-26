<?php

namespace App\Enums;

enum PayrollItemType: string
{
    case Allowance = 'allowance';
    case Overtime = 'overtime';
    case Bonus = 'bonus';
    case Commission = 'commission';
    case Deduction = 'deduction';
}
