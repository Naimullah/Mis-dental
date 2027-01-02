<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class BranchLocalTime
{
    /** A local minute must identify exactly one instant, even at a clock change. */
    public static function toUtc(string $zoneName, string $local, string $field): CarbonImmutable
    {
        $local = str_replace('T', ' ', $local);
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new DateTimeZone('UTC'));
        if ($wall === false || $wall->format('Y-m-d H:i') !== $local) {
            throw ValidationException::withMessages([$field => __('Enter a valid start date and time.')]);
        }

        $zone = new DateTimeZone($zoneName);
        $naive = $wall->getTimestamp();
        $offsetAt = fn (int $timestamp): int => $zone->getOffset(new DateTimeImmutable('@'.$timestamp));
        $valid = array_values(array_filter(
            array_unique([$offsetAt($naive - 86400), $offsetAt($naive + 86400)]),
            fn (int $offset): bool => $offsetAt($naive - $offset) === $offset,
        ));
        if (count($valid) === 0) {
            throw ValidationException::withMessages([$field => __('This local time does not exist because of a daylight-saving change. Choose another time.')]);
        }
        if (count($valid) > 1) {
            throw ValidationException::withMessages([$field => __('This local time occurs twice because of a daylight-saving change. Choose another time.')]);
        }

        return CarbonImmutable::createFromTimestampUTC($naive - $valid[0]);
    }
}
