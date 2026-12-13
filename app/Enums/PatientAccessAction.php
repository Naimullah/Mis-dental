<?php

namespace App\Enums;

/** Table 051: the closed set of patient access decisions that are journalled. */
enum PatientAccessAction: string
{
    case PatientViewed = 'patient_viewed';
    case PatientEditorOpened = 'patient_editor_opened';
    case PatientDemographicsUpdated = 'patient_demographics_updated';

    /** Each action has exactly one approved purpose; the database enforces the same pairs. */
    public function purpose(): PatientAccessPurpose
    {
        return match ($this) {
            self::PatientViewed => PatientAccessPurpose::PatientRecordView,
            self::PatientEditorOpened => PatientAccessPurpose::PatientRecordEdit,
            self::PatientDemographicsUpdated => PatientAccessPurpose::PatientDemographicsUpdate,
        };
    }
}
