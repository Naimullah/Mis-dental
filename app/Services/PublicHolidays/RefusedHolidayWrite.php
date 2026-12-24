<?php

namespace App\Services\PublicHolidays;

use RuntimeException;

/** Carries a refused write out of the transaction so that its audit record is kept. */
final class RefusedHolidayWrite extends RuntimeException
{
    public function __construct(public readonly int $id, public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
