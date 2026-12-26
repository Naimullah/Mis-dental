<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final class CommissionCalculator
{
    /**
     * Invoice totals already include discounts. Allocate the remaining net or service fee
     * proportionally. Gross uses the received share directly.
     *
     * @return array{basis_amount:string,rate_percent:string,earned_amount:string}
     */
    public function calculate(string $basis, string $portion, string $total, string $tax, ?string $fee, string $percent, int $minor): array
    {
        $amount = BigDecimal::of($portion);
        $gross = BigDecimal::of($total);
        $rate = BigDecimal::of($percent);
        if (! $amount->isPositive() || $amount->isGreaterThan($gross) || $minor < 0 || $minor > 4
            || $rate->isNegative() || $rate->isGreaterThan(100) || $rate->getScale() > 5) {
            throw ValidationException::withMessages(['commission' => __('Invalid commission amount, rate or currency.')]);
        }

        $base = match ($basis) {
            'gross_collected' => $amount,
            'net_collected' => $amount->multipliedBy($gross->minus($tax))->dividedBy($gross, 4, RoundingMode::HalfUp),
            'service_fee' => $amount->multipliedBy($fee ?? '0')->dividedBy($gross, 4, RoundingMode::HalfUp),
            default => BigDecimal::zero(),
        };
        if (! $base->isPositive()) {
            throw ValidationException::withMessages(['commission' => __('A positive commission basis is required.')]);
        }

        return [
            'basis_amount' => (string) $base->toScale(4),
            'rate_percent' => (string) $rate->toScale(5),
            'earned_amount' => (string) $base->multipliedBy($rate)->dividedBy(100, $minor, RoundingMode::HalfUp)->toScale(4),
        ];
    }
}
