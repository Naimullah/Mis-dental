<?php

namespace App\Enums;

enum PatientBranchRequestType: string
{
    case Referral = 'referral';
    case Transfer = 'transfer';
}
