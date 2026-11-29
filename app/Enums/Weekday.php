<?php

namespace App\Enums;

/**
 * Weekday numbers stored in the database: 0 = Monday ... 6 = Sunday. This is ISO 8601 order
 * (Monday = 1 ... Sunday = 7) minus one, so convert with isoNumber(), never assume.
 */
enum Weekday: int
{
    case Monday = 0;
    case Tuesday = 1;
    case Wednesday = 2;
    case Thursday = 3;
    case Friday = 4;
    case Saturday = 5;
    case Sunday = 6;

    public function isoNumber(): int
    {
        return $this->value + 1;
    }

    public function label(): string
    {
        return match ($this) {
            self::Monday => __('Monday'),
            self::Tuesday => __('Tuesday'),
            self::Wednesday => __('Wednesday'),
            self::Thursday => __('Thursday'),
            self::Friday => __('Friday'),
            self::Saturday => __('Saturday'),
            self::Sunday => __('Sunday'),
        };
    }

    /** @return list<self> Display order: Saturday first for Dari and Pashto, Monday first otherwise. */
    public static function displayOrder(string $locale): array
    {
        $cases = self::cases();

        return in_array(strtolower(substr($locale, 0, 2)), ['fa', 'ps'], true)
            ? [self::Saturday, self::Sunday, ...array_slice($cases, 0, 5)]
            : $cases;
    }

    /** @return list<int> */
    public static function values(): array
    {
        return array_map(fn (self $day): int => $day->value, self::cases());
    }
}
