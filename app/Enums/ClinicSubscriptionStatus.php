<?php

namespace App\Enums;

enum ClinicSubscriptionStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Grace = 'grace';
    case ReadOnly = 'read_only';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
}
