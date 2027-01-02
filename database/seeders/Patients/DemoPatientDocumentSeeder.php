<?php

namespace Database\Seeders\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientDocument;
use App\Models\Users\User;
use App\Policies\PatientDocumentPolicy;
use App\Services\Patients\PatientDocumentService;
use Database\Factories\Patients\PatientDocumentFactory;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoPatientDocumentSeeder extends Seeder
{
    public function run(PatientDocumentService $documents, PatientDocumentPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo clinical documents require a local or testing environment.');
        }
        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            $branch = ClinicBranch::where('clinic_id', $clinic)->where('is_main_branch', true)->first();
            if (! $branch) {
                continue;
            }
            $patient = DB::table('patients')->where(['clinic_id' => $clinic, 'registered_at_branch_id' => $branch->id,
                'patient_no' => 'PT-000001', 'first_name' => 'Demo', 'status' => 'active'])->value('id');
            if (! $patient || PatientDocument::where(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'patient_id' => $patient])->exists()) {
                continue;
            }
            $members = DB::table('user_branch_memberships')->where(['clinic_id' => $clinic, 'branch_id' => $branch->id])->select('user_id');
            foreach (User::whereIn('id', $members)->orderBy('id')->get() as $user) {
                if ($policy->abilities($user, $branch)['upload']) {
                    $documents->write($user, $branch, $patient, 'upload', null, [
                        'file' => UploadedFile::fake()->createWithContent('synthetic.png', base64_decode(PatientDocumentFactory::PNG)),
                        'document_type' => 'other', 'captured_at' => now()->utc()->toDateTimeString(),
                    ]);
                    break;
                }
            }
        }
    }
}
