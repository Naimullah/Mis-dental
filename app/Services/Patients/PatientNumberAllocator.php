<?php

namespace App\Services\Patients;

use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

final class PatientNumberAllocator
{
    private const LIMIT = '9223372036854775807';

    public function allocate(int $clinicId): string
    {
        $connection = DB::connection();
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Patient numbers must be allocated inside the registration transaction.');
        }

        $counter = match ($connection->getDriverName()) {
            'sqlite' => $connection->selectOne(
                'UPDATE patient_number_sequences SET last_value = last_value + 1
                    WHERE clinic_id = ? AND last_value < CAST(? AS BIGINT) RETURNING last_value',
                [$clinicId, self::LIMIT],
                false,
            ) ?? $connection->selectOne(
                'INSERT INTO patient_number_sequences (clinic_id, last_value)
                    SELECT ?, 1 WHERE NOT EXISTS (SELECT 1 FROM patient_number_sequences WHERE clinic_id = ?)
                    RETURNING last_value',
                [$clinicId, $clinicId],
                false,
            ),
            'pgsql' => $connection->selectOne(
                'INSERT INTO patient_number_sequences (clinic_id, last_value) VALUES (?, 1)
                    ON CONFLICT (clinic_id) DO UPDATE SET last_value = patient_number_sequences.last_value + 1
                    WHERE patient_number_sequences.last_value < CAST(? AS BIGINT) RETURNING last_value',
                [$clinicId, self::LIMIT],
                false,
            ),
            default => throw new LogicException('Unsupported patient numbering database.'),
        };

        if ($counter === null) {
            throw new OverflowException('The clinic patient number sequence is exhausted.');
        }

        return 'PT-'.str_pad((string) $counter->last_value, 6, '0', STR_PAD_LEFT);
    }
}
