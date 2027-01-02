<?php

namespace App\Enums;

enum PrescriptionReviewStatus: string
{
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Overridden = 'overridden';
    case Completed = 'completed';
}
