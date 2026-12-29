<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseEvent;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: the order event of each demo case that is still ordered and has none, by the platform
 * administrator. Local and test only.
 */
final class LaboratoryCaseEventSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        $actor = DB::table('users')->where(['scope' => 'platform', 'is_active' => true])->orderBy('id')->value('id');
        if ($actor === null) {
            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            foreach (LaboratoryCase::where(['case_no' => 'DEMO-CASE', 'status' => 'ordered'])->get() as $case) {
                if (LaboratoryCaseEvent::where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->exists()) {
                    continue;
                }
                $event = new LaboratoryCaseEvent;
                if (! $event->forceFill(['clinic_id' => $case->clinic_id, 'case_id' => $case->id, 'new_status' => 'ordered',
                    'actor_user_id' => $actor, 'occurred_at' => $case->created_at])->save()) {
                    throw new \RuntimeException('Laboratory case event seed cancelled.');
                }
                $audit->record('clinic.laboratory_case_event_seeded', 'laboratory_case_event', $event->id, source: 'console', clinicId: $case->clinic_id, scope: 'clinic');
            }
        });
    }
}
