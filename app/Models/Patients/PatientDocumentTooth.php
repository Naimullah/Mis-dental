<?php

namespace App\Models\Patients;

use Database\Factories\Patients\PatientDocumentToothFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One tooth a clinical document shows. Keyed by document and tooth (no single id). Links are added by the patient
 * document service with the query builder and are never edited or removed.
 *
 * @property int $document_id
 * @property int $tooth_id
 * @property int $clinic_id
 * @property int $created_by
 */
final class PatientDocumentTooth extends Model
{
    /** @use HasFactory<PatientDocumentToothFactory> */
    use HasFactory;

    protected $table = 'patient_document_teeth';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        $refuse = static fn () => throw new LogicException('Document teeth are retained.');
        self::updating($refuse);
        self::deleting($refuse);
    }
}
