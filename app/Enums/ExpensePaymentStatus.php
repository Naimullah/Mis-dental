<?php

namespace App\Enums;

enum ExpensePaymentStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
    case Reversed = 'reversed';
}
