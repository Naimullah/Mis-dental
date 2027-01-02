<?php

namespace Tests\Unit;

use App\Services\Finance\InvoiceCalculator;
use PHPUnit\Framework\TestCase;

final class InvoiceCalculatorTest extends TestCase
{
    public function test_stored_snapshots_preserve_all_digits_and_round_once(): void
    {
        $calculator = new InvoiceCalculator;

        $this->assertSame('999999999999999.9900', (string) $calculator->stored('999999999999999.9900', 4));
        $this->assertSame('999999999999.9999', (string) $calculator->stored('999999999999.9999', 4));
        $this->assertSame('1.23', (string) $calculator->stored('1.23499', 2));
        $this->assertSame('1.24', (string) $calculator->stored(1.235, 2));
        $this->assertSame('23500.00', (string) $calculator->stored(23500, 2));
    }
}
