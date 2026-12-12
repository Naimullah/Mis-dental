<?php

namespace App\Http\Requests\Patients;

final class StorePatientRequest extends PatientWriteRequest
{
    protected function registering(): bool
    {
        return true;
    }
}
