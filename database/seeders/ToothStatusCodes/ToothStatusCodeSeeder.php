<?php

namespace Database\Seeders\ToothStatusCodes;

use App\Models\ToothStatusCodes\ToothStatusCode;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three candidate tooth status codes, created inactive: their labels need clinical review before they may be active
 * (config/tooth-status-codes.php). Reference data, safe to run anywhere; idempotent including archived rows; a signed
 * console audit per insert; the batch rolls back if audit storage fails. Existing rows are never overwritten.
 * Run with: php artisan db:seed --class="Database\Seeders\ToothStatusCodes\ToothStatusCodeSeeder"
 */
class ToothStatusCodeSeeder extends Seeder
{
    private const CANDIDATES = [
        'PRESENT' => 'Present',
        'MISSING' => 'Missing',
        'IMPACTED' => 'Impacted',
    ];

    public function run(AuditTrail $audit): void
    {
        if (! Schema::hasTable('tooth_status_codes')) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (self::CANDIDATES as $code => $name) {
                if (ToothStatusCode::withTrashed()->where('code', $code)->exists()) {
                    continue;
                }

                $status = ToothStatusCode::create(['code' => $code, 'english_name' => $name, 'is_active' => false]);
                $audit->record('tooth_status_code.created', 'tooth_status_code', $status->getKey(), source: 'console');
            }
        });
    }
}
