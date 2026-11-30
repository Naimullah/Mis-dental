<?php

namespace App\Enums;

enum SubscriptionPlanStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Retired = 'retired';
}
