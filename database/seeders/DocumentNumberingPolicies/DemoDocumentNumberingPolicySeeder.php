<?php

namespace Database\Seeders\DocumentNumberingPolicies;

use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: for each demo clinic, clinic-wide numbering policies for invoices (INV, year, width 6, yearly),
 * receipts (RCT, year, width 6, yearly) and credit notes (CN, no year, width 5, never), all active; one active branch
 * override for invoices at the main branch (KB-INV or HR-INV); and one inactive quotation policy. Local/testing only;
 * idempotent by clinic, document type and scope including archived rows; a signed console audit per insert without
 * free text; the whole batch rolls back if audit storage fails. Issues no numbers (counters arrive with
 * document_number_sequences). Run with:
 * php artisan db:seed --class="Database\Seeders\DocumentNumberingPolicies\DemoDocumentNumberingPolicySeeder"
 */
class DemoDocumentNumberingPolicySeeder extends Seeder
{
    /** [document type, prefix, include year, width, reset period, active] clinic-wide. */
    private const CLINIC_WIDE = [
        ['invoice', 'INV', true, 6, 'yearly', true],
        ['receipt', 'RCT', true, 6, 'yearly', true],
        ['credit_note', 'CN', false, 5, 'never', true],
        ['quotation', 'QUO', true, 6, 'yearly', false],
    ];

    private const BRANCH_PREFIX = ['DEMO-KABUL' => 'KB-INV', 'DEMO-HERAT' => 'HR-INV'];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo numbering policies may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('document_numbering_policies')) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', array_keys(self::BRANCH_PREFIX))
                ->where('clinic_branches.is_main_branch', 1)->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')
                ->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id', 'clinics.code as clinic_code']);

            foreach ($branches as $branch) {
                $clinicId = (int) $branch->clinic_id;
                $rows = array_map(fn (array $row): array => [...$row, null], self::CLINIC_WIDE);
                $rows[] = ['invoice', self::BRANCH_PREFIX[$branch->clinic_code], true, 6, 'yearly', true, (int) $branch->branch_id];

                foreach ($rows as [$type, $prefix, $year, $width, $reset, $active, $branchId]) {
                    $exists = DocumentNumberingPolicy::withTrashed()->where(['clinic_id' => $clinicId, 'document_type' => $type])
                        ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))->exists();
                    if ($exists) {
                        continue;
                    }

                    $policy = new DocumentNumberingPolicy(['prefix' => $prefix, 'include_year' => $year, 'number_width' => $width, 'reset_period' => $reset]);
                    $policy->forceFill(['clinic_id' => $clinicId, 'branch_id' => $branchId, 'document_type' => $type, 'is_active' => $active]);
                    if (! $policy->save()) {
                        throw new RuntimeException('Numbering policy seed failed.');
                    }
                    $audit->record('document_numbering_policy.created', 'document_numbering_policy', $policy->getKey(),
                        source: 'console', clinicId: $clinicId, scope: 'clinic');
                }
            }
        });
    }
}
