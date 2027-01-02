<?php

namespace Database\Seeders\Content;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoNotificationTemplateSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo notifications require a demo environment.');
        }
        DB::transaction(function () use ($audit): void {
            $clinics = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id');
            foreach ($clinics as $clinic) {
                $key = ['clinic_id' => $clinic, 'event_code' => 'appointment_reminder', 'channel' => 'email', 'locale_code' => 'en'];
                if (DB::table('notification_templates')->where($key)->exists()
                    || ! DB::table('clinic_supported_locales as c')->join('locales as l', 'l.code', '=', 'c.locale_code')
                        ->where('c.clinic_id', $clinic)->where('l.code', 'en')->where('c.is_enabled', true)->where('l.is_active', true)->exists()) {
                    continue;
                }
                $id = DB::table('notification_templates')->insertGetId($key + [
                    'subject' => 'Demo appointment at {{clinic_name}}',
                    'body_template' => 'Demo appointment on {{appointment_date}} at {{appointment_time}}.',
                    'is_active' => false,
                ]);
                $audit->record('notification_template.created', 'notification_template', $id,
                    source: 'console', clinicId: $clinic, scope: 'clinic');
            }
        });
    }
}
