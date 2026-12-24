<?php

namespace App\Enums;

enum MeasurementDimension: string
{
    case Count = 'count';
    case Mass = 'mass';
    case Volume = 'volume';
    case Length = 'length';
}
