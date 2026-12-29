<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one made-up draft bill from each demo laboratory. Local and test only. */
final class LaboratoryInvoiceSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        $actor = DB::table('users')->where(['scope' => 'platform', 'is_active' => true])->orderBy('id')->value('id');
        if ($actor === null || ! DB::table('currencies')->where(['code' => 'AFN', 'is_active' => true])->exists()) {
            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            foreach (DentalLaboratory::where('code', 'DEMO-LAB')->get() as $laboratory) {
                $key = ['clinic_id' => $laboratory->clinic_id, 'laboratory_id' => $laboratory->id, 'invoice_no' => 'DEMO-INV'];
                if (LaboratoryInvoice::where($key)->exists()) {
                    continue;
                }
                $invoice = new LaboratoryInvoice(['laboratory_id' => $laboratory->id, 'invoice_no' => 'DEMO-INV',
                    'issued_on' => now()->utc()->toDateString(), 'currency_code' => 'AFN', 'total_amount' => '1000']);
                if (! $invoice->forceFill(['clinic_id' => $laboratory->clinic_id, 'created_by' => $actor,
                    'created_at' => now()->utc()->format('Y-m-d H:i:s')])->save()) {
                    throw new \RuntimeException('Laboratory invoice seed cancelled.');
                }
                $audit->record('clinic.laboratory_invoice_seeded', 'laboratory_invoice', $invoice->id, source: 'console',
                    clinicId: $laboratory->clinic_id, scope: 'clinic');
            }
        });
    }
}
