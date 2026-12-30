<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\StockTransfer;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one request between two active locations of a clinic. Local and test only. */
final class StockTransferSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            $clinics = DB::table('stock_locations')->where('status', 'active')->whereNull('deleted_at')
                ->orderBy('id')->get(['id', 'clinic_id'])->groupBy('clinic_id');
            foreach ($clinics as $clinic => $locations) {
                $user = DB::table('user_branch_memberships')->where(['clinic_id' => $clinic, 'status' => 'active'])->orderBy('user_id')->value('user_id');
                if ($locations->count() < 2 || $user === null
                    || StockTransfer::withTrashed()->where(['clinic_id' => $clinic, 'transfer_no' => 'DEMO-TR'])->exists()) {
                    continue;
                }
                $transfer = new StockTransfer(['from_location_id' => $locations[0]->id, 'to_location_id' => $locations[1]->id]);
                if (! $transfer->forceFill(['clinic_id' => $clinic, 'transfer_no' => 'DEMO-TR', 'requested_by' => $user])->save()) {
                    throw new \RuntimeException('Stock transfer seed cancelled.');
                }
                $audit->record('stock_transfer.seeded', 'stock_transfer', $transfer->id, source: 'console', clinicId: (int) $clinic, scope: 'clinic');
            }
        });
    }
}
