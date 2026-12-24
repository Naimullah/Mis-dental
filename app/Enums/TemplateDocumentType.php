<?php

namespace App\Enums;

/** Table 118: what a print template is for. */
enum TemplateDocumentType: string
{
    case Invoice = 'invoice';
    case Receipt = 'receipt';
    case CreditNote = 'credit_note';
    case Refund = 'refund';
    case Payment = 'payment';
    case Quotation = 'quotation';
    case Prescription = 'prescription';

    public function label(): string
    {
        return match ($this) {
            self::Invoice => __('Invoice'),
            self::Receipt => __('Receipt'),
            self::CreditNote => __('Credit note'),
            self::Refund => __('Refund'),
            self::Payment => __('Payment'),
            self::Quotation => __('Quotation'),
            self::Prescription => __('Prescription'),
        };
    }
}
