<?php

namespace App\Services\Patients;

use App\Support\SafeText;

/** The one definition of how a patient contact's name, phone and email are stored and compared. */
final class PatientContactValue
{
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** A search fragment of a phone number (ASCII digits, optional leading plus); empty when the text is not number-like. */
    public static function phoneTerm(string $value): string
    {
        $term = strtr(trim(SafeText::normalize($value)), self::DIGITS);
        // Anything with letters or other symbols is a name or e-mail search, never a number.
        if (preg_match('/\A\+?[0-9 ().\-]+\z/', $term) !== 1) {
            return '';
        }

        return (str_starts_with($term, '+') ? '+' : '').(preg_replace('/\D/', '', $term) ?? '');
    }

    /** Trimmed, NFC, inner whitespace collapsed; null when blank or too long. */
    public static function name(string $value): ?string
    {
        $name = preg_replace('/\s+/u', ' ', SafeText::normalize($value)) ?? '';

        return $name === '' || mb_strlen($name) > 180 || str_contains($name, "\0") ? null : $name;
    }

    /** The form in which two names are compared: Unicode lower case (the database only folds ASCII). */
    public static function nameKey(string $name): string
    {
        return mb_strtolower($name, 'UTF-8');
    }

    /**
     * International format only: a leading "+" and a country code, 8-15 digits. Spaces, dashes, dots and
     * brackets are dropped and Eastern Arabic digits become ASCII. Null when the number cannot be trusted.
     */
    public static function phone(string $value): ?string
    {
        $phone = strtr(trim(SafeText::normalize($value)), self::DIGITS);
        if (preg_match('/\A\+[0-9 ().\-]+\z/', $phone) !== 1) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        return strlen($digits) >= 8 && strlen($digits) <= 15 && $digits[0] !== '0' ? '+'.$digits : null;
    }

    public static function email(string $value): ?string
    {
        $email = mb_strtolower(trim(SafeText::normalize($value)), 'UTF-8');
        if ($email === '' || mb_strlen($email) > 254 || str_contains($email, "\0")) {
            return null;
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false ? null : $email;
    }
}
