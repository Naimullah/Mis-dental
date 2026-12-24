<?php

namespace App\Models\Patients;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class PatientMedicalCondition extends Model
{
    use SoftDeletes;

    protected $hidden = ['condition_id', 'notes', 'onset_on', 'resolved_on', 'history'];
}
