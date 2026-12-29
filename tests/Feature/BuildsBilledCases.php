<?php

namespace Tests\Feature;

use App\Models\Laboratory\LaboratoryCase;
use Illuminate\Support\Facades\DB;

/** Laboratory cases a bill can charge. Use beside BuildsExaminationFixtures. */
trait BuildsBilledCases
{
    /** @var array<int, array<string, int>> */
    private array $caseFixtures = [];

    /** @param list<string> $path states after ordered; empty leaves the case unsent */
    private function billedCase(int $clinic, int $laboratory, array $path = ['sent']): int
    {
        $f = $this->caseFixtures[$clinic] ??= $this->fixture($clinic, false, 'LAB');

        return LaboratoryCase::factory()->moved($path)->create(['clinic_id' => $clinic, 'branch_id' => $f['branch'],
            'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'laboratory_id' => $laboratory])->id;
    }

    /** One line that makes the bill's lines add up to its total. */
    private function coverTotal(int $invoice): void
    {
        $bill = DB::table('laboratory_invoices')->where('id', $invoice)->first();
        DB::table('laboratory_invoice_items')->insert(['clinic_id' => $bill->clinic_id, 'laboratory_invoice_id' => $invoice,
            'case_id' => $this->billedCase((int) $bill->clinic_id, (int) $bill->laboratory_id), 'quantity' => 1,
            'unit_cost' => $bill->total_amount, 'line_total' => $bill->total_amount]);
    }
}
