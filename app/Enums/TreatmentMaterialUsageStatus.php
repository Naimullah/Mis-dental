<?php

namespace App\Enums;

enum TreatmentMaterialUsageStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Reversed = 'reversed';
}
