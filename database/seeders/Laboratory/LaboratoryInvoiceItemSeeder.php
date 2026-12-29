<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryInvoiceItem;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one line on each demo draft bill whose laboratory has a sent case. Local and test only. */
final class LaboratoryInvoiceItemSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (LaboratoryInvoice::where(['invoice_no' => 'DEMO-INV', 'status' => 'draft'])->get() as $invoice) {
                $case = LaboratoryCase::where(['clinic_id' => $invoice->clinic_id, 'laboratory_id' => $invoice->laboratory_id])
                    ->whereNotNull('sent_at')->orderBy('id')->first();
                if ($case === null || LaboratoryInvoiceItem::where(['clinic_id' => $invoice->clinic_id, 'laboratory_invoice_id' => $invoice->id])->exists()) {
                    continue;
                }
                $item = new LaboratoryInvoiceItem(['case_id' => $case->id, 'quantity' => '1', 'unit_cost' => $invoice->total_amount]);
                if (! $item->forceFill(['clinic_id' => $invoice->clinic_id, 'laboratory_invoice_id' => $invoice->id,
                    'line_total' => $invoice->total_amount])->save()) {
                    throw new \RuntimeException('Laboratory invoice line seed cancelled.');
                }
                $audit->record('clinic.laboratory_invoice_item_seeded', 'laboratory_invoice_item', $item->id, source: 'console',
                    clinicId: $invoice->clinic_id, scope: 'clinic');
            }
        });
    }
}
