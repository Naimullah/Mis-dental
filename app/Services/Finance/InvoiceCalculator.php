<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exact invoice money: decimal arithmetic, never floating point, rounded half up per line to the currency's decimals.
 * Line total = gross (quantity x price) - discount + tax; tax is charged on gross - discount and added on top. Invoice
 * totals are the sums of the lines, less the invoice's approved discount (only ever on untaxed invoices).
 */
final class InvoiceCalculator
{
    /** @return array{gross: BigDecimal, discount: BigDecimal, tax: BigDecimal, total: BigDecimal} */
    public function line(string $quantity, string $unitPrice, string $discount, ?string $ratePercent, int $minorUnits): array
    {
        $minorUnits = max(0, $minorUnits);
        $gross = BigDecimal::of($quantity)->multipliedBy(BigDecimal::of($unitPrice))->toScale($minorUnits, RoundingMode::HalfUp);
        $discount = BigDecimal::of($discount)->toScale($minorUnits, RoundingMode::HalfUp);
        $tax = $ratePercent === null ? BigDecimal::zero()->toScale($minorUnits)
            : $gross->minus($discount)->multipliedBy(BigDecimal::of($ratePercent))->dividedBy(100, $minorUnits, RoundingMode::HalfUp);

        return ['gross' => $gross, 'discount' => $discount, 'tax' => $tax, 'total' => $gross->minus($discount)->plus($tax)];
    }

    /**
     * The four invoice totals as the lines add up now.
     *
     * @return array{lines: int, subtotal_snapshot: string, discount_total_snapshot: string, tax_total_snapshot: string, grand_total_snapshot: string}
     */
    public function totals(int $invoiceId, int $minorUnits): array
    {
        $minorUnits = max(0, $minorUnits);
        $subtotal = $discount = $tax = $grand = BigDecimal::zero()->toScale($minorUnits);
        $lines = DB::table('invoice_items')->where('invoice_id', $invoiceId)->get(['line_discount_snapshot', 'tax_amount_snapshot', 'line_total_snapshot']);
        foreach ($lines as $line) {
            $lineDiscount = $this->stored($line->line_discount_snapshot, $minorUnits);
            $lineTax = $this->stored($line->tax_amount_snapshot, $minorUnits);
            $lineTotal = $this->stored($line->line_total_snapshot, $minorUnits);
            $subtotal = $subtotal->plus($lineTotal->minus($lineTax)->plus($lineDiscount));
            $discount = $discount->plus($lineDiscount);
            $tax = $tax->plus($lineTax);
            $grand = $grand->plus($lineTotal);
        }

        if (Schema::hasTable('discounts')) {
            $approved = DB::table('discounts')->where('invoice_id', $invoiceId)->where('status', 'approved')->whereNull('deleted_at')->value('applied_amount_snapshot');
            if ($approved !== null) {
                $amount = $this->stored($approved, $minorUnits);
                $discount = $discount->plus($amount);
                $grand = $grand->minus($amount);
            }
        }

        return ['lines' => $lines->count(), 'subtotal_snapshot' => (string) $subtotal, 'discount_total_snapshot' => (string) $discount,
            'tax_total_snapshot' => (string) $tax, 'grand_total_snapshot' => (string) $grand];
    }

    /** Preserve DECIMAL strings. SQLite may already have returned a native float. */
    public function stored(string|int|float $value, int $scale): BigDecimal
    {
        $decimal = is_float($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;

        return BigDecimal::of($decimal)->toScale(max(0, $scale), RoundingMode::HalfUp);
    }

    /** Tax code versions of a country in effect on a date (Y-m-d), both ends inclusive. */
    public function taxCodes(string $countryCode, string $date): Builder
    {
        return DB::table('tax_codes')->where('country_code', $countryCode)->where('effective_from', '<=', $date)
            ->where(fn (Builder $period) => $period->whereNull('effective_to')->orWhere('effective_to', '>=', $date));
    }
}
