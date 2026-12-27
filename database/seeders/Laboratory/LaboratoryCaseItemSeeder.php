<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseItem;
use App\Models\Laboratory\LaboratoryService;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one made-up line on each demo case that is still ordered. Local and test only. */
final class LaboratoryCaseItemSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (LaboratoryCase::where(['case_no' => 'DEMO-CASE', 'status' => 'ordered'])->get() as $case) {
                $service = LaboratoryService::where(['clinic_id' => $case->clinic_id, 'laboratory_id' => $case->laboratory_id,
                    'code' => 'DEMO-CROWN', 'is_active' => true])->first();
                if ($service === null || LaboratoryCaseItem::withTrashed()->where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->exists()) {
                    continue;
                }
                $item = new LaboratoryCaseItem(['lab_service_id' => $service->id, 'quantity' => '1',
                    'quoted_unit_cost' => $service->default_price, 'currency_code' => $service->currency_code]);
                if (! $item->forceFill(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->save()) {
                    throw new \RuntimeException('Laboratory case item seed cancelled.');
                }
                $audit->record('clinic.laboratory_case_item_seeded', 'laboratory_case_item', $item->id, source: 'console', clinicId: $case->clinic_id, scope: 'clinic');
            }
        });
    }
}
