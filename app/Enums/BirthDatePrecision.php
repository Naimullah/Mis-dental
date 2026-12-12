<?php

namespace App\Enums;

enum BirthDatePrecision: string
{
    case Exact = 'exact';
    case Month = 'month';
    case Year = 'year';
    case Unknown = 'unknown';
}
