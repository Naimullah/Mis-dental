<?php

namespace App\Services\Prescriptions;

use App\Models\Prescriptions\PrescriptionItem;
use App\Support\SafeText;
use Closure;

trait ValidatesPrescriptionItems
{
    /** @return array<string, mixed> */
    private function itemRules(): array
    {
        $text = static fn (int $length) => ['bail', 'required', 'string', 'max:'.$length, SafeText::rule()];

        return [
            'medicine_name_snapshot' => [...$text(220), 'regex:/\p{L}/u'],
            'strength' => [...$text(160), $this->amount()],
            'dose' => [...$text(160), $this->amount()],
            'route' => [...$text(160), 'regex:/\p{L}/u'],
            'frequency' => [...$text(40), 'regex:/\p{L}/u', 'not_regex:/\A(?:[-−]|[0۰٠]+(?:[.٫][0۰٠]+)?(?![.٫\p{N}]))/u'],
            'duration' => [...$text(160), $this->amount()],
            'quantity' => ['bail', 'required', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! PrescriptionItem::validQuantity($value)) {
                    $fail(__('Enter a positive quantity with up to 14 whole digits and four decimal places.'));
                }
            }],
            'quantity_unit' => [...$text(40), 'regex:/\A\p{L}[\p{L}\p{M}\p{Zs}\x{200C}.\-]*\z/u'],
            'instructions' => ['required', 'string', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'],
        ];
    }

    /** Syntax only. Preserve the actual authored value, including its original digits. */
    private function amount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $pattern = '/\A([0-9]+(?:\.[0-9]+)?)(?:\/[1-9][0-9]*)?\h*((?![eE][+-]?[0-9])[\p{L}%].*)\z/u';
            if (! is_string($value) || ! preg_match($pattern, $this->decimalDigits($value), $parts)
                || ! preg_match('/[1-9]/', $parts[1]) || ($attribute !== 'strength' && str_starts_with($parts[2], '%'))) {
                $fail(__('Enter a positive amount followed by a unit.'));
            }
        };
    }

    private function decimalDigits(string $text): string
    {
        return strtr($text, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.',
        ]);
    }
}
