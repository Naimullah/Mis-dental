<?php

namespace App\Http\Requests\Patients;

final class UpdatePatientRequest extends PatientWriteRequest
{
    protected function registering(): bool
    {
        return false;
    }
}
