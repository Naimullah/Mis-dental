<?php

namespace App\Enums;

enum PatientAccessPurpose: string
{
    case PatientRecordView = 'patient_record_view';
    case PatientRecordEdit = 'patient_record_edit';
    case PatientDemographicsUpdate = 'patient_demographics_update';
}
