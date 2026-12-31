<?php

namespace App\Enums;

enum PatientBranchRequestStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Expired = 'expired';

    /** @return list<self> States that still block another request for the same patient and destination. */
    public static function open(): array
    {
        return [self::Draft, self::Submitted, self::Accepted, self::InProgress];
    }
}
