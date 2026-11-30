<?php

namespace App\Enums;

enum ClinicLocaleAction: string
{
    case Enable = 'enable';
    case Disable = 'disable';
    case SetDefault = 'set_default';
}
