<?php

namespace App\Enums;

/** The named clinic status changes. Any other move is refused. */
enum ClinicAction: string
{
    case Activate = 'activate';
    case Suspend = 'suspend';
    case Reactivate = 'reactivate';
    case Close = 'close';

    public function allowedFrom(ClinicStatus $status): bool
    {
        return in_array($status, match ($this) {
            self::Activate => [ClinicStatus::Draft],
            self::Suspend => [ClinicStatus::Active],
            self::Reactivate => [ClinicStatus::Suspended],
            self::Close => [ClinicStatus::Draft, ClinicStatus::Active, ClinicStatus::Suspended],
        }, true);
    }

    public function target(): ClinicStatus
    {
        return match ($this) {
            self::Activate, self::Reactivate => ClinicStatus::Active,
            self::Suspend => ClinicStatus::Suspended,
            self::Close => ClinicStatus::Closed,
        };
    }

    /** Audit event name, after "clinic.". */
    public function event(): string
    {
        return match ($this) {
            self::Activate => 'activated',
            self::Suspend => 'suspended',
            self::Reactivate => 'reactivated',
            self::Close => 'closed',
        };
    }

    /** @return list<self> */
    public static function availableFor(ClinicStatus $status): array
    {
        return array_values(array_filter(self::cases(), fn (self $action): bool => $action->allowedFrom($status)));
    }
}
