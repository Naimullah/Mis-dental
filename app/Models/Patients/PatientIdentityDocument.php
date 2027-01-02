<?php

namespace App\Models\Patients;

use Database\Factories\Patients\PatientIdentityDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['document_number_encrypted', 'document_number_hmac'])]
final class PatientIdentityDocument extends Model
{
    /** @use HasFactory<PatientIdentityDocumentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            // SQLite checks date-only strings. Eloquent date casts would append midnight.
            'is_primary' => 'boolean',
            'verified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
