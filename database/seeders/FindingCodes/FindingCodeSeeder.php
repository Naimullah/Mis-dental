<?php

namespace Database\Seeders\FindingCodes;

use App\Models\FindingCodes\FindingCode;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three candidate dental finding codes, created inactive: their labels need clinical review before they may be active
 * (config/finding-codes.php). Reference data, safe to run anywhere; idempotent including archived rows; a signed
 * console audit per insert; the batch rolls back if audit storage fails. Existing rows are never overwritten.
 * Run with: php artisan db:seed --class="Database\Seeders\FindingCodes\FindingCodeSeeder"
 */
class FindingCodeSeeder extends Seeder
{
    private const CANDIDATES = [
        'CARIES' => 'Caries',
        'MISSING_TOOTH' => 'Missing tooth',
        'RESTORATION' => 'Restoration',
    ];

    public function run(AuditTrail $audit): void
    {
        if (! Schema::hasTable('finding_codes')) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (self::CANDIDATES as $code => $name) {
                if (FindingCode::withTrashed()->where('code', $code)->exists()) {
                    continue;
                }

                $finding = FindingCode::create(['code' => $code, 'english_name' => $name, 'is_active' => false]);
                $audit->record('finding_code.created', 'finding_code', $finding->getKey(), source: 'console');
            }
        });
    }
}
