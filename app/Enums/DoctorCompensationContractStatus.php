<?php

namespace App\Enums;

enum DoctorCompensationContractStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Ended = 'ended';
}
