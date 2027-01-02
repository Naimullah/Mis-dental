<?php

namespace App\Enums;

enum PrescriptionWarningType: string
{
    case Allergy = 'allergy';
    case Medication = 'medication';
    case Other = 'other';
    case Overall = 'overall';
}
