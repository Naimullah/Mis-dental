<?php

namespace Database\Seeders\DiagnosisCodes;

use App\Models\DiagnosisCodes\DiagnosisCode;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three candidate dental diagnosis codes, created inactive: their labels need clinical review before they may be active
 * (config/diagnosis-codes.php). Reference data, safe to run anywhere; idempotent including archived rows; a signed
 * console audit per insert; the batch rolls back if audit storage fails. Existing rows are never overwritten.
 * Run with: php artisan db:seed --class="Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder"
 */
class DiagnosisCodeSeeder extends Seeder
{
    private const CANDIDATES = [
        'DENTAL_CARIES' => 'Dental caries',
        'PULPITIS' => 'Pulpitis',
        'GINGIVITIS' => 'Gingivitis',
    ];

    public function run(AuditTrail $audit): void
    {
        if (! Schema::hasTable('diagnosis_codes')) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (self::CANDIDATES as $code => $name) {
                if (DiagnosisCode::withTrashed()->where('code', $code)->exists()) {
                    continue;
                }

                $diagnosis = DiagnosisCode::create(['code' => $code, 'english_name' => $name, 'is_active' => false]);
                $audit->record('diagnosis_code.created', 'diagnosis_code', $diagnosis->getKey(), source: 'console');
            }
        });
    }
}
