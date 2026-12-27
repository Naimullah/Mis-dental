<?php

namespace App\Enums;

enum PayrollPaymentStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
    case Reversed = 'reversed';
}
