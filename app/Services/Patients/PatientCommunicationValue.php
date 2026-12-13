<?php

namespace App\Services\Patients;

use App\Enums\PatientCommunicationType;
use App\Support\SafeText;

/** The one definition of how a contact value is compared; requests and the service both use it. */
final class PatientCommunicationValue
{
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** A search term in the same comparable form: lower case, ASCII digits, no phone punctuation. */
    public static function searchTerm(string $value): string
    {
        $term = mb_strtolower(strtr(trim(SafeText::normalize($value)), self::DIGITS), 'UTF-8');

        return preg_match('/\A\+?[0-9 ().\-]+\z/', $term) === 1 ? (preg_replace('/[ ().\-]/', '', $term) ?? $term) : $term;
    }

    /** Returns null when the value is not acceptable for the type. */
    public static function normalize(PatientCommunicationType $type, string $value): ?string
    {
        $value = trim(SafeText::normalize($value));
        if ($value === '' || mb_strlen($value) > 180 || str_contains($value, "\0")) {
            return null;
        }

        if ($type === PatientCommunicationType::Email) {
            $email = mb_strtolower($value, 'UTF-8');

            return filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false ? null : $email;
        }

        // Dari and Pashto keyboards produce Eastern Arabic digits; store comparable ASCII.
        $phone = strtr($value, self::DIGITS);
        if (preg_match('/\A\+?[0-9 ().\-]+\z/', $phone) !== 1) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($digits) < 5 || strlen($digits) > 20) {
            return null;
        }

        return (str_starts_with($phone, '+') ? '+' : '').$digits;
    }
}
