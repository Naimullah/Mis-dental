<?php

namespace Database\Seeders\ClinicRooms;

use App\Models\ClinicRooms\ClinicRoom;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opt-in demo data: four fictional rooms in the main branch of each demo clinic (three active, one inactive).
 * Local/testing only; idempotent by clinic and code including archived rooms; a signed console audit per insert;
 * the whole batch rolls back if audit storage fails. Does nothing when the demo clinics or branches are missing.
 * Run with: php artisan db:seed --class="Database\Seeders\ClinicRooms\DemoClinicRoomSeeder"
 */
class DemoClinicRoomSeeder extends Seeder
{
    /** [code, name, type, active] */
    private const ROOMS = [
        ['ROOM-01', 'Demo consultation room', 'CONSULTATION', true],
        ['ROOM-02', 'Demo treatment room', 'TREATMENT', true],
        ['ROOM-03', 'Demo X-ray room', 'RADIOLOGY', true],
        ['ROOM-04', 'Demo storage room', 'OTHER', false],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo clinic rooms may only be seeded in local or testing environments.');
        }

        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('clinic_branches.is_main_branch', 1)->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id']);

            foreach ($branches as $branch) {
                foreach (self::ROOMS as [$code, $name, $type, $active]) {
                    if (ClinicRoom::withTrashed()->where(['clinic_id' => $branch->clinic_id, 'code' => $code])->exists()) {
                        continue;
                    }

                    $room = new ClinicRoom(['name' => $name, 'room_type' => $type, 'is_active' => $active]);
                    $room->forceFill(['clinic_id' => $branch->clinic_id, 'branch_id' => $branch->branch_id, 'code' => $code]);
                    if (! $room->save()) {
                        throw new RuntimeException('Clinic room seed failed.');
                    }
                    $audit->record('clinic_room.created', 'clinic_room', $room->getKey(),
                        source: 'console', clinicId: (int) $branch->clinic_id, scope: 'clinic');
                }
            }
        });
    }
}
