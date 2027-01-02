<?php

namespace Database\Seeders\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientDocument;
use App\Models\Users\User;
use App\Policies\PatientDocumentPolicy;
use App\Services\Patients\PatientDocumentService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Tags one tooth on each synthetic demo document that has none, through the service and its permissions. */
final class DemoPatientDocumentToothSeeder extends Seeder
{
    public function run(PatientDocumentService $documents, PatientDocumentPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo document teeth require a local or testing environment.');
        }
        $tooth = DB::table('teeth')->where('tooth_code', '11')->value('id');
        if (! $tooth) {
            return;
        }
        $rows = PatientDocument::whereIn('clinic_id', DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->select('id'))
            ->where(['original_name' => 'synthetic.png', 'status' => 'active'])
            ->whereNotIn('id', DB::table('patient_document_teeth')->select('document_id'))->orderBy('id')->get();
        foreach ($rows as $row) {
            $branch = ClinicBranch::where(['clinic_id' => $row->getAttribute('clinic_id'), 'id' => $row->getAttribute('branch_id')])->firstOrFail();
            $members = DB::table('user_branch_memberships')->where(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id])->select('user_id');
            foreach (User::whereIn('id', $members)->orderBy('id')->get() as $user) {
                if ($policy->abilities($user, $branch)['teeth']) {
                    $documents->write($user, $branch, (int) $row->getAttribute('patient_id'), 'teeth', (int) $row->getKey(), ['tooth_ids' => [(int) $tooth]]);
                    break;
                }
            }
        }
    }
}
