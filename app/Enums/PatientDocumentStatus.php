<?php

namespace App\Enums;

enum PatientDocumentStatus: string
{
    case Active = 'active';
    case Superseded = 'superseded';
    case EnteredInError = 'entered_in_error';
}
