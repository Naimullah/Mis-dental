<?php

namespace Database\Seeders\Clinics;

use App\Models\Clinics\Clinic;
use App\Models\CrossBorderAccess\CrossBorderAccessApproval;
use App\Models\Users\User;
use App\Services\Clinics\CrossBorderApprovals;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** One synthetic pending request per demo clinic, submitted by the platform owner through the service. Nothing is approved. */
final class DemoCrossBorderApprovalSeeder extends Seeder
{
    public function run(CrossBorderApprovals $approvals): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo cross-border requests require a local or testing environment.');
        }
        $owner = User::query()->where('id', config('role-permissions.owner_user_id'))->first();
        if (! $owner || ! $owner->is_active || $owner->scope !== 'platform'
            || DB::table('countries')->whereIn('iso2', ['AF', 'PK'])->where('is_active', true)->count() !== 2) {
            return;
        }
        foreach (Clinic::query()->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->where('status', '<>', 'closed')->orderBy('id')->get() as $clinic) {
            if (CrossBorderAccessApproval::query()->where('clinic_id', $clinic->id)->exists()) {
                continue;
            }
            $approvals->submit($owner, $clinic, [
                'source_country_code' => 'AF',
                'destination_country_code' => 'PK',
                'purpose' => 'Synthetic care coordination',
                'legal_basis_ref' => 'DEMO-POLICY',
                'valid_from' => now()->utc()->addDay()->format(CrossBorderApprovals::LOCAL_FORMAT),
                'valid_to' => now()->utc()->addMonth()->format(CrossBorderApprovals::LOCAL_FORMAT),
            ]);
        }
    }
}
