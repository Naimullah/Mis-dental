<?php

namespace Database\Seeders\Patients;

use App\Models\Patients\PatientConsent;
use App\Models\Patients\PatientReview;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DemoPatientReviewSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Review fixtures require in-memory tests.');
        }
        $consent = PatientConsent::where('consent_status', 'given')->where('signer_name', 'Synthetic Signer')->sole();
        $branch = $consent->patient->registered_at_branch_id;
        if (! PatientReview::withTrashed()->where('clinic_id', $consent->clinic_id)->where('branch_id', $branch)
            ->where('consent_id', $consent->id)->exists()) {
            PatientReview::factory()->forConsent($consent, $branch)->create();
        }
    }
}
