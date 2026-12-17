<?php

namespace App\Services\Appointments;

use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

/** Next `AP-000001` style number of a clinic, allocated inside the booking transaction. */
final class AppointmentNumberAllocator
{
    private const LIMIT = '9223372036854775807';

    public function allocate(int $clinicId): string
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Appointment numbers must be allocated inside the booking transaction.');
        }
        if ($connection->getDriverName() !== 'sqlite') {
            throw new LogicException('Unsupported appointment numbering database.');
        }

        $counter = $connection->selectOne(
            'UPDATE appointment_number_sequences SET last_value = last_value + 1
                WHERE clinic_id = ? AND last_value < CAST(? AS BIGINT) RETURNING last_value',
            [$clinicId, self::LIMIT],
            false,
        ) ?? $connection->selectOne(
            'INSERT INTO appointment_number_sequences (clinic_id, last_value)
                SELECT ?, 1 WHERE NOT EXISTS (SELECT 1 FROM appointment_number_sequences WHERE clinic_id = ?)
                RETURNING last_value',
            [$clinicId, $clinicId],
            false,
        );
        if ($counter === null) {
            throw new OverflowException('The clinic appointment number sequence is exhausted.');
        }

        return 'AP-'.str_pad((string) $counter->last_value, 6, '0', STR_PAD_LEFT);
    }
}
