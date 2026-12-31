<?php

namespace App\Models\Patients;

use Database\Factories\Patients\PatientBranchRequestEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class PatientBranchRequestEvent extends Model
{
    /** @use HasFactory<PatientBranchRequestEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['reason_code'];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }
}
