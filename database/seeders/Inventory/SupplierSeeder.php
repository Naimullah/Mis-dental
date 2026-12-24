<?php

namespace Database\Seeders\Inventory;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\Supplier;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class SupplierSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            if (! DB::table('countries')->where(['iso2' => 'AF', 'is_active' => true])->exists()) {
                return;
            }
            foreach (Clinic::where('status', ClinicStatus::Active)->get() as $clinic) {
                $identity = ['clinic_id' => $clinic->id, 'supplier_code' => 'DEMO-SUP'];
                if (Supplier::withTrashed()->where($identity)->exists()) {
                    continue;
                }
                $supplier = new Supplier(['legal_name' => 'Demo Dental Supplies', 'contact_name' => 'Demo Contact', 'country_code' => 'AF']);
                if (! $supplier->forceFill($identity)->save()) {
                    throw new \RuntimeException('Supplier seed cancelled.');
                }
                $audit->record('clinic.supplier_seeded', 'supplier', $supplier->id, source: 'console', clinicId: $clinic->id, scope: 'clinic');
            }
        });
    }
}
