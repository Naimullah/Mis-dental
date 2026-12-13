<?php

namespace App\Enums;

/** The server's authorization decision. A denied event never means the operation happened. */
enum PatientAccessResult: string
{
    case Allowed = 'allowed';
    case Denied = 'denied';
}
