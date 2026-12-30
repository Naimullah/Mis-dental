<?php

namespace Database\Seeders\Finance;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Policies\PatientCreditNotePolicy;
use App\Services\Finance\PatientCreditNoteService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * One draft credit note per demo clinic, only where a demo invoice has already been issued by someone allowed to create
 * credit notes and the branch can number one. Otherwise nothing is written.
 */
class DemoPatientCreditNoteSeeder extends Seeder
{
    public function run(PatientCreditNoteService $service, PatientCreditNotePolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo credit notes require local or testing.');
        }

        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            if (DB::table('patient_credit_notes')->where('clinic_id', $clinic)->exists()) {
                continue;
            }
            $invoice = DB::table('invoices')->where('clinic_id', $clinic)->whereIn('status', ['issued', 'partly_paid', 'paid'])
                ->orderBy('id')->first(['id', 'branch_id', 'issued_by']);
            if (! $invoice) {
                continue;
            }
            $branch = ClinicBranch::query()->where('clinic_id', $clinic)->findOrFail($invoice->branch_id);
            $actor = User::query()->findOrFail($invoice->issued_by);
            if (! $policy->abilities($actor, $branch)['create']) {
                continue;
            }
            try {
                $service->create($actor, $branch, ['invoice_id' => $invoice->id, 'amount' => '1']);
            } catch (ValidationException) {
                // No numbering policy, or nothing left to credit.
                continue;
            }
        }
    }
}
