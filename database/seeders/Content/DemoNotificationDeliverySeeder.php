<?php

namespace Database\Seeders\Content;

use App\Models\Notifications\NotificationDelivery;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Historical, cancelled fixtures only. Never activate a template or dispatch a message. */
final class DemoNotificationDeliverySeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo deliveries require a demo environment.');
        }
        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            DB::transaction(function () use ($audit, $clinic): void {
                $ref = substr(hash('sha256', 'demo-notification-'.$clinic), 0, 40);
                $key = ['clinic_id' => $clinic, 'provider_ref' => $ref];
                $template = DB::table('notification_templates')->where(['clinic_id' => $clinic, 'channel' => 'email',
                    'locale_code' => 'en', 'is_active' => true, 'subject' => 'Demo appointment at {{clinic_name}}'])
                    ->whereNull('deleted_at')->value('id');
                $patient = DB::table('patients')->where('clinic_id', $clinic)->orderBy('id')->first(['id', 'registered_at_branch_id']);
                if (! $template || ! $patient || DB::table('notification_deliveries')->where($key)->exists()) {
                    return;
                }
                $row = NotificationDelivery::factory()->create($key + [
                    'branch_id' => $patient->registered_at_branch_id, 'patient_id' => $patient->id,
                    'template_id' => $template, 'rendered_content_hash' => null,
                ]);
                foreach (['queued', 'cancelled'] as $status) {
                    if ($status === 'cancelled') {
                        DB::table('notification_deliveries')->where($key)->update(['status' => $status]);
                    }
                    $audit->record('notification_delivery.'.$status, 'notification_delivery', $row->id,
                        source: 'console', clinicId: $clinic, scope: 'clinic');
                }
            });
        }
    }
}
