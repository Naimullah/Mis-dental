<?php

namespace App\Enums;

enum PatientContactType: string
{
    case Relative = 'relative';
    case Guardian = 'guardian';
    case Caregiver = 'caregiver';
    case Other = 'other';
}
