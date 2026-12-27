<?php

namespace App\Enums;

enum FinancialTransferStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
    case Reversed = 'reversed';
}
