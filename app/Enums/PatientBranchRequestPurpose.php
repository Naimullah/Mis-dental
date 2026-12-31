<?php

namespace App\Enums;

enum PatientBranchRequestPurpose: string
{
    case Consultation = 'consultation';
    case Treatment = 'treatment';
    case SecondOpinion = 'second_opinion';
    case ContinuedCare = 'continued_care';
}
