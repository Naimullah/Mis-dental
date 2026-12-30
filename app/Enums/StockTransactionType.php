<?php

namespace App\Enums;

enum StockTransactionType: string
{
    case Adjustment = 'adjustment';
    case GoodsReceipt = 'goods_receipt';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TreatmentUsage = 'treatment_usage';
    case Reversal = 'reversal';
}
