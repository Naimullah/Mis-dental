<?php

namespace App\Services\Notifications;

use Illuminate\Validation\ValidationException;

final class NotificationText
{
    /** @param array<string,string> $values */
    public static function render(string $text, string $field, array $values): string
    {
        $tokens = [];
        foreach (['clinic_name', 'appointment_date', 'appointment_time'] as $name) {
            $token = '{{'.$name.'}}';
            if (str_contains($text, $token)) {
                $value = $values[$name] ?? null;
                if (! is_string($value) || trim($value) === '' || preg_match('/[\p{Cc}\p{Zl}\p{Zp}{}<>]/u', $value)) {
                    throw ValidationException::withMessages([$field => __('Missing or unsafe substitution.')]);
                }
                $tokens[$token] = $value;
            }
        }
        // A single literal pass. No HTML, Blade, expressions or recursive substitutions.
        $result = strtr($text, $tokens);
        if (trim($result) === '' || preg_match('/[{}<>]|[^\P{Cc}\n\r\t]/u', $result)
            || ($field === 'subject' && (preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $result) || mb_strlen($result) > 160))) {
            throw ValidationException::withMessages([$field => __('Use plain text and supported placeholders only.')]);
        }

        return $result;
    }
}
