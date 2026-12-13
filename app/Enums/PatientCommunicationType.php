<?php

namespace App\Enums;

enum PatientCommunicationType: string
{
    case Phone = 'phone';
    case Email = 'email';
    case Whatsapp = 'whatsapp';
}
