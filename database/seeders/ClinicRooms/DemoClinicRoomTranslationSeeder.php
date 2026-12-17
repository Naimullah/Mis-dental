<?php

namespace Database\Seeders\ClinicRooms;

use App\Models\ClinicRooms\ClinicRoom;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DemoClinicRoomTranslationSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        throw_unless(app()->environment('local', 'testing'), new \RuntimeException('Demo only.'));
        DB::transaction(function () use ($audit) {
            $rooms = ClinicRoom::whereHas('clinic', fn ($q) => $q->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT']))
                ->where(['code' => 'ROOM-01', 'name' => 'Demo consultation room'])->get();
            foreach ($rooms as $room) {
                foreach (['en' => $room->name, 'fa-AF' => 'اتاق مشوره نمونه', 'ps-AF' => 'د مشورې بېلګه خونه'] as $code => $name) {
                    $key = ['clinic_id' => $room->clinic_id, 'room_id' => $room->id, 'locale_code' => $code];
                    if (! DB::table('locales')->where(['code' => $code, 'is_active' => true])->exists() ||
                        DB::table('clinic_room_translations')->where($key)->exists()) {
                        continue;
                    }
                    DB::table('clinic_room_translations')->insert($key + ['display_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
                    $event = $audit->record('clinic_room_translation.created', 'clinic_room_translation', $room->id, source: 'console', clinicId: $room->clinic_id, scope: 'clinic');
                    $audit->recordChanges($event, ['locale_code' => [null, $code]]);
                }
            }
        });
    }
}
