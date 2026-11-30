<?php

namespace App\Enums;

enum BranchLocaleAction: string
{
    case Enable = 'enable';
    case Disable = 'disable';
    case SetDefault = 'set_default';
    case Inherit = 'inherit';
    case InheritDefault = 'inherit_default';
}
