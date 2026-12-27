<?php

namespace App\Enums;

enum ExpenseDocumentType: string
{
    case Receipt = 'receipt';
    case Invoice = 'invoice';
    case Contract = 'contract';
    case Other = 'other';
}
