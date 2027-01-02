<?php

namespace App\Services\Subscriptions;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final class PaymentAmount
{
    public static function normalize(string $input, int $units): string
    {
        if ($units < 0 || $units > 4 || ! preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,12})?\z/', $input)) {
            throw ValidationException::withMessages(['amount' => __('Enter a positive decimal amount.')]);
        }
        $amount = BigDecimal::of($input)->toScale($units, RoundingMode::HalfUp);
        if (! $amount->isPositive() || $amount->isGreaterThanOrEqualTo('1000000000000000')) {
            throw ValidationException::withMessages(['amount' => __('The rounded amount is outside the payment range.')]);
        }

        return (string) $amount->toScale(4);
    }

    public static function matches(string $exact, string $expected): bool
    {
        return preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,12})?\z/', $exact) === 1
            && BigDecimal::of($exact)->isEqualTo($expected);
    }
}
