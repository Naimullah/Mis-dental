<?php

namespace App\Services\Patients;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final class PatientDocumentNumber
{
    public static function normalize(#[\SensitiveParameter] string $value): string
    {
        $number = mb_strtoupper(trim($value), 'UTF-8');
        if ($number === '') {
            throw ValidationException::withMessages(['document_number' => __('Check the patient record and selected details.')]);
        }

        return $number;
    }

    public static function digest(int $clinic, int $type, #[\SensitiveParameter] string $number): string
    {
        $key = config('patient-registry.lookup_key');
        if (! is_string($key) || strlen($key) < 32) {
            throw ValidationException::withMessages(['document_number' => __('Document lookup is not configured.')]);
        }

        return hash_hmac('sha256', json_encode([$clinic, $type, self::normalize($number)], JSON_THROW_ON_ERROR), $key);
    }

    /** @return array{document_number_encrypted: string, document_number_hmac: string} */
    public static function protect(int $clinic, int $type, #[\SensitiveParameter] string $number): array
    {
        return [
            'document_number_encrypted' => Crypt::encryptString(self::normalize($number)),
            'document_number_hmac' => self::digest($clinic, $type, $number),
        ];
    }
}
